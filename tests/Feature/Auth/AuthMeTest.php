<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\Warehouse;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ApiTestHelpers;
use Tests\TestCase;

/**
 * /auth/me 与 /enums、refresh、logout 测试。
 */
class AuthMeTest extends TestCase
{
    use ApiTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // RefreshDatabase 每个用例回滚数据，必须重新播种角色权限（幂等）
        $this->seed(RolePermissionSeeder::class);
    }

    /**
     * 造仓库（绕开 WarehouseFactory：共享文件 raw() 签名与基类冲突，待主控修复）。
     */
    private function createWarehouse(): Warehouse
    {
        return Warehouse::query()->create([
            'code' => 'WH-T-'.strtoupper(substr(uniqid(), -8)),
            'name' => '测试仓库',
            'type' => 'RAW',
            'status' => 1,
        ]);
    }

    public function test_me_returns_roles_permissions_and_accessible_warehouses(): void
    {
        $w1 = $this->createWarehouse();
        $w2 = $this->createWarehouse();

        $this->actingAsRole('warehouse', [(int) $w1->id]);

        $data = $this->assertOkData($this->apiGet('/api/v1/auth/me'));

        $this->assertSame(['warehouse'], $data['roles']);
        $this->assertContains('inbound.confirm', $data['permissions']);
        $this->assertNotContains('user.view', $data['permissions']);
        $this->assertSame([(int) $w1->id], $data['warehouse_ids']);

        $ids = array_column($data['accessible_warehouses'], 'id');
        $this->assertSame([(int) $w1->id], $ids);
        $this->assertNotContains((int) $w2->id, $ids);
    }

    public function test_admin_me_returns_all_warehouses(): void
    {
        $w1 = $this->createWarehouse();
        $w2 = $this->createWarehouse();

        $this->actingAsRole('admin');

        $data = $this->assertOkData($this->apiGet('/api/v1/auth/me'));

        $ids = array_column($data['accessible_warehouses'], 'id');
        $this->assertContains((int) $w1->id, $ids);
        $this->assertContains((int) $w2->id, $ids);
        $this->assertContains('user.view', $data['permissions']);
    }

    public function test_enums_returns_all_dictionary_keys(): void
    {
        $this->actingAsRole('warehouse');

        $data = $this->assertOkData($this->apiGet('/api/v1/enums'));

        $expectedKeys = [
            'warehouse_type', 'manage_type', 'biz_type', 'project_status', 'discipline',
            'bom_status', 'bom_item_source', 'inbound_type', 'inbound_status',
            'outbound_status', 'return_status', 'purchase_status', 'units', 'permission',
        ];

        foreach ($expectedKeys as $key) {
            $this->assertArrayHasKey($key, $data, "枚举字典缺少键 {$key}");
        }

        $this->assertSame([['value' => 'RAW', 'label' => '原料仓']], array_slice(array_values(array_filter(
            $data['warehouse_type'],
            fn (array $item): bool => $item['value'] === 'RAW',
        )), 0, 1));
        $this->assertNotEmpty($data['units']);

        $groups = array_column($data['permission'], 'group');
        $this->assertContains('system', $groups);
    }

    public function test_refresh_and_logout(): void
    {
        $this->actingAsRole('warehouse');

        $data = $this->assertOkData($this->apiPost('/api/v1/auth/refresh'));
        $this->assertNotEmpty($data['token']);
        $this->assertSame('Bearer', $data['token_type']);

        $this->assertOkData($this->apiPost('/api/v1/auth/logout'));
    }
}
