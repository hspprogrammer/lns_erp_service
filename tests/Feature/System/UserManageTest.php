<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Models\Material;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\ApiTestHelpers;
use Tests\TestCase;

/**
 * 用户管理补强（《开发要求》10.2）：列表筛选/分页、创建带角色与数据权限、
 * 更新保护、重置密码、syncWarehouses 生效、软删后不可登录、唯一性校验。
 */
class UserManageTest extends TestCase
{
    use ApiTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_index_filters_by_keyword(): void
    {
        $this->actingAsRole('admin');

        $target = User::factory()->username('qax_zhangsan')->create([
            'name' => '张三丰',
            'phone' => '13800001234',
            'email' => 'qax-zhangsan@example.com',
        ]);

        foreach (['qax_zhangsan', '张三丰', '13800001234', 'qax-zhangsan@example.com'] as $keyword) {
            $data = $this->assertOkData($this->apiGet('/api/v1/users', ['keyword' => $keyword]));
            $this->assertSame(1, $data['total'], "关键字 {$keyword} 应命中 1 条");
            $this->assertSame((int) $target->id, (int) $data['list'][0]['id']);
        }

        $data = $this->assertOkData($this->apiGet('/api/v1/users', ['keyword' => 'qax_不存在']));
        $this->assertSame(0, $data['total']);
        $this->assertSame([], $data['list']);
    }

    public function test_index_filters_by_role_and_status(): void
    {
        $this->actingAsRole('admin');

        $wh1 = User::factory()->username('qax_wh_a')->create(['status' => 1]);
        $wh1->assignRole('warehouse');
        $wh2 = User::factory()->username('qax_wh_b')->create(['status' => 0]);
        $wh2->assignRole('warehouse');
        User::factory()->username('qax_design_a')->create(['status' => 1])->assignRole('elec_design');

        $data = $this->assertOkData($this->apiGet('/api/v1/users', ['role' => 'warehouse']));
        $this->assertSame(2, $data['total']);
        $this->assertSame(['warehouse'], $data['list'][0]['roles']);
        $this->assertSame(['warehouse'], $data['list'][1]['roles']);

        $data = $this->assertOkData($this->apiGet('/api/v1/users', ['role' => 'warehouse', 'status' => 0]));
        $this->assertSame(1, $data['total']);
        $this->assertSame('qax_wh_b', $data['list'][0]['username']);

        $data = $this->assertOkData($this->apiGet('/api/v1/users', ['status' => 1, 'keyword' => 'qax_']));
        $this->assertSame(2, $data['total'], 'status=0 的账号被过滤');

        // 列表带 roles / warehouses 关系
        $data = $this->assertOkData($this->apiGet('/api/v1/users', ['keyword' => 'qax_wh_a']));
        $this->assertArrayHasKey('warehouses', $data['list'][0]);
        $this->assertArrayHasKey('warehouse_ids', $data['list'][0]);
    }

    public function test_index_pagination(): void
    {
        $this->actingAsRole('admin');

        for ($i = 1; $i <= 5; $i++) {
            User::factory()->username("qax_page{$i}")->create();
        }

        $data = $this->assertOkData($this->apiGet('/api/v1/users', ['keyword' => 'qax_page', 'size' => 2, 'page' => 1]));
        $this->assertSame(5, $data['total']);
        $this->assertSame(1, $data['page']);
        $this->assertSame(2, $data['size']);
        $this->assertSame(2, count($data['list']));

        // 按 id 倒序：第 2 页为 page3 / page2
        $data = $this->assertOkData($this->apiGet('/api/v1/users', ['keyword' => 'qax_page', 'size' => 2, 'page' => 2]));
        $this->assertSame(['qax_page3', 'qax_page2'], array_column($data['list'], 'username'));

        $data = $this->assertOkData($this->apiGet('/api/v1/users', ['keyword' => 'qax_page', 'size' => 2, 'page' => 3]));
        $this->assertSame(['qax_page1'], array_column($data['list'], 'username'));
    }

    public function test_index_validation_rules(): void
    {
        $this->actingAsRole('admin');

        $this->assertBusinessCode(40001, $this->apiGet('/api/v1/users', ['size' => 201]));
        $this->assertBusinessCode(40001, $this->apiGet('/api/v1/users', ['status' => 2]));

        $response = $this->apiGet('/api/v1/users', ['role' => 'no_such_role']);
        $this->assertBusinessCode(40001, $response);
        $this->assertArrayHasKey('role', (array) $response->json('data.errors'));

        $this->assertBusinessCode(40001, $this->apiGet('/api/v1/users', ['page' => 0]));
    }

    public function test_options_returns_enabled_users_only(): void
    {
        $this->actingAsRole('admin');

        $active = User::factory()->username('qax_opt_on')->create(['status' => 1]);
        $active->assignRole('purchase');
        User::factory()->username('qax_opt_off')->create(['status' => 0]);

        $data = $this->assertOkData($this->apiGet('/api/v1/users/options', ['keyword' => 'qax_opt']));
        $this->assertSame(1, count($data));
        $this->assertSame('qax_opt_on', $data[0]['username']);
        $this->assertSame(['purchase'], $data[0]['roles']);
        $this->assertArrayHasKey('name', $data[0]);

        $all = $this->assertOkData($this->apiGet('/api/v1/users/options'));
        $this->assertNotContains('qax_opt_off', array_column($all, 'username'));
    }

    public function test_store_with_roles_and_warehouse_binding(): void
    {
        $this->actingAsRole('admin');
        $w1 = $this->makeWarehouse();
        $w2 = $this->makeWarehouse();

        $data = $this->assertOkData($this->apiPost('/api/v1/users', [
            'username' => 'qax_new_wh',
            'name' => '新仓管',
            'email' => 'qax-new-wh@example.com',
            'phone' => '13700002222',
            'password' => 'initpass123',
            'password_confirmation' => 'initpass123',
            'status' => 1,
            'remark' => '测试建号',
            'roles' => ['warehouse', 'purchase'],
            'warehouse_ids' => [$w1->id, $w2->id],
        ]));

        $userId = (int) $data['id'];
        $this->assertEqualsCanonicalizing(['warehouse', 'purchase'], $data['roles']);
        $this->assertDatabaseHas('users', ['id' => $userId, 'username' => 'qax_new_wh', 'status' => 1]);
        $this->assertDatabaseHas('warehouse_user', ['user_id' => $userId, 'warehouse_id' => $w1->id]);
        $this->assertDatabaseHas('warehouse_user', ['user_id' => $userId, 'warehouse_id' => $w2->id]);

        /** @var User $user */
        $user = User::query()->findOrFail($userId);
        $this->assertEqualsCanonicalizing([$w1->id, $w2->id], $user->accessibleWarehouseIds());
        $this->assertTrue(Hash::check('initpass123', (string) $user->password));

        // 新账号可登录并带出数据权限仓库
        $login = $this->assertOkData($this->apiPost('/api/v1/auth/login', [
            'username' => 'qax_new_wh',
            'password' => 'initpass123',
        ]));
        $this->assertEqualsCanonicalizing([$w1->id, $w2->id], array_column($login['user']['accessible_warehouses'], 'id'));
    }

    public function test_store_validation_unique_username_and_email(): void
    {
        $this->actingAsRole('admin');
        $existing = User::factory()->username('qax_dup')->create(['email' => 'qax-dup@example.com']);

        $response = $this->apiPost('/api/v1/users', [
            'username' => 'qax_dup',
            'name' => '重复账号',
            'password' => 'initpass123',
            'password_confirmation' => 'initpass123',
        ]);
        $this->assertBusinessCode(40001, $response);
        $this->assertSame('登录账号已存在', $response->json('msg'));

        $this->assertBusinessCode(40001, $this->apiPost('/api/v1/users', [
            'username' => 'qax_dup_email',
            'name' => '重复邮箱',
            'email' => $existing->email,
            'password' => 'initpass123',
            'password_confirmation' => 'initpass123',
        ]));

        $this->assertBusinessCode(40001, $this->apiPost('/api/v1/users', [
            'username' => 'bad name!',
            'name' => '非法账号',
            'password' => 'initpass123',
            'password_confirmation' => 'initpass123',
        ]));

        $this->assertBusinessCode(40001, $this->apiPost('/api/v1/users', [
            'username' => 'qax_pwd_diff',
            'name' => '密码不一致',
            'password' => 'initpass123',
            'password_confirmation' => 'otherpass123',
        ]));

        $this->assertBusinessCode(40001, $this->apiPost('/api/v1/users', [
            'username' => 'qax_bad_role',
            'name' => '非法角色',
            'password' => 'initpass123',
            'password_confirmation' => 'initpass123',
            'roles' => ['ghost_role'],
        ]));

        $this->assertBusinessCode(40001, $this->apiPost('/api/v1/users', [
            'username' => 'qax_bad_wh',
            'name' => '非法仓库',
            'password' => 'initpass123',
            'password_confirmation' => 'initpass123',
            'warehouse_ids' => [999999],
        ]));

        $this->assertSame(2, User::query()->count(), '校验失败的请求不应落库');
    }

    public function test_update_status_roles_and_self_protection(): void
    {
        $admin = $this->actingAsRole('admin');
        $w1 = $this->makeWarehouse();
        $w2 = $this->makeWarehouse();

        $user = User::factory()->username('qax_upd')->create();
        $user->assignRole('warehouse');
        $user->warehouses()->sync([$w1->id]);

        $data = $this->assertOkData($this->apiPut("/api/v1/users/{$user->id}", [
            'name' => '改名了',
            'email' => 'qax-upd@example.com',
            'phone' => '13600003333',
            'status' => 0,
            'remark' => '停用观察',
            'roles' => ['purchase'],
            'warehouse_ids' => [$w2->id],
        ]));

        $this->assertSame('改名了', $data['name']);
        $this->assertSame(0, $data['status']);
        $this->assertSame(['purchase'], $data['roles']);

        /** @var User $fresh */
        $fresh = User::query()->findOrFail($user->id);
        $this->assertFalse($fresh->hasRole('warehouse'));
        $this->assertTrue($fresh->hasRole('purchase'));
        $this->assertSame([$w2->id], $fresh->accessibleWarehouseIds());

        // 不能改自己的角色 / 状态（防自锁）
        $response = $this->apiPut("/api/v1/users/{$admin->id}", ['name' => '管理员', 'status' => 0]);
        $response->assertStatus(409);
        $this->assertBusinessCode(40900, $response);

        $response = $this->apiPut("/api/v1/users/{$admin->id}", ['name' => '管理员', 'roles' => ['warehouse']]);
        $this->assertBusinessCode(40900, $response);
        $this->assertTrue($admin->fresh()->hasRole('admin'));

        // 自己的邮箱不算重复（unique ignore self）
        $this->assertOkData($this->apiPut("/api/v1/users/{$admin->id}", [
            'name' => '管理员本人',
            'email' => $admin->email,
        ]));
    }

    public function test_reset_password_invalidates_old_password_and_tokens(): void
    {
        $this->actingAsRole('admin');
        $user = User::factory()->username('qax_reset')->create(['password' => 'oldpass123']);
        $user->createToken('api');
        $this->assertSame(1, $user->tokens()->count());

        $this->assertBusinessCode(40001, $this->apiPost("/api/v1/users/{$user->id}/reset-password", [
            'password' => 'newpass123',
            'password_confirmation' => 'newpass456',
        ]));
        $this->assertBusinessCode(40001, $this->apiPost("/api/v1/users/{$user->id}/reset-password", [
            'password' => 'short',
            'password_confirmation' => 'short',
        ]));

        $response = $this->apiPost("/api/v1/users/{$user->id}/reset-password", [
            'password' => 'newpass123',
            'password_confirmation' => 'newpass123',
        ]);
        $this->assertOkData($response);
        $this->assertSame('密码已重置', $response->json('msg'));

        $this->assertSame(0, $user->tokens()->count(), '重置密码后旧 token 全部吊销');
        $this->assertTrue(Hash::check('newpass123', (string) $user->fresh()->password));

        $this->assertBusinessCode(40100, $this->apiPost('/api/v1/auth/login', [
            'username' => 'qax_reset',
            'password' => 'oldpass123',
        ]));
        $this->assertOkData($this->apiPost('/api/v1/auth/login', [
            'username' => 'qax_reset',
            'password' => 'newpass123',
        ]));
    }

    public function test_sync_warehouses_takes_effect_immediately(): void
    {
        $this->actingAsRole('admin');
        $w1 = $this->makeWarehouse();
        $w2 = $this->makeWarehouse();
        $material = Material::factory()->create();

        $user = User::factory()->username('qax_scope')->create();
        $user->assignRole('warehouse');
        $user->warehouses()->sync([$w1->id]);

        $data = $this->assertOkData($this->apiPut("/api/v1/users/{$user->id}/warehouses", [
            'warehouse_ids' => [(string) $w2->id, $w2->id, $w1->id],
        ]));
        $this->assertSame([$w1->id, $w2->id], $data['warehouse_ids']);

        // 以该用户身份重新认证：仓库下拉立即可见两个仓库
        $this->actingAs($user, 'sanctum');
        $list = $this->assertOkData($this->apiGet('/api/v1/warehouses'));
        $this->assertEqualsCanonicalizing([$w1->id, $w2->id], array_column($list['list'], 'id'));
        $this->assertSame(2, $list['total']);

        // 清空授权：列表为空且任何仓库都越权
        $this->actingAsRole('admin');
        $data = $this->assertOkData($this->apiPut("/api/v1/users/{$user->id}/warehouses", ['warehouse_ids' => []]));
        $this->assertSame([], $data['warehouse_ids']);

        $this->actingAs($user->fresh(), 'sanctum');
        $list = $this->assertOkData($this->apiGet('/api/v1/warehouses'));
        $this->assertSame(0, $list['total']);
        $this->assertBusinessCode(40301, $this->apiPost('/api/v1/inventory/adjust', [
            'warehouse_id' => $w1->id,
            'material_id' => $material->id,
            'delta' => '1',
        ]));
    }

    public function test_sync_warehouses_validation(): void
    {
        $this->actingAsRole('admin');
        $user = User::factory()->username('qax_scope2')->create();

        $response = $this->apiPut("/api/v1/users/{$user->id}/warehouses", []);
        $this->assertBusinessCode(40001, $response);
        $this->assertSame('请传 warehouse_ids（清空授权传空数组）', $response->json('msg'));

        $this->assertBusinessCode(40001, $this->apiPut("/api/v1/users/{$user->id}/warehouses", [
            'warehouse_ids' => [424242],
        ]));

        $deleted = $this->makeWarehouse();
        $deleted->delete();
        $this->assertBusinessCode(40001, $this->apiPut("/api/v1/users/{$user->id}/warehouses", [
            'warehouse_ids' => [$deleted->id],
        ]));
    }

    public function test_soft_delete_user_cannot_login_or_be_fetched(): void
    {
        $this->actingAsRole('admin');
        $user = User::factory()->username('qax_gone')->create(['password' => 'password']);
        $user->assignRole('warehouse');
        $user->createToken('api');
        $userId = (int) $user->id;

        $response = $this->apiDelete("/api/v1/users/{$userId}");
        $this->assertOkData($response);
        $this->assertSame('删除成功', $response->json('msg'));

        $this->assertSoftDeleted('users', ['id' => $userId]);
        $this->assertSame(0, $user->tokens()->count(), '删除用户同时吊销 token');

        $this->assertBusinessCode(40100, $this->apiPost('/api/v1/auth/login', [
            'username' => 'qax_gone',
            'password' => 'password',
        ]));
        $this->assertBusinessCode(40400, $this->apiGet("/api/v1/users/{$userId}"));

        $data = $this->assertOkData($this->apiGet('/api/v1/users', ['keyword' => 'qax_gone']));
        $this->assertSame(0, $data['total']);
    }

    public function test_show_user_detail_with_access_payload(): void
    {
        $this->actingAsRole('admin');
        $w = $this->makeWarehouse();
        $user = User::factory()->username('qax_detail')->create();
        $user->assignRole('warehouse');
        $user->warehouses()->sync([$w->id]);

        $data = $this->assertOkData($this->apiGet("/api/v1/users/{$user->id}"));

        $this->assertSame('qax_detail', $data['username']);
        $this->assertSame(['warehouse'], $data['roles']);
        $this->assertSame([(int) $w->id], $data['warehouse_ids']);
        $this->assertContains('inventory.view', $data['permissions']);
        $this->assertSame([(int) $w->id], array_column($data['accessible_warehouses'], 'id'));

        $this->assertBusinessCode(40400, $this->apiGet('/api/v1/users/999999'));
    }
}
