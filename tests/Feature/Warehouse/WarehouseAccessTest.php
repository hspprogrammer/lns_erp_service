<?php

declare(strict_types=1);

namespace Tests\Feature\Warehouse;

use App\Models\Inventory;
use App\Models\Material;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ApiTestHelpers;
use Tests\TestCase;

/**
 * 仓库测试：列表按数据权限过滤、越权 40301、引用拒删 40900、创建人自动授权。
 */
class WarehouseAccessTest extends TestCase
{
    use ApiTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_index_only_returns_accessible_warehouses(): void
    {
        $w1 = $this->makeWarehouse();
        $w2 = $this->makeWarehouse();

        $this->actingAsRole('warehouse', [(int) $w1->id]);

        $data = $this->assertOkData($this->apiGet('/api/v1/warehouses'));

        $ids = array_column($data['list'], 'id');
        $this->assertSame([(int) $w1->id], $ids);
        $this->assertNotContains((int) $w2->id, $ids);
    }

    public function test_admin_index_returns_all_warehouses(): void
    {
        $w1 = $this->makeWarehouse();
        $w2 = $this->makeWarehouse();

        $this->actingAsRole('admin');

        $data = $this->assertOkData($this->apiGet('/api/v1/warehouses'));

        $ids = array_column($data['list'], 'id');
        $this->assertContains((int) $w1->id, $ids);
        $this->assertContains((int) $w2->id, $ids);
    }

    public function test_update_inaccessible_warehouse_40301(): void
    {
        $w1 = $this->makeWarehouse();
        $w2 = $this->makeWarehouse();

        // warehouse 角色默认无 warehouse.update，单独授予以聚焦数据权限断言
        $user = $this->actingAsRole('warehouse', [(int) $w1->id]);
        $user->givePermissionTo('warehouse.update');

        $response = $this->apiPut("/api/v1/warehouses/{$w2->id}", [
            'code' => $w2->code,
            'name' => '越权改名',
            'type' => $w2->type->value,
            'status' => 1,
        ]);

        $response->assertStatus(403);
        $this->assertBusinessCode(40301, $response);
        $this->assertDatabaseHas('warehouse', ['id' => $w2->id, 'name' => $w2->name]);
    }

    public function test_destroy_referenced_warehouse_rejected_40900(): void
    {
        $this->actingAsRole('admin');
        $warehouse = $this->makeWarehouse();
        $material = Material::factory()->create();

        Inventory::query()->create([
            'material_id' => $material->id,
            'warehouse_id' => $warehouse->id,
            'location_id' => 0,
            'qty' => '3.000',
            'locked_qty' => '0.000',
            'version' => 0,
        ]);

        $response = $this->apiDelete("/api/v1/warehouses/{$warehouse->id}");

        $response->assertStatus(409);
        $this->assertBusinessCode(40900, $response);
        $this->assertDatabaseHas('warehouse', ['id' => $warehouse->id, 'deleted_at' => null]);
    }

    public function test_store_grants_creator_data_access(): void
    {
        $user = $this->actingAsRole('warehouse');
        $user->givePermissionTo('warehouse.create');

        $data = $this->assertOkData($this->apiPost('/api/v1/warehouses', [
            'code' => 'WH-TEST-1',
            'name' => '测试原料仓',
            'type' => 'RAW',
        ]));

        $this->assertSame('WH-TEST-1', $data['code']);
        $this->assertSame('原料仓', $data['type_label']);

        // 创建人（非 admin）自动获得该仓库数据权限
        $list = $this->assertOkData($this->apiGet('/api/v1/warehouses'));
        $this->assertContains((int) $data['id'], array_column($list['list'], 'id'));
    }
}
