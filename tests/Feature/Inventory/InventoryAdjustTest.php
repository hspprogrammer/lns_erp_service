<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Models\Inventory;
use App\Models\InventoryTxn;
use App\Models\Material;
use App\Models\Warehouse;
use App\Services\InventoryService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ApiTestHelpers;
use Tests\TestCase;

/**
 * 库存调整测试（§7.3）：ADJUST 流水双写、扣成负数 40900、调整为 0 40001、跨仓库 40301。
 */
class InventoryAdjustTest extends TestCase
{
    use ApiTestHelpers, RefreshDatabase;

    private Warehouse $warehouse;

    private Material $material;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);

        $this->warehouse = $this->makeWarehouse();
        $this->material = Material::factory()->create();
        app(InventoryService::class)->increase($this->material->id, $this->warehouse->id, '100');
    }

    public function test_adjust_positive_writes_adjust_txn_and_updates_inventory(): void
    {
        $this->actingAsRole('warehouse', [$this->warehouse->id]);

        $data = $this->assertOkData($this->apiPost('/api/v1/inventory/adjust', [
            'warehouse_id' => $this->warehouse->id,
            'material_id' => $this->material->id,
            'delta' => '10.500',
            'remark' => '盘盈',
        ]));

        $this->assertSame('ADJUST', $data['biz_type']);
        $this->assertSame('10.500', $data['change_qty']);
        $this->assertSame('100.000', $data['before_qty']);
        $this->assertSame('110.500', $data['after_qty']);

        $this->assertSame('110.500', Inventory::findByKeys($this->material->id, $this->warehouse->id)->qty);
        $this->assertDatabaseHas('inventory_txn', [
            'id' => $data['id'],
            'biz_type' => 'ADJUST',
            'change_qty' => '10.500',
        ]);
    }

    public function test_adjust_negative_within_stock(): void
    {
        $this->actingAsRole('warehouse', [$this->warehouse->id]);

        $this->assertOkData($this->apiPost('/api/v1/inventory/adjust', [
            'warehouse_id' => $this->warehouse->id,
            'material_id' => $this->material->id,
            'delta' => '-30',
            'remark' => '盘亏',
        ]));

        $this->assertSame('70.000', Inventory::findByKeys($this->material->id, $this->warehouse->id)->qty);
    }

    public function test_adjust_beyond_stock_rejected_40900(): void
    {
        $this->actingAsRole('warehouse', [$this->warehouse->id]);

        $response = $this->apiPost('/api/v1/inventory/adjust', [
            'warehouse_id' => $this->warehouse->id,
            'material_id' => $this->material->id,
            'delta' => '-999',
        ]);

        $this->assertBusinessCode(40900, $response);
        $this->assertSame('100.000', Inventory::findByKeys($this->material->id, $this->warehouse->id)->qty);
        $this->assertSame(0, InventoryTxn::query()->where('biz_type', 'ADJUST')->count());
    }

    public function test_adjust_zero_rejected_40001(): void
    {
        $this->actingAsRole('warehouse', [$this->warehouse->id]);

        $this->assertBusinessCode(40001, $this->apiPost('/api/v1/inventory/adjust', [
            'warehouse_id' => $this->warehouse->id,
            'material_id' => $this->material->id,
            'delta' => '0',
        ]));
    }

    public function test_adjust_validation_chinese_message(): void
    {
        $this->actingAsRole('warehouse', [$this->warehouse->id]);

        $response = $this->apiPost('/api/v1/inventory/adjust', [
            'material_id' => $this->material->id,
            'delta' => '5',
        ]);

        $this->assertBusinessCode(40001, $response);
        $this->assertSame('仓库必须选择', $response->json('msg'));
    }

    public function test_adjust_cross_warehouse_forbidden_40301(): void
    {
        $other = $this->makeWarehouse();
        $this->actingAsRole('warehouse', [$this->warehouse->id]);

        // warehouse.access 中间件在路由层拦截
        $this->assertBusinessCode(40301, $this->apiPost('/api/v1/inventory/adjust', [
            'warehouse_id' => $other->id,
            'material_id' => $this->material->id,
            'delta' => '5',
        ]));
    }

    public function test_adjust_without_permission_40300(): void
    {
        // elec_design 无 inventory.adjust 权限
        $this->actingAsRole('elec_design', [$this->warehouse->id]);

        $this->assertBusinessCode(40300, $this->apiPost('/api/v1/inventory/adjust', [
            'warehouse_id' => $this->warehouse->id,
            'material_id' => $this->material->id,
            'delta' => '5',
        ]));
    }
}
