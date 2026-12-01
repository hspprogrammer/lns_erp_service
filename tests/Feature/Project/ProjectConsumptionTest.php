<?php

declare(strict_types=1);

namespace Tests\Feature\Project;

use App\Enums\BizType;
use App\Enums\BomItemSource;
use App\Enums\Discipline;
use App\Models\BomItem;
use App\Models\BomVersion;
use App\Models\InventoryTxn;
use App\Models\Material;
use App\Models\Project;
use App\Models\ProjectMaterialSummary;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\ApiTestHelpers;
use Tests\TestCase;

/**
 * 项目消耗统计口径（《开发要求》5.5，docs/CONVENTIONS.md 7.3）。
 *
 * 净消耗 = 累计 OUT − 累计 RETURN；总消耗 = 净消耗 + direct；差异 = 总消耗 − 计划；
 * 数据源只有 project_material_summary（禁止实时 SUM 流水）。
 */
class ProjectConsumptionTest extends TestCase
{
    use ApiTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_consumption_metrics_follow_documented_formula(): void
    {
        $this->actingAsRole('admin');

        $project = Project::factory()->create();
        $material = Material::factory()->create(['code' => 'MAT-CONS-001', 'name' => '接触器', 'spec' => 'CJX2', 'unit' => 'PCS']);

        $this->makeSummary($project->id, $material->id, [
            'planned' => '10.000', 'issued' => '8.000', 'returned' => '2.000', 'scrap' => '1.000', 'direct' => '3.000',
        ]);

        $data = $this->assertOkData($this->apiGet("/api/v1/projects/{$project->id}/consumption"));

        $this->assertSame('material', $data['group_by']);
        $row = $data['list'][0];

        $this->assertSame('MAT-CONS-001', $row['material_code']);
        $this->assertSame('接触器', $row['material_name']);
        $this->assertSame('10.000', $row['planned_qty']);
        $this->assertSame('8.000', $row['issued_qty']);
        $this->assertSame('2.000', $row['returned_qty']);
        $this->assertSame('1.000', $row['scrap_qty']);
        $this->assertSame('3.000', $row['direct_qty']);
        // 净消耗 = 8 - 2
        $this->assertSame('6.000', $row['net_consumed']);
        // 总消耗 = 净消耗 6 + 直发 3
        $this->assertSame('9.000', $row['total_consumed']);
        // 差异 = 9 - 10
        $this->assertSame('-1.000', $row['variance']);
        $this->assertSame('-0.1000', $row['variance_rate']);
        $this->assertFalse($row['is_over_planned']);

        // 合计行与明细同口径
        $this->assertSame('9.000', $data['summary']['total_consumed']);
        $this->assertSame('-1.000', $data['summary']['variance']);
        $this->assertSame(1, $data['summary']['material_count']);
    }

    public function test_consumption_only_reads_summary_table(): void
    {
        $this->actingAsRole('admin');

        $project = Project::factory()->create();
        $material = Material::factory()->create();

        $this->makeSummary($project->id, $material->id, ['issued' => '5.000']);

        // 大量未汇总的流水：报表不得实时 SUM，因此结果不变
        DB::table('inventory_txn')->insert([
            'biz_type' => BizType::OUT->value,
            'biz_no' => 'OB-X',
            'material_id' => $material->id,
            'warehouse_id' => null,
            'location_id' => 0,
            'change_qty' => '-500.000',
            'before_qty' => '500.000',
            'after_qty' => '0.000',
            'project_id' => $project->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $data = $this->assertOkData($this->apiGet("/api/v1/projects/{$project->id}/consumption"));

        $this->assertSame('5.000', $data['list'][0]['issued_qty']);
        $this->assertSame('5.000', $data['list'][0]['net_consumed']);
        $this->assertSame(1, InventoryTxn::query()->count());
    }

    public function test_group_by_discipline_and_source(): void
    {
        $this->actingAsRole('admin');

        $project = Project::factory()->create();
        $elec = Material::factory()->create(['code' => 'MAT-E']);
        $mech = Material::factory()->create(['code' => 'MAT-M']);
        $orphan = Material::factory()->create(['code' => 'MAT-O']);

        // ELEC 生效版本：仓库领用；MECH 生效版本：采购直发
        $this->makeEffectiveBom($project, Discipline::ELEC, [[$elec, '10.000', BomItemSource::WAREHOUSE]]);
        $this->makeEffectiveBom($project, Discipline::MECH, [[$mech, '4.000', BomItemSource::PURCHASE]]);

        $this->makeSummary($project->id, $elec->id, ['planned' => '10.000', 'issued' => '6.000']);
        $this->makeSummary($project->id, $mech->id, ['planned' => '4.000', 'direct' => '4.000']);
        // 不在任何生效 BOM 里的物料 → UNASSIGNED 分组
        $this->makeSummary($project->id, $orphan->id, ['issued' => '1.000', 'returned' => '1.000']);

        $byDiscipline = $this->assertOkData($this->apiGet("/api/v1/projects/{$project->id}/consumption", ['group_by' => 'discipline']));

        $this->assertSame('discipline', $byDiscipline['group_by']);
        $this->assertCount(3, $byDiscipline['list']);
        $this->assertSame(['ELEC', 'MECH', 'UNASSIGNED'], array_column($byDiscipline['list'], 'discipline'));
        $this->assertSame('6.000', $byDiscipline['list'][0]['net_consumed']);
        $this->assertSame('4.000', $byDiscipline['list'][1]['total_consumed']);
        $this->assertSame('0.000', $byDiscipline['list'][2]['net_consumed']);
        $this->assertSame(3, $byDiscipline['summary']['group_count']);
        $this->assertSame('10.000', $byDiscipline['summary']['total_consumed']);

        $bySource = $this->assertOkData($this->apiGet("/api/v1/projects/{$project->id}/consumption", ['group_by' => 'source']));

        $this->assertSame(['WAREHOUSE', 'PURCHASE', 'UNASSIGNED'], array_column($bySource['list'], 'source'));
        $this->assertSame('6.000', $bySource['list'][0]['net_consumed']);
        $this->assertSame('4.000', $bySource['list'][1]['direct_qty']);
    }

    public function test_variance_rate_is_null_when_no_planned_qty(): void
    {
        $this->actingAsRole('admin');

        $project = Project::factory()->create();
        $material = Material::factory()->create();
        $this->makeSummary($project->id, $material->id, ['planned' => '0.000', 'direct' => '2.500']);

        $data = $this->assertOkData($this->apiGet("/api/v1/projects/{$project->id}/consumption"));

        $this->assertNull($data['list'][0]['variance_rate']);
        $this->assertSame('2.500', $data['list'][0]['total_consumed']);
        $this->assertSame('2.500', $data['list'][0]['variance']);
        $this->assertTrue($data['list'][0]['is_over_planned']);
    }

    public function test_material_keyword_filters_rows(): void
    {
        $this->actingAsRole('admin');

        $project = Project::factory()->create();
        $hit = Material::factory()->create(['code' => 'MAT-HIT-1', 'name' => '断路器']);
        $miss = Material::factory()->create(['code' => 'MAT-MISS-1', 'name' => '轴承']);
        $this->makeSummary($project->id, $hit->id, ['issued' => '1.000']);
        $this->makeSummary($project->id, $miss->id, ['issued' => '2.000']);

        $data = $this->assertOkData($this->apiGet("/api/v1/projects/{$project->id}/consumption", ['material_keyword' => 'MAT-HIT']));

        $this->assertCount(1, $data['list']);
        $this->assertSame('MAT-HIT-1', $data['list'][0]['material_code']);
        $this->assertSame('1.000', $data['summary']['issued_qty']);
    }

    public function test_consumption_requires_report_permission(): void
    {
        $project = Project::factory()->create();
        // warehouse 角色持有 report.consumption.view，但未持有 project.view；此接口挂 report.consumption.view
        $this->actingAsRole('warehouse');

        $this->assertOkData($this->apiGet("/api/v1/projects/{$project->id}/consumption"));
    }

    /**
     * @param  array<string, string>  $qty
     */
    private function makeSummary(int $projectId, int $materialId, array $qty): ProjectMaterialSummary
    {
        return ProjectMaterialSummary::query()->create([
            'project_id' => $projectId,
            'material_id' => $materialId,
            'planned_qty' => $qty['planned'] ?? '0.000',
            'issued_qty' => $qty['issued'] ?? '0.000',
            'returned_qty' => $qty['returned'] ?? '0.000',
            'scrap_qty' => $qty['scrap'] ?? '0.000',
            'direct_qty' => $qty['direct'] ?? '0.000',
        ]);
    }

    /**
     * @param  list<array{0: Material, 1: string, 2: BomItemSource}>  $lines
     */
    private function makeEffectiveBom(Project $project, Discipline $discipline, array $lines): BomVersion
    {
        $version = BomVersion::factory()->forProject($project)->effective()->create([
            'discipline' => $discipline->value,
            'version_no' => BomVersion::nextVersionNo($project->id, $discipline),
        ]);

        foreach ($lines as [$material, $qty, $source]) {
            BomItem::factory()->forVersion($version)->forMaterial($material)->create([
                'qty' => $qty,
                'source' => $source->value,
                'status' => 1,
            ]);
        }

        return $version;
    }
}
