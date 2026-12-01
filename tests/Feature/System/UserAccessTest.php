<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\ApiTestHelpers;
use Tests\TestCase;

/**
 * 用户管理测试：非 admin 40300、CRUD + 角色分配 + 数据权限同步 + 重置密码、自删/删 admin 保护。
 */
class UserAccessTest extends TestCase
{
    use ApiTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_non_admin_cannot_access_user_management_40300(): void
    {
        $this->actingAsRole('warehouse');

        $response = $this->apiGet('/api/v1/users');
        $response->assertStatus(403);
        $this->assertBusinessCode(40300, $response);

        $response = $this->apiPost('/api/v1/users', [
            'username' => 'hacker01',
            'name' => '越权',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);
        $response->assertStatus(403);
        $this->assertBusinessCode(40300, $response);
    }

    public function test_admin_user_crud_with_roles_and_warehouses(): void
    {
        $this->actingAsRole('admin');
        $warehouse = $this->makeWarehouse();

        $data = $this->assertOkData($this->apiPost('/api/v1/users', [
            'username' => 'newbie01',
            'name' => '新人仓库员',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'roles' => ['warehouse'],
            'warehouse_ids' => [$warehouse->id],
        ]));

        $userId = (int) $data['id'];
        $this->assertDatabaseHas('users', ['username' => 'newbie01']);
        $this->assertTrue(User::find($userId)?->hasRole('warehouse'));
        $this->assertContains((int) $warehouse->id, User::find($userId)?->accessibleWarehouseIds());

        // 更新 + 停用
        $data = $this->assertOkData($this->apiPut("/api/v1/users/{$userId}", [
            'name' => '改名了',
            'status' => 0,
        ]));
        $this->assertSame(0, $data['status']);
        $this->assertSame('改名了', $data['name']);

        // 重置密码
        $this->assertOkData($this->apiPost("/api/v1/users/{$userId}/reset-password", [
            'password' => 'newpass123',
            'password_confirmation' => 'newpass123',
        ]));
        $this->assertTrue(Hash::check('newpass123', (string) User::find($userId)?->password));

        // 数据权限仓库同步（清空）
        $data = $this->assertOkData($this->apiPut("/api/v1/users/{$userId}/warehouses", [
            'warehouse_ids' => [],
        ]));
        $this->assertSame([], $data['warehouse_ids']);
    }

    public function test_cannot_delete_self_40900(): void
    {
        $admin = $this->actingAsRole('admin');

        $response = $this->apiDelete("/api/v1/users/{$admin->id}");

        $response->assertStatus(409);
        $this->assertBusinessCode(40900, $response);
        $this->assertDatabaseHas('users', ['id' => $admin->id, 'deleted_at' => null]);
    }

    public function test_cannot_delete_admin_user_40900(): void
    {
        $this->actingAsRole('admin');

        $otherAdmin = User::factory()->create();
        $otherAdmin->assignRole('admin');

        $response = $this->apiDelete("/api/v1/users/{$otherAdmin->id}");

        $response->assertStatus(409);
        $this->assertBusinessCode(40900, $response);
        $this->assertDatabaseHas('users', ['id' => $otherAdmin->id, 'deleted_at' => null]);
    }
}
