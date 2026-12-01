<?php

declare(strict_types=1);

namespace Tests\Feature\Outbound;

use App\Models\BomItem;
use App\Models\BomVersion;
use App\Models\Material;
use App\Models\Project;
use App\Services\InventoryService;
use App\Services\OutboundOrderService;
use App\Services\ReturnOrderService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ApiTestHelpers;
use Tests\TestCase;

/**
 * 领料页 BOM 行接口测试（§7.1 交付要求 4）：需求 / 已领 / 已退 / 剩余可领，
 * 以及出库详情明细的 returned_qty / returnable_qty / 扁平物料字段（前端契约）。
 */
class OutboundBomLinesTest extends TestCase
{
    use ApiTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_bom_lines_returns_demand_issued_returned_remaining(): void
    {
        $warehouse = $this->makeWarehouse();
        $m1 = Material::factory()->create();
        $m2 = Material::factory()->create();
        $project = Project::factory()->running()->create();
        $bom = BomVersion::factory()->effective()->forProject($project)->create();
        BomItem::factory()->forVersion($bom)->forMaterial($m1)->qty('10')->create();
        BomItem::factory()->forVersion($bom)->forMaterial($m2)->qty('5')->create();

        $service = app(InventoryService::class);
        $service->increase($m1->id, $warehouse->id, '100');
        $service->increase($m2->id, $warehouse->id, '100');

        $admin = $this->actingAsRole('admin');

        // m1 确认领 4
        $outbound = app(OutboundOrderService::class);
        $order = $outbound->store([
            'project_id' => $project->id,
            'warehouse_id' => $warehouse->id,
            'bom_version_id' => $bom->id,
            'items' => [['material_id' => $m1->id, 'apply_qty' => '4']],
        ], $admin);
        $outbound->submit($order->id, $admin);
        $outbound->approve($order->id, $admin);
        $outbound->confirm($order->id, $admin);

        // m1 退库良品 1
        $returns = app(ReturnOrderService::class);
        $return = $returns->store([
            'project_id' => $project->id,
            'warehouse_id' => $warehouse->id,
            'outbound_order_id' => $order->id,
            'items' => [['material_id' => $m1->id, 'good_qty' => '1', 'scrap_qty' => '0']],
        ], $admin);
        $returns->confirm($return->id, $admin);

        $data = $this->assertOkData($this->apiGet('/api/v1/outbound-orders/bom-lines', ['project_id' => $project->id]));

        $byMaterial = [];
        foreach ($data as $line) {
            $byMaterial[$line['material_id']] = $line;
        }

        $this->assertSame('10.000', $byMaterial[$m1->id]['bom_qty']);
        $this->assertSame('4.000', $byMaterial[$m1->id]['issued_qty']);
        $this->assertSame('1.000', $byMaterial[$m1->id]['returned_qty']);
        $this->assertSame('7.000', $byMaterial[$m1->id]['remaining_qty']);
        $this->assertSame($bom->id, $byMaterial[$m1->id]['bom_version_id']);
        $this->assertSame('WAREHOUSE', $byMaterial[$m1->id]['source']);
        $this->assertArrayHasKey('code', $byMaterial[$m1->id]['material']);

        $this->assertSame('5.000', $byMaterial[$m2->id]['bom_qty']);
        $this->assertSame('0.000', $byMaterial[$m2->id]['issued_qty']);
        $this->assertSame('0.000', $byMaterial[$m2->id]['returned_qty']);
        $this->assertSame('5.000', $byMaterial[$m2->id]['remaining_qty']);

        // 出库详情明细附带 returned_qty / returnable_qty / 扁平物料字段（前端退库页契约）
        $detail = $this->assertOkData($this->apiGet("/api/v1/outbound-orders/{$order->id}"));
        $item = $detail['items'][0];
        $this->assertSame('1.000', $item['returned_qty']);
        $this->assertSame('3.000', $item['returnable_qty']); // actual 4 − 已退 1
        $this->assertSame($m1->code, $item['material_code']);
        $this->assertSame($m1->name, $item['material_name']);
        $this->assertArrayHasKey('spec', $item);
        $this->assertArrayHasKey('unit', $item);
        // 详情冗余名称字段
        $this->assertSame($project->name, $detail['project_name']);
        $this->assertSame($warehouse->name, $detail['warehouse_name']);
        $this->assertSame(1, $detail['bom_version_no']);
        $this->assertArrayHasKey('discipline', $detail);
        $this->assertArrayHasKey('created_by_name', $detail);
        $this->assertArrayHasKey('confirmed_by_name', $detail);
    }

    public function test_bom_lines_filter_by_version_and_validation(): void
    {
        $warehouse = $this->makeWarehouse();
        $m1 = Material::factory()->create();
        $m2 = Material::factory()->create();
        $project = Project::factory()->running()->create();
        $bomA = BomVersion::factory()->effective()->forProject($project)->create();
        $bomB = BomVersion::factory()->effective()->mech()->version(2)->forProject($project)->create();
        BomItem::factory()->forVersion($bomA)->forMaterial($m1)->qty('10')->create();
        BomItem::factory()->forVersion($bomB)->forMaterial($m2)->qty('5')->create();

        $this->actingAsRole('warehouse', [$warehouse->id]);

        // 不传版本 → 合并全部 EFFECTIVE 版本
        $data = $this->assertOkData($this->apiGet('/api/v1/outbound-orders/bom-lines', ['project_id' => $project->id]));
        $this->assertCount(2, $data);

        // 指定版本 → 只返回该版本行
        $data = $this->assertOkData($this->apiGet('/api/v1/outbound-orders/bom-lines', [
            'project_id' => $project->id,
            'bom_version_id' => $bomB->id,
        ]));
        $this->assertCount(1, $data);
        $this->assertSame($m2->id, $data[0]['material_id']);

        // 缺少 project_id → 40001（中文消息）
        $response = $this->apiGet('/api/v1/outbound-orders/bom-lines');
        $this->assertBusinessCode(40001, $response);
        $this->assertSame('项目必须选择', $response->json('msg'));

        // 版本不属于该项目 → 40400
        $otherProject = Project::factory()->create();
        $otherBom = BomVersion::factory()->effective()->forProject($otherProject)->create();
        $this->assertBusinessCode(40400, $this->apiGet('/api/v1/outbound-orders/bom-lines', [
            'project_id' => $project->id,
            'bom_version_id' => $otherBom->id,
        ]));
    }
}
