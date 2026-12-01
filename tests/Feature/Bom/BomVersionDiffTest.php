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
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ApiTestHelpers;
use Tests\TestCase;

/**
 * BOM 版本对比（GET /bom/versions/{a}/diff/{b}，《开发要求》5.3）。
 */
class BomVersionDiffTest extends TestCase
{
    use ApiTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_diff_returns_added_removed_changed_with_summary(): void
    {
        $this->actingAsRole('elec_design');

        $project = Project::factory()->create();
        $changed = Material::factory()->create(['code' => 'MAT-CHG']);
        $removed = Material::factory()->create(['code' => 'MAT-RM']);
        $added = Material::factory()->create(['code' => 'MAT-ADD']);
        $same = Material::factory()->create(['code' => 'MAT-SAME']);

        $a = $this->makeVersion($project, 1, BomStatus::EFFECTIVE);
        $this->makeItem($a, $changed, '10.000', BomItemSource::WAREHOUSE);
        $this->makeItem($a, $removed, '5.000', BomItemSource::WAREHOUSE);
        $this->makeItem($a, $same, '2.000', BomItemSource::PURCHASE);

        $b = $this->makeVersion($project, 2, BomStatus::DRAFT);
        $this->makeItem($b, $changed, '12.500', BomItemSource::PURCHASE);
        $this->makeItem($b, $same, '2.000', BomItemSource::PURCHASE);
        $this->makeItem($b, $added, '3.000', BomItemSource::WAREHOUSE);

        $data = $this->assertOkData($this->apiGet("/api/v1/bom/versions/{$a->id}/diff/{$b->id}"));

        // summary 计数
        $this->assertSame(1, $data['summary']['added']);
        $this->assertSame(1, $data['summary']['removed']);
        $this->assertSame(1, $data['summary']['changed']);
        $this->assertSame(1, $data['summary']['unchanged']);
        $this->assertSame(3, $data['summary']['a_item_count']);
        $this->assertSame(3, $data['summary']['b_item_count']);

        // changed：数量 + 来源变化都带 before/after
        $line = $data['changed'][0];
        $this->assertSame($changed->id, $line['material_id']);
        $this->assertSame('MAT-CHG', $line['material_code']);
        $this->assertSame('10.000', $line['before_qty']);
        $this->assertSame('12.500', $line['after_qty']);
        $this->assertSame('WAREHOUSE', $line['before_source']);
        $this->assertSame('PURCHASE', $line['after_source']);
        $this->assertTrue($line['qty_changed']);
        $this->assertTrue($line['source_changed']);
        $this->assertFalse($line['status_changed']);

        // added / removed
        $this->assertSame('MAT-ADD', $data['added'][0]['material_code']);
        $this->assertSame('3.000', $data['added'][0]['qty']);
        $this->assertSame('MAT-RM', $data['removed'][0]['material_code']);

        // 版本摘要
        $this->assertSame($a->id, $data['version_a']['id']);
        $this->assertSame(1, $data['version_a']['version_no']);
        $this->assertSame('EFFECTIVE', $data['version_a']['status']);
        $this->assertSame($b->id, $data['version_b']['id']);
        $this->assertSame('DRAFT', $data['version_b']['status']);
    }

    public function test_diff_reports_status_change_and_remark(): void
    {
        $this->actingAsRole('elec_design');

        $project = Project::factory()->create();
        $material = Material::factory()->create();

        $a = $this->makeVersion($project, 1, BomStatus::EFFECTIVE);
        $this->makeItem($a, $material, '6.000', BomItemSource::WAREHOUSE, 1);

        $b = $this->makeVersion($project, 2, BomStatus::DRAFT);
        $this->makeItem($b, $material, '6.000', BomItemSource::WAREHOUSE, 0);

        $data = $this->assertOkData($this->apiGet("/api/v1/bom/versions/{$a->id}/diff/{$b->id}"));

        $this->assertSame(0, $data['summary']['added']);
        $this->assertSame(0, $data['summary']['removed']);
        $this->assertSame(1, $data['summary']['changed']);

        $line = $data['changed'][0];
        $this->assertSame(1, $line['before_status']);
        $this->assertSame(0, $line['after_status']);
        $this->assertTrue($line['status_changed']);
        $this->assertFalse($line['qty_changed']);
        $this->assertSame('6.000', $line['before_qty']);
        $this->assertSame('6.000', $line['after_qty']);
    }

    public function test_diff_without_changes_returns_empty_groups(): void
    {
        $this->actingAsRole('elec_design');

        $project = Project::factory()->create();
        $material = Material::factory()->create();

        $a = $this->makeVersion($project, 1, BomStatus::EFFECTIVE);
        $this->makeItem($a, $material, '6.000', BomItemSource::WAREHOUSE);
        $b = $this->makeVersion($project, 2, BomStatus::DRAFT);
        $this->makeItem($b, $material, '6.000', BomItemSource::WAREHOUSE);

        $data = $this->assertOkData($this->apiGet("/api/v1/bom/versions/{$a->id}/diff/{$b->id}"));

        $this->assertSame([], $data['added']);
        $this->assertSame([], $data['removed']);
        $this->assertSame([], $data['changed']);
        $this->assertSame(1, $data['summary']['unchanged']);
    }

    public function test_diff_across_projects_is_rejected(): void
    {
        $this->actingAsRole('elec_design');

        $first = Project::factory()->create();
        $second = Project::factory()->create();

        $a = $this->makeVersion($first, 1, BomStatus::EFFECTIVE);
        $b = $this->makeVersion($second, 1, BomStatus::EFFECTIVE, Discipline::MECH);

        $this->assertBusinessCode(40900, $this->apiGet("/api/v1/bom/versions/{$a->id}/diff/{$b->id}"));
    }

    private function makeVersion(Project $project, int $versionNo, BomStatus $status, Discipline $discipline = Discipline::ELEC): BomVersion
    {
        return BomVersion::factory()->forProject($project)->create([
            'discipline' => $discipline->value,
            'version_no' => $versionNo,
            'status' => $status->value,
            'effective_at' => $status === BomStatus::EFFECTIVE ? now() : null,
        ]);
    }

    private function makeItem(BomVersion $version, Material $material, string $qty, BomItemSource $source, int $status = 1): BomItem
    {
        return BomItem::factory()->forVersion($version)->forMaterial($material)->create([
            'qty' => $qty,
            'source' => $source->value,
            'status' => $status,
        ]);
    }
}
