<?php

declare(strict_types=1);

namespace Tests\Feature\Report;

use App\Enums\BizType;
use App\Enums\BomItemSource;
use App\Enums\Discipline;
use App\Models\BomItem;
use App\Models\BomVersion;
use App\Models\Material;
use App\Models\Project;
use App\Models\ProjectMaterialSummary;
use App\Models\Warehouse;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\ApiTestHelpers;
use Tests\TestCase;

/**
 * 消耗报表与 CSV 导出（《开发要求》5.5 / 9.2，docs/CONVENTIONS.md 7.3）。
 *
 * 只读 project_material_summary；warehouse_id / 时间范围走流水存在性过滤 + 数据权限。
 */
class ConsumptionReportTest extends TestCase
{
    use ApiTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_report_returns_rows_summary_and_pagination(): void
    {
        $this->actingAsRole('admin');

        [$p1, $p2, $m1, $m2, $m3] = $this->seedSummaries();

        $data = $this->assertOkData($this->apiGet('/api/v1/reports/consumption', ['page' => 1, 'size' => 2]));

        $this->assertSame(3, $data['total']);
        $this->assertSame(1, $data['page']);
        $this->assertSame(2, $data['size']);
        $this->assertCount(2, $data['list']);

        $row = $data['list'][0];
        $this->assertSame($p1->code, $row['project_code']);
        $this->assertSame($m1->code, $row['material_code']);
        $this->assertArrayHasKey('material_name', $row);
        $this->assertArrayHasKey('unit', $row);
        $this->assertArrayHasKey('category_name', $row);
        $this->assertSame('10.000', $row['planned_qty']);
        $this->assertSame('6.000', $row['net_consumed']);
        $this->assertSame('7.000', $row['total_consumed']);
        $this->assertSame('-3.000', $row['variance']);
        $this->assertSame('-0.3000', $row['variance_rate']);

        // 合计行覆盖全部过滤结果（不受分页影响）
        $this->assertSame('19.000', $data['summary']['planned_qty']);
        $this->assertSame('14.000', $data['summary']['issued_qty']);
        $this->assertSame('2.000', $data['summary']['returned_qty']);
        $this->assertSame('1.000', $data['summary']['scrap_qty']);
        $this->assertSame('1.000', $data['summary']['direct_qty']);
        $this->assertSame('12.000', $data['summary']['net_consumed']);
        $this->assertSame('13.000', $data['summary']['total_consumed']);
        $this->assertSame('-6.000', $data['summary']['variance']);
        $this->assertSame('-0.3157', $data['summary']['variance_rate']);
        $this->assertSame(3, $data['summary']['material_count']);
    }

    public function test_report_filters_by_project_and_material_keyword(): void
    {
        $this->actingAsRole('admin');

        [$p1, $p2, $m1, $m2, $m3] = $this->seedSummaries();

        $data = $this->assertOkData($this->apiGet('/api/v1/reports/consumption', ['project_id' => $p1->id]));
        $this->assertSame(2, $data['total']);
        $this->assertSame('15.000', $data['summary']['planned_qty']);
        $this->assertSame('12.000', $data['summary']['total_consumed']);
        $this->assertSame('-3.000', $data['summary']['variance']);
        $this->assertSame('-0.2000', $data['summary']['variance_rate']);

        $data = $this->assertOkData($this->apiGet('/api/v1/reports/consumption', ['material_keyword' => $m3->code]));
        $this->assertSame(1, $data['total']);
        $this->assertSame($m3->id, $data['list'][0]['material_id']);

        // 关键字命中物料名称
        $data = $this->assertOkData($this->apiGet('/api/v1/reports/consumption', ['material_keyword' => '名称一号']));
        $this->assertSame(1, $data['total']);
        $this->assertSame($m1->id, $data['list'][0]['material_id']);
    }

    public function test_report_filters_by_discipline_of_effective_bom(): void
    {
        $this->actingAsRole('admin');

        [$p1, $p2, $m1, $m2, $m3] = $this->seedSummaries();

        // p1 的 ELEC 生效 BOM 只含 m1
        $version = BomVersion::factory()->forProject($p1)->effective()->create([
            'discipline' => Discipline::ELEC->value,
            'version_no' => 1,
        ]);
        BomItem::factory()->forVersion($version)->forMaterial($m1)->create([
            'qty' => '10.000',
            'source' => BomItemSource::WAREHOUSE->value,
        ]);

        $data = $this->assertOkData($this->apiGet('/api/v1/reports/consumption', [
            'project_id' => $p1->id,
            'discipline' => Discipline::ELEC->value,
        ]));
        $this->assertSame(1, $data['total']);
        $this->assertSame('ELEC', $data['list'][0]['discipline']);
        $this->assertSame('电气', $data['list'][0]['discipline_label']);
        $this->assertSame('WAREHOUSE', $data['list'][0]['source']);

        $data = $this->assertOkData($this->apiGet('/api/v1/reports/consumption', [
            'project_id' => $p1->id,
            'discipline' => Discipline::MECH->value,
        ]));
        $this->assertSame(0, $data['total']);
        $this->assertSame('0.000', $data['summary']['planned_qty']);

        // 无 BOM 归属的物料标记为 UNASSIGNED
        $data = $this->assertOkData($this->apiGet('/api/v1/reports/consumption', ['project_id' => $p1->id]));
        $this->assertSame('UNASSIGNED', $data['list'][1]['discipline']);
    }

    public function test_report_filters_by_warehouse_and_rejects_unauthorized_warehouse(): void
    {
        [$p1, $p2, $m1, $m2, $m3] = $this->seedSummaries();
        [$w1, $w2] = [Warehouse::factory()->rawType()->create(), Warehouse::factory()->semi()->create()];

        $this->makeTxn($p1->id, $m1->id, $w1->id, '2026-05-10 08:00:00');
        $this->makeTxn($p1->id, $m2->id, $w1->id, '2026-07-10 08:00:00');
        $this->makeTxn($p2->id, $m3->id, $w2->id, '2026-05-20 08:00:00');

        $this->actingAsRole('admin');

        // warehouse_id 只做存在性过滤：数量仍取汇总表
        $data = $this->assertOkData($this->apiGet('/api/v1/reports/consumption', ['warehouse_id' => $w1->id]));
        $this->assertSame(2, $data['total']);
        $this->assertSame('8.000', $data['list'][0]['issued_qty']);

        $data = $this->assertOkData($this->apiGet('/api/v1/reports/consumption', ['warehouse_id' => $w2->id]));
        $this->assertSame(1, $data['total']);
        $this->assertSame($m3->id, $data['list'][0]['material_id']);

        // 时间范围：命中 5 月的只有 m1 / m3
        $data = $this->assertOkData($this->apiGet('/api/v1/reports/consumption', [
            'start_date' => '2026-05-01',
            'end_date' => '2026-05-31',
        ]));
        $this->assertSame(2, $data['total']);

        // 越权仓库 → 40301
        $user = $this->actingAsRole('warehouse');
        $user->warehouses()->sync([$w1->id]);

        $this->assertBusinessCode(40301, $this->apiGet('/api/v1/reports/consumption', ['warehouse_id' => $w2->id]));
        $this->assertOkData($this->apiGet('/api/v1/reports/consumption', ['warehouse_id' => $w1->id]));
    }

    public function test_export_returns_csv_with_bom_and_total_row(): void
    {
        $this->actingAsRole('admin');

        [$p1, $p2, $m1, $m2, $m3] = $this->seedSummaries();

        $response = $this->getJson('/api/v1/reports/consumption/export?project_id='.$p1->id);
        $response->assertOk();

        $this->assertStringStartsWith('text/csv', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment; filename="consumption-', (string) $response->headers->get('Content-Disposition'));

        $content = (string) $response->getContent();

        // UTF-8 BOM，Excel 可直接打开
        $this->assertSame("\xEF\xBB\xBF", substr($content, 0, 3));
        $this->assertStringContainsString('项目编码,项目名称,物料编码', $content);
        $this->assertStringContainsString($m1->code, $content);
        $this->assertStringContainsString($m2->code, $content);
        $this->assertStringNotContainsString($m3->code, $content);
        $this->assertStringContainsString('合计', $content);
        // 合计行数量（p1：计划 15、总消耗 12）
        $this->assertStringContainsString('15.000', $content);
        $this->assertStringContainsString('12.000', $content);

        $lines = array_values(array_filter(explode("\n", trim(substr($content, 3)))));
        $this->assertCount(4, $lines); // 表头 + 2 行明细 + 合计
    }

    /**
     * @return array{0: Project, 1: Project, 2: Material, 3: Material, 4: Material}
     */
    private function seedSummaries(): array
    {
        $p1 = Project::factory()->create(['code' => 'PRJ-RPT-1']);
        $p2 = Project::factory()->create(['code' => 'PRJ-RPT-2']);

        $m1 = Material::factory()->create(['code' => 'MAT-R-1', 'name' => '名称一号']);
        $m2 = Material::factory()->create(['code' => 'MAT-R-2', 'name' => '名称二号']);
        $m3 = Material::factory()->create(['code' => 'MAT-R-3', 'name' => '名称三号']);

        $this->makeSummary($p1->id, $m1->id, ['planned' => '10.000', 'issued' => '8.000', 'returned' => '2.000', 'direct' => '1.000']);
        $this->makeSummary($p1->id, $m2->id, ['planned' => '5.000', 'issued' => '5.000']);
        $this->makeSummary($p2->id, $m3->id, ['planned' => '4.000', 'issued' => '1.000', 'scrap' => '1.000']);

        return [$p1, $p2, $m1, $m2, $m3];
    }

    /**
     * @param  array<string, string>  $qty
     */
    private function makeSummary(int $projectId, int $materialId, array $qty): void
    {
        ProjectMaterialSummary::query()->create([
            'project_id' => $projectId,
            'material_id' => $materialId,
            'planned_qty' => $qty['planned'] ?? '0.000',
            'issued_qty' => $qty['issued'] ?? '0.000',
            'returned_qty' => $qty['returned'] ?? '0.000',
            'scrap_qty' => $qty['scrap'] ?? '0.000',
            'direct_qty' => $qty['direct'] ?? '0.000',
        ]);
    }

    private function makeTxn(int $projectId, int $materialId, int $warehouseId, string $createdAt): void
    {
        DB::table('inventory_txn')->insert([
            'biz_type' => BizType::OUT->value,
            'biz_no' => 'OB-RPT',
            'material_id' => $materialId,
            'warehouse_id' => $warehouseId,
            'location_id' => 0,
            'change_qty' => '-1.000',
            'before_qty' => '1.000',
            'after_qty' => '0.000',
            'project_id' => $projectId,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }
}
