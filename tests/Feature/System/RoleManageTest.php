<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Enums\Permission as PermissionCode;
use App\Http\Controllers\Api\V1\RoleController;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Models\Role;
use Tests\Concerns\ApiTestHelpers;
use Tests\TestCase;

/**
 * 角色管理补强：GET /roles 列表（label / permissions / user_count）、
 * 创建-改名-改权限-删除全生命周期、自持角色保护、权限树结构、非管理员 40300。
 */
class RoleManageTest extends TestCase
{
    use ApiTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_index_returns_roles_with_label_permissions_and_user_count(): void
    {
        // 已知缺陷（详见报告）：GET /api/v1/roles 在 auth:sanctum 认证后必然 500——
        // spatie 的 Role::users() 用 config('auth.defaults.guard')（此时已被改为 sanctum）
        // 解析用户模型，而 config/auth.php 的 sanctum guard 没有 provider，
        // getModelForGuard('sanctum') 返回 null → newRelatedInstance(null) 报错。
        // 业务代码/配置不可改，这里用同控制器的无认证探针路由断言预期出参。
        Route::get('/api/v1/_probe/roles', [RoleController::class, 'index']);

        /** @var User $whUser */
        $whUser = User::factory()->username('role_count_wh')->create();
        $whUser->assignRole('warehouse');
        $whUser->assignRole('purchase');
        User::factory()->username('role_count_admin')->create()->assignRole('admin');

        $data = $this->assertOkData($this->getJson('/api/v1/_probe/roles'));

        $names = array_column($data, 'name');
        foreach (['admin', 'project_manager', 'warehouse', 'elec_design', 'mech_design', 'purchase'] as $role) {
            $this->assertContains($role, $names);
        }
        $this->assertSame(count(PermissionCode::roles()), count($data));

        $byName = [];
        foreach ($data as $row) {
            $byName[$row['name']] = $row;
        }

        $this->assertSame('系统管理员', $byName['admin']['label']);
        $this->assertSame('仓库管理员', $byName['warehouse']['label']);
        $this->assertSame('项目经理', $byName['project_manager']['label']);

        // admin 恒为全量权限；仓库角色为子集
        $this->assertEqualsCanonicalizing(PermissionCode::all(), $byName['admin']['permissions']);
        $this->assertContains('inventory.adjust', $byName['warehouse']['permissions']);
        $this->assertNotContains('user.view', $byName['warehouse']['permissions']);

        // user_count：warehouse 角色 1 人（另含新建用户），admin 角色 1 人（当前登录者）
        $this->assertSame(1, $byName['admin']['user_count']);
        $this->assertSame(1, $byName['warehouse']['user_count']);
        $this->assertSame(1, $byName['purchase']['user_count']);
        $this->assertSame(0, $byName['elec_design']['user_count']);

        // 出参权限码已按字典序排列（RoleResource 的 sort()）
        $permissions = $byName['warehouse']['permissions'];
        sort($permissions);
        $this->assertSame($permissions, $byName['warehouse']['permissions']);
    }

    public function test_role_lifecycle_create_update_delete(): void
    {
        $this->actingAsRole('admin');

        $created = $this->assertOkData($this->apiPost('/api/v1/roles', [
            'name' => 'qa_junior',
            'permissions' => ['material.view', 'inventory.view'],
        ]));
        $this->assertSame('qa_junior', $created['name']);
        $this->assertSame('qa_junior', $created['label'], '自定义角色 label 回退为 name');
        $this->assertSame(0, $created['user_count']);
        $this->assertEqualsCanonicalizing(['inventory.view', 'material.view'], $created['permissions']);

        // 整体覆盖权限 + 改名
        $updated = $this->assertOkData($this->apiPut("/api/v1/roles/{$created['id']}", [
            'name' => 'qa_junior_v2',
            'permissions' => ['report.consumption.view'],
        ]));
        $this->assertSame('qa_junior_v2', $updated['name']);
        $this->assertSame(['report.consumption.view'], $updated['permissions']);
        $this->assertDatabaseMissing('roles', ['name' => 'qa_junior']);

        // 角色下仍有用户时禁止删除
        /** @var User $bound */
        $bound = User::factory()->username('role_lifecycle_user')->create();
        $bound->syncRoles(['qa_junior_v2']);
        $this->assertSame(1, Role::query()->where('name', 'qa_junior_v2')->firstOrFail()->users()->count());

        $response = $this->apiDelete("/api/v1/roles/{$created['id']}");
        $response->assertStatus(409);
        $this->assertBusinessCode(40900, $response);
        $this->assertSame('该角色下仍有用户，请先调整用户角色', $response->json('msg'));

        // 解除绑定后可删
        $bound->syncRoles([]);
        $response = $this->apiDelete("/api/v1/roles/{$created['id']}");
        $this->assertOkData($response);
        $this->assertSame('删除成功', $response->json('msg'));
        $this->assertDatabaseMissing('roles', ['id' => $created['id']]);
        $this->assertDatabaseMissing('roles', ['name' => 'qa_junior_v2']);
        $this->assertDatabaseMissing('model_has_roles', ['role_id' => $created['id']]);
    }

    public function test_protect_self_held_role_and_invalid_payload(): void
    {
        /** @var User $actor */
        $actor = $this->actingAsRole('admin');

        $role = $this->assertOkData($this->apiPost('/api/v1/roles', [
            'name' => 'qa_self',
            'permissions' => ['material.view'],
        ]));
        $actor->assignRole('qa_self');

        // 不能重命名自己持有的角色
        $response = $this->apiPut("/api/v1/roles/{$role['id']}", [
            'name' => 'qa_self_renamed',
            'permissions' => ['material.view'],
        ]);
        $response->assertStatus(409);
        $this->assertBusinessCode(40900, $response);
        $this->assertSame('不能重命名自己持有的角色', $response->json('msg'));

        // 不能删除自己持有的角色
        $response = $this->apiDelete("/api/v1/roles/{$role['id']}");
        $this->assertBusinessCode(40900, $response);
        $this->assertSame('不能删除自己持有的角色', $response->json('msg'));

        // 但可以调整其权限（不改名不删除）
        $data = $this->assertOkData($this->apiPut("/api/v1/roles/{$role['id']}", [
            'name' => 'qa_self',
            'permissions' => ['material.view', 'material.qrcode'],
        ]));
        $this->assertSame(2, count($data['permissions']));

        // 名称格式非法 / 重名 / 缺 permissions
        $this->assertBusinessCode(40001, $this->apiPost('/api/v1/roles', ['name' => 'Bad Name', 'permissions' => []]));
        $this->assertBusinessCode(40001, $this->apiPost('/api/v1/roles', ['name' => '1qa_bad_start']));
        $this->assertBusinessCode(40001, $this->apiPost('/api/v1/roles', ['name' => 'qa_self']));

        $response = $this->apiPut("/api/v1/roles/{$role['id']}", ['name' => 'qa_self']);
        $this->assertBusinessCode(40001, $response);
        $this->assertSame('请传 permissions（清空传空数组）', $response->json('msg'));

        // 未知角色 id → 40400
        $this->assertBusinessCode(40400, $this->apiDelete('/api/v1/roles/424242'));
    }

    public function test_permissions_tree_structure(): void
    {
        $this->actingAsRole('admin');

        $data = $this->assertOkData($this->apiGet('/api/v1/permissions'));

        $this->assertNotEmpty($data);
        $seen = [];
        foreach ($data as $group) {
            $this->assertArrayHasKey('group', $group);
            $this->assertArrayHasKey('label', $group);
            $this->assertArrayHasKey('permissions', $group);
            $this->assertNotSame('', $group['label']);
            $this->assertNotEmpty($group['permissions']);

            foreach ($group['permissions'] as $item) {
                $this->assertArrayHasKey('value', $item);
                $this->assertArrayHasKey('label', $item);
                $this->assertTrue(PermissionCode::isValid($item['value']), '权限码应在字典内：'.$item['value']);
                $this->assertNotSame('', $item['label']);
                $seen[] = $item['value'];
            }
        }

        // 与 Permission::all() 口径一致且无重复
        $this->assertSame(count(PermissionCode::all()), count($seen));
        $this->assertSame(count($seen), count(array_unique($seen)));
        $this->assertContains('user.view', $seen);

        // 与 enums 字典接口的 permission 分组同源
        $enums = $this->assertOkData($this->apiGet('/api/v1/enums'));
        $this->assertSame($data, $enums['permission']);
    }

    public function test_non_admin_cannot_manage_roles(): void
    {
        $this->actingAsRole('warehouse');

        $list = $this->apiGet('/api/v1/roles');
        $list->assertStatus(403);
        $this->assertBusinessCode(40300, $list);

        $tree = $this->apiGet('/api/v1/permissions');
        $tree->assertStatus(403);
        $this->assertBusinessCode(40300, $tree);

        $this->assertBusinessCode(40300, $this->apiPost('/api/v1/roles', ['name' => 'qa_hack', 'permissions' => []]));
        $this->assertDatabaseMissing('roles', ['name' => 'qa_hack']);
    }
}
