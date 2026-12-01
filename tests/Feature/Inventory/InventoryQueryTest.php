<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Models\Material;
use App\Models\Warehouse;
use App\Services\InventoryService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ApiTestHelpers;
use Tests\TestCase;

/**
 * 库存查询接口测试（§7.4）：列表分页/关键字/仓库/物料/时间范围、has_stock/low_stock、
 * 低库存预警、流水查询、数据权限（accessibleWarehouseIds 过滤 + 越权 40301）。
 */
class InventoryQueryTest extends TestCase
{
    use ApiTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // RefreshDatabase 每个测试回滚，静态 seeded 标记会失真，这里显式重播角色权限
        $this->seed(RolePermissionSeeder::class);
    }

    /**
     * @return array{0: Warehouse, 1: Warehouse, 2: Material, 3: Material}
     */
    private function makeData(): array
    {
        $w1 = $this->makeWarehouse();
        $w2 = $this->makeWarehouse();
        $m1 = Material::factory()->safetyQty('10')->create();
        $m2 = Material::factory()->safetyQty('100')->create();

        $service = app(InventoryService::class);
        $service->increase($m1->id, $w1->id, '50');
        $service->increase($m2->id, $w1->id, '5');
        $service->increase($m1->id, $w2->id, '7');

        return [$w1, $w2, $m1, $m2];
    }

    public function test_inventory_list_pagination_filters_and_snake_case_fields(): void
    {
        [$w1, , $m1] = $this->makeData();
        $this->actingAsRole('warehouse', [$w1->id]);

        $data = $this->assertOkData($this->apiGet('/api/v1/inventory', ['page' => 1, 'size' => 10]));
        $this->assertSame(2, $data['total']);
        $this->assertCount(2, $data['list']);

        $row = collect($data['list'])->firstWhere('material_id', $m1->id);
        // 前端契约字段：available_qty + 扁平 material/warehouse 字段
        foreach (['id', 'material_id', 'warehouse_id', 'qty', 'locked_qty', 'available_qty',
            'material_code', 'material_name', 'spec', 'unit', 'warehouse_code', 'warehouse_name'] as $key) {
            $this->assertArrayHasKey($key, $row, "缺少字段 {$key}");
        }
        $this->assertSame('50.000', $row['qty']);
        $this->assertSame('50.000', $row['available_qty']);

        // 关键字（物料编码）
        $data = $this->assertOkData($this->apiGet('/api/v1/inventory', ['keyword' => $m1->code]));
        $this->assertSame(1, $data['total']);
        $this->assertSame($m1->id, $data['list'][0]['material_id']);

        // 物料过滤
        $data = $this->assertOkData($this->apiGet('/api/v1/inventory', ['material_id' => $m1->id]));
        $this->assertSame(1, $data['total']);

        // 仓库过滤（有权限的仓库）
        $data = $this->assertOkData($this->apiGet('/api/v1/inventory', ['warehouse_id' => $w1->id]));
        $this->assertSame(2, $data['total']);

        // 时间范围（未来 → 空）
        $data = $this->assertOkData($this->apiGet('/api/v1/inventory', ['start_date' => now()->addDay()->toDateString()]));
        $this->assertSame(0, $data['total']);
    }

    public function test_inventory_list_data_permission_and_cross_warehouse_40301(): void
    {
        [$w1, $w2] = $this->makeData();
        $this->actingAsRole('warehouse', [$w1->id]);

        // 列表只见授权仓库（accessibleWarehouseIds 过滤）
        $data = $this->assertOkData($this->apiGet('/api/v1/inventory'));
        $this->assertSame(2, $data['total']);
        foreach ($data['list'] as $row) {
            $this->assertSame($w1->id, $row['warehouse_id']);
        }

        // 查询无权限仓库 → 40301
        $this->assertBusinessCode(40301, $this->apiGet('/api/v1/inventory', ['warehouse_id' => $w2->id]));
    }

    public function test_admin_sees_all_warehouses(): void
    {
        $this->makeData();
        $this->actingAsRole('admin');

        $data = $this->assertOkData($this->apiGet('/api/v1/inventory'));
        $this->assertSame(3, $data['total']);
    }

    public function test_has_stock_and_low_stock_params(): void
    {
        [$w1, , , $m2] = $this->makeData();
        // 把 m2@w1 扣成 0，验证 has_stock
        app(InventoryService::class)->decrease($m2->id, $w1->id, '5');

        $this->actingAsRole('warehouse', [$w1->id]);

        $data = $this->assertOkData($this->apiGet('/api/v1/inventory', ['has_stock' => 1]));
        $this->assertSame(1, $data['total']);
        $this->assertSame('50.000', $data['list'][0]['qty']);

        // low_stock=1 → qty < safety_qty 且 safety_qty > 0：m2(0<100) 命中，m1(50>10) 不命中
        $data = $this->assertOkData($this->apiGet('/api/v1/inventory', ['low_stock' => 1]));
        $this->assertSame(1, $data['total']);
        $this->assertSame($m2->id, $data['list'][0]['material_id']);
        $this->assertTrue($data['list'][0]['low_stock']);
    }

    public function test_low_stock_endpoint_uses_material_safety_qty(): void
    {
        [$w1, , $m1, $m2] = $this->makeData();
        // m1 库存降到恰好等于安全库存：统一口径为**严格小于**，故不应算低库存
        app(InventoryService::class)->decrease($m1->id, $w1->id, '40');

        $this->actingAsRole('warehouse', [$w1->id]);

        $data = $this->assertOkData($this->apiGet('/api/v1/inventory/low-stock'));
        $materialIds = array_column($data['list'], 'material_id');
        $this->assertNotContains($m1->id, $materialIds); // qty 10 == safety 10，不算低库存
        $this->assertContains($m2->id, $materialIds);    // qty 5 < safety 100

        // 与 /inventory?low_stock=1 口径一致
        $data = $this->assertOkData($this->apiGet('/api/v1/inventory', ['low_stock' => 1]));
        $this->assertSame($materialIds, array_column($data['list'], 'material_id'));

        // 再扣 1 个即低于安全库存，此时才命中
        app(InventoryService::class)->decrease($m1->id, $w1->id, '1');

        $data = $this->assertOkData($this->apiGet('/api/v1/inventory/low-stock'));
        $this->assertContains($m1->id, array_column($data['list'], 'material_id'));
    }

    public function test_txns_list_filters_and_fields(): void
    {
        [$w1, $w2, $m1] = $this->makeData();
        $service = app(InventoryService::class);
        $service->decrease($m1->id, $w1->id, '10', ['biz_no' => 'OB-TEST-0001', 'project_id' => null]);

        $this->actingAsRole('warehouse', [$w1->id]);

        $data = $this->assertOkData($this->apiGet('/api/v1/inventory/txns'));
        $this->assertSame(3, $data['total']); // 只含 w1：2 条期初 PURCHASE_IN + 1 条 OUT
        $row = $data['list'][0];
        foreach (['biz_type', 'change_qty', 'before_qty', 'after_qty', 'biz_no', 'created_at',
            'operator_name', 'warehouse_name', 'material_code', 'material_name'] as $key) {
            $this->assertArrayHasKey($key, $row, "流水缺少字段 {$key}");
        }
        // 最新在前：第一条是 OUT
        $this->assertSame('OUT', $row['biz_type']);
        $this->assertSame('-10.000', $row['change_qty']);
        $this->assertSame('50.000', $row['before_qty']);
        $this->assertSame('40.000', $row['after_qty']);

        // biz_type 过滤
        $data = $this->assertOkData($this->apiGet('/api/v1/inventory/txns', ['biz_type' => 'PURCHASE_IN']));
        $this->assertSame(2, $data['total']);

        // 关键字（单号）
        $data = $this->assertOkData($this->apiGet('/api/v1/inventory/txns', ['keyword' => 'OB-TEST-0001']));
        $this->assertSame(1, $data['total']);

        // 物料 + 时间范围
        $data = $this->assertOkData($this->apiGet('/api/v1/inventory/txns', [
            'material_id' => $m1->id,
            'start_date' => now()->subDay()->toDateString(),
            'end_date' => now()->toDateString(),
        ]));
        $this->assertSame(2, $data['total']);

        // 越权仓库 → 40301
        $this->assertBusinessCode(40301, $this->apiGet('/api/v1/inventory/txns', ['warehouse_id' => $w2->id]));
    }
}
