<?php

declare(strict_types=1);

namespace Tests\Feature\Bom;

use App\Enums\BomItemSource;
use App\Enums\BomStatus;
use App\Enums\Discipline;
use App\Models\BomItem;
use App\Models\BomVersion;
use App\Models\Material;
use App\Models\Project;
use App\Models\ProjectMaterialSummary;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ApiTestHelpers;
use Tests\TestCase;

/**
 * BOM 版本生命周期（《开发要求》5.3，docs/CONVENTIONS.md 7.3 BOM 规则）。
 *
 * 覆盖：EFFECTIVE 只读、复制成 version_no+1 草稿、同专业唯一草稿 40900、
 * 发布后旧版 OBSOLETE + planned_qty 重算、仅草稿可删。
 */
class BomVersionTest extends TestCase
{
    use ApiTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_versions_are_grouped_by_discipline_with_items_count(): void
    {
        $this->actingAsRole('elec_design');

        $project = Project::factory()->create();
        $material = Material::factory()->create();

        $elec = $this->makeVersion($project, Discipline::ELEC, 1, BomStatus::EFFECTIVE);
        BomItem::factory()->forVersion($elec)->forMaterial($material)->create(['qty' => '10.000', 'status' => 1]);
        BomItem::factory()->forVersion($elec)->forMaterial(Material::factory()->create())->create(['status' => 0]);

        $this->makeVersion($project, Discipline::MECH, 1, BomStatus::EFFECTIVE);

        $data = $this->assertOkData($this->apiGet("/api/v1/projects/{$project->id}/bom/versions"));

        $this->assertCount(2, $data['list']);
        $this->assertSame('ELEC', $data['list'][0]['discipline']);
        $this->assertSame('电气', $data['list'][0]['discipline_label']);
        $this->assertSame(1, $data['list'][0]['version_count']);

        $version = $data['list'][0]['versions'][0];
        $this->assertSame('EFFECTIVE', $version['status']);
        $this->assertSame('生效中', $version['status_label']);
        $this->assertSame(1, $version['version_no']);
        // items_count 只统计有效行（status=1），total_items_count 含取消行
        $this->assertSame(1, $version['items_count']);
        $this->assertSame(2, $version['total_items_count']);
        $this->assertFalse($version['is_editable']);
        $this->assertArrayHasKey('effective_at', $version);
        $this->assertArrayHasKey('change_reason', $version);
        $this->assertArrayHasKey('created_by', $version);
        $this->assertSame('MECH', $data['list'][1]['discipline']);
    }

    public function test_store_copies_effective_version_into_new_draft(): void
    {
        $this->actingAsRole('elec_design');

        $project = Project::factory()->create();
        $material = Material::factory()->create();
        $effective = $this->makeVersion($project, Discipline::ELEC, 1, BomStatus::EFFECTIVE);
        BomItem::factory()->forVersion($effective)->forMaterial($material)->create([
            'qty' => '12.000',
            'source' => BomItemSource::PURCHASE->value,
            'status' => 1,
        ]);

        $data = $this->assertOkData($this->apiPost("/api/v1/projects/{$project->id}/bom/versions", [
            'discipline' => Discipline::ELEC->value,
            'change_reason' => '设计变更',
        ]));

        $this->assertSame(2, $data['version_no']);
        $this->assertSame('DRAFT', $data['status']);
        $this->assertTrue($data['is_editable']);
        $this->assertCount(1, $data['items']);
        $this->assertSame('12.000', $data['items'][0]['qty']);
        $this->assertSame(BomItemSource::PURCHASE->value, $data['items'][0]['source']);
        $this->assertNotSame($effective->id, $data['id']);

        // 原生效版本不受影响
        $this->assertSame(BomStatus::EFFECTIVE->value, $effective->refresh()->status->value);
    }

    public function test_store_creates_first_empty_draft_when_no_effective_version(): void
    {
        $this->actingAsRole('elec_design');

        $project = Project::factory()->create();

        $data = $this->assertOkData($this->apiPost("/api/v1/projects/{$project->id}/bom/versions", [
            'discipline' => Discipline::MECH->value,
        ]));

        $this->assertSame(1, $data['version_no']);
        $this->assertSame('DRAFT', $data['status']);
        $this->assertSame('MECH', $data['discipline']);
        $this->assertSame(0, $data['items_count']);
        $this->assertSame([], $data['items']);
    }

    public function test_second_draft_of_same_discipline_returns_conflict_with_existing_id(): void
    {
        $this->actingAsRole('elec_design');

        $project = Project::factory()->create();
        $this->makeVersion($project, Discipline::ELEC, 1, BomStatus::EFFECTIVE);

        $first = $this->assertOkData($this->apiPost("/api/v1/projects/{$project->id}/bom/versions", [
            'discipline' => Discipline::ELEC->value,
        ]));

        $response = $this->apiPost("/api/v1/projects/{$project->id}/bom/versions", [
            'discipline' => Discipline::ELEC->value,
        ]);

        $data = $this->assertBusinessCode(40900, $response);
        $this->assertSame($first['id'], $data['id']);
        $this->assertSame(2, BomVersion::query()->count());
    }

    public function test_effective_version_cannot_be_edited(): void
    {
        $this->actingAsRole('elec_design');

        $project = Project::factory()->create();
        $material = Material::factory()->create();
        $effective = $this->makeVersion($project, Discipline::ELEC, 1, BomStatus::EFFECTIVE);
        BomItem::factory()->forVersion($effective)->forMaterial($material)->create(['qty' => '10.000']);

        $response = $this->apiPut("/api/v1/bom/versions/{$effective->id}", [
            'change_reason' => '试图直接改生效版本',
            'items' => [['material_id' => $material->id, 'qty' => '99.000', 'source' => 'WAREHOUSE', 'status' => 1]],
        ]);

        $this->assertBusinessCode(40900, $response);
        $this->assertSame('10.000', $effective->items()->first()->qty);
    }

    public function test_draft_items_are_replaced_wholesale(): void
    {
        $this->actingAsRole('elec_design');

        $project = Project::factory()->create();
        $keep = Material::factory()->create();
        $drop = Material::factory()->create();
        $fresh = Material::factory()->create();

        $draft = $this->makeVersion($project, Discipline::ELEC, 1, BomStatus::DRAFT);
        BomItem::factory()->forVersion($draft)->forMaterial($keep)->create(['qty' => '5.000']);
        BomItem::factory()->forVersion($draft)->forMaterial($drop)->create(['qty' => '7.000']);

        $data = $this->assertOkData($this->apiPut("/api/v1/bom/versions/{$draft->id}", [
            'change_reason' => '整体提交明细',
            'items' => [
                ['material_id' => $keep->id, 'qty' => '8.500', 'source' => 'WAREHOUSE', 'status' => 1, 'remark' => '改数量'],
                ['material_id' => $fresh->id, 'qty' => '2.000', 'source' => 'PURCHASE', 'status' => 1],
            ],
        ]));

        $this->assertCount(2, $data['items']);
        $this->assertSame('整体提交明细', $data['change_reason']);
        $this->assertSame('8.500', $data['items'][0]['qty']);
        $this->assertDatabaseMissing('bom_item', ['bom_version_id' => $draft->id, 'material_id' => $drop->id]);
        $this->assertDatabaseHas('bom_item', ['bom_version_id' => $draft->id, 'material_id' => $fresh->id, 'source' => 'PURCHASE']);
    }

    public function test_publish_obsoletes_previous_version_and_recalculates_planned_qty(): void
    {
        $this->actingAsRole('elec_design');

        $project = Project::factory()->create();
        $material = Material::factory()->create();

        $effective = $this->makeVersion($project, Discipline::ELEC, 1, BomStatus::EFFECTIVE);
        BomItem::factory()->forVersion($effective)->forMaterial($material)->create(['qty' => '10.000']);

        ProjectMaterialSummary::query()->create([
            'project_id' => $project->id,
            'material_id' => $material->id,
            'planned_qty' => '10.000',
            'issued_qty' => '4.000',
        ]);

        // 复制 → 改数量 → 发布
        $draft = $this->assertOkData($this->apiPost("/api/v1/projects/{$project->id}/bom/versions", [
            'discipline' => Discipline::ELEC->value,
        ]));

        $this->apiPut("/api/v1/bom/versions/{$draft['id']}", [
            'change_reason' => '扩容',
            'items' => [['material_id' => $material->id, 'qty' => '25.000', 'source' => 'WAREHOUSE', 'status' => 1]],
        ])->assertOk();

        $published = $this->assertOkData($this->apiPost("/api/v1/bom/versions/{$draft['id']}/publish", [
            'change_reason' => '客户追加需求',
        ]));

        $this->assertSame('EFFECTIVE', $published['status']);
        $this->assertNotNull($published['effective_at']);
        $this->assertSame('客户追加需求', $published['change_reason']);

        // 旧版本作废
        $this->assertSame(BomStatus::OBSOLETE->value, $effective->refresh()->status->value);

        // planned_qty 由 RecalculateProjectPlanned 重算（测试队列 sync），issued_qty 不受影响
        $summary = ProjectMaterialSummary::query()
            ->where('project_id', $project->id)
            ->where('material_id', $material->id)
            ->first();

        $this->assertSame('25.000', $summary->planned_qty);
        $this->assertSame('4.000', $summary->issued_qty);
        // 净消耗 = issued - returned = 4 - 0
        $this->assertSame('4.000', $summary->net_consumed);
    }

    public function test_publish_requires_change_reason_except_first_version(): void
    {
        $this->actingAsRole('elec_design');

        $project = Project::factory()->create();
        $material = Material::factory()->create();

        // 首个版本（version_no=1）可不填变更原因
        $first = $this->makeVersion($project, Discipline::ELEC, 1, BomStatus::DRAFT);
        BomItem::factory()->forVersion($first)->forMaterial($material)->create(['qty' => '3.000']);

        $this->assertOkData($this->apiPost("/api/v1/bom/versions/{$first->id}/publish", []));
        $this->assertSame(BomStatus::EFFECTIVE->value, $first->refresh()->status->value);

        // 第二个版本必须填变更原因
        $second = $this->assertOkData($this->apiPost("/api/v1/projects/{$project->id}/bom/versions", [
            'discipline' => Discipline::ELEC->value,
        ]));

        $this->assertBusinessCode(40001, $this->apiPost("/api/v1/bom/versions/{$second['id']}/publish", []));
        $this->assertSame(BomStatus::DRAFT->value, BomVersion::query()->find($second['id'])->status->value);
    }

    public function test_only_draft_can_be_deleted(): void
    {
        $this->actingAsRole('elec_design');

        $project = Project::factory()->create();
        $material = Material::factory()->create();

        $effective = $this->makeVersion($project, Discipline::ELEC, 1, BomStatus::EFFECTIVE);
        BomItem::factory()->forVersion($effective)->forMaterial($material)->create();
        $draft = $this->makeVersion($project, Discipline::MECH, 1, BomStatus::DRAFT);
        BomItem::factory()->forVersion($draft)->forMaterial($material)->create();

        $this->assertBusinessCode(40900, $this->apiDelete("/api/v1/bom/versions/{$effective->id}"));
        $this->assertDatabaseHas('bom_version', ['id' => $effective->id]);

        $this->assertOkData($this->apiDelete("/api/v1/bom/versions/{$draft->id}"));
        $this->assertDatabaseMissing('bom_version', ['id' => $draft->id]);
        $this->assertDatabaseMissing('bom_item', ['bom_version_id' => $draft->id]);
    }

    public function test_show_returns_version_detail_with_items(): void
    {
        $this->actingAsRole('elec_design');

        $project = Project::factory()->create();
        $material = Material::factory()->create(['code' => 'MAT-DETAIL']);
        $effective = $this->makeVersion($project, Discipline::ELEC, 1, BomStatus::EFFECTIVE);
        BomItem::factory()->forVersion($effective)->forMaterial($material)->create([
            'qty' => '9.000',
            'source' => BomItemSource::PURCHASE->value,
        ]);

        $data = $this->assertOkData($this->apiGet("/api/v1/bom/versions/{$effective->id}"));

        $this->assertSame($effective->id, $data['id']);
        $this->assertSame($project->code, $data['project_code']);
        $this->assertSame('EFFECTIVE', $data['status']);
        $this->assertFalse($data['is_editable']);
        $this->assertFalse($data['can_publish']);
        $this->assertSame(1, $data['items_count']);
        $this->assertSame(1, $data['total_items_count']);
        $this->assertSame('MAT-DETAIL', $data['items'][0]['material_code']);
        $this->assertSame('9.000', $data['items'][0]['qty']);
        $this->assertSame('采购直发', $data['items'][0]['source_label']);
        // 未发生领料 → 行可删除
        $this->assertFalse($data['items'][0]['locked_by_outbound']);
    }

    public function test_role_without_bom_permission_is_forbidden(): void
    {
        $project = Project::factory()->create();
        $this->actingAsRole('warehouse');

        $this->assertBusinessCode(40300, $this->apiGet("/api/v1/projects/{$project->id}/bom/versions"));
    }

    private function makeVersion(Project $project, Discipline $discipline, int $versionNo, BomStatus $status): BomVersion
    {
        return BomVersion::factory()->forProject($project)->create([
            'discipline' => $discipline->value,
            'version_no' => $versionNo,
            'status' => $status->value,
            'effective_at' => $status === BomStatus::EFFECTIVE ? now() : null,
            'change_reason' => '测试版本',
        ]);
    }
}
