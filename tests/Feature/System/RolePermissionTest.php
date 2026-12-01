<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\Concerns\ApiTestHelpers;
use Tests\TestCase;

/**
 * 角色测试：分组权限树、权限同步（多退少补）、非法权限码 40001、admin 角色保护。
 */
class RolePermissionTest extends TestCase
{
    use ApiTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->actingAsRole('admin');
    }

    public function test_permissions_returns_grouped_tree(): void
    {
        $data = $this->assertOkData($this->apiGet('/api/v1/permissions'));

        $groups = array_column($data, 'group');
        $this->assertContains('material', $groups);
        $this->assertContains('system', $groups);

        $system = $data[array_search('system', $groups, true)];
        $this->assertSame('系统管理', $system['label']);

        $codes = array_column($system['permissions'], 'value');
        $this->assertContains('user.view', $codes);

        $userView = $system['permissions'][array_search('user.view', $codes, true)];
        $this->assertSame('用户查询', $userView['label']);
    }

    public function test_role_permission_sync(): void
    {
        $data = $this->assertOkData($this->apiPost('/api/v1/roles', [
            'name' => 'qa_inspector',
            'permissions' => ['material.view'],
        ]));

        $this->assertSame('qa_inspector', $data['name']);
        $this->assertSame('qa_inspector', $data['label'], '自定义角色 label 回退为 name');
        $this->assertSame(['material.view'], $data['permissions']);

        // 同步为另一组权限：多退少补
        $data = $this->assertOkData($this->apiPut("/api/v1/roles/{$data['id']}", [
            'name' => 'qa_inspector',
            'permissions' => ['inventory.view', 'log.view'],
        ]));

        $this->assertSame(['inventory.view', 'log.view'], $data['permissions']);
        // 直接查关系断言（spatie hasPermissionTo 在测试环境会把 guard 解析成 sanctum）
        $role = Role::query()->where('name', 'qa_inspector')->with('permissions')->firstOrFail();
        $codes = $role->permissions->pluck('name')->all();
        $this->assertContains('inventory.view', $codes);
        $this->assertNotContains('material.view', $codes);
    }

    public function test_invalid_permission_code_40001(): void
    {
        $response = $this->apiPost('/api/v1/roles', [
            'name' => 'bad_role',
            'permissions' => ['not.a.permission'],
        ]);

        $response->assertStatus(422);
        $this->assertBusinessCode(40001, $response);
    }

    public function test_admin_role_protected(): void
    {
        $adminRole = Role::query()->where('name', 'admin')->firstOrFail();

        $response = $this->apiPut("/api/v1/roles/{$adminRole->id}", [
            'name' => 'admin',
            'permissions' => [],
        ]);
        $response->assertStatus(409);
        $this->assertBusinessCode(40900, $response);

        $response = $this->apiDelete("/api/v1/roles/{$adminRole->id}");
        $response->assertStatus(409);
        $this->assertBusinessCode(40900, $response);

        $this->assertDatabaseHas('roles', ['name' => 'admin']);
    }
}
