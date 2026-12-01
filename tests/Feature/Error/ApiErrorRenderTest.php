<?php

declare(strict_types=1);

namespace Tests\Feature\Error;

use App\Models\Material;
use App\Models\MaterialCategory;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\Concerns\ApiTestHelpers;
use Tests\TestCase;

/**
 * 统一异常渲染测试（App\Exceptions\ApiExceptionHandler + ErrorCode）。
 * 断言 {code,msg,data} 结构、HTTP 状态码与业务码配对：40100/40300/40301/40001/40400/40500/40900/42900。
 */
class ApiErrorRenderTest extends TestCase
{
    use ApiTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    /**
     * 真实登录取 Bearer Token（user.active 与吊销分支必须走真 Token）。
     */
    private function loginToken(string $username, string $password = 'password'): string
    {
        $data = $this->assertOkData($this->apiPost('/api/v1/auth/login', [
            'username' => $username,
            'password' => $password,
        ]));

        return (string) $data['token'];
    }

    /**
     * @return array<string, string>
     */
    private function bearer(string $token): array
    {
        auth()->forgetGuards();

        return ['Authorization' => "Bearer {$token}"];
    }

    public function test_unauthenticated_requests_render_401_40100(): void
    {
        // 完全没有 Token
        $response = $this->getJson('/api/v1/materials');
        $response->assertStatus(401);
        $this->assertBusinessCode(40100, $response);
        $this->assertSame(['code', 'msg', 'data'], array_keys($response->json()));
        $this->assertSame('未登录或登录已失效', $response->json('msg'), '统一中文文案（不再直出框架英文）');
        $this->assertNull($response->json('data'));

        // 伪造 / 未知 Token
        $this->getJson('/api/v1/auth/me', ['Authorization' => 'Bearer not-a-real-token'])
            ->assertStatus(401);
        $this->assertBusinessCode(40100, $this->postJson('/api/v1/auth/logout'));
        $this->assertBusinessCode(40100, $this->deleteJson('/api/v1/users/1'));
    }

    public function test_revoked_token_renders_401_40100(): void
    {
        $user = User::factory()->username('err_revoke')->create(['password' => 'password']);
        $user->assignRole('admin');

        $tokenA = $this->loginToken('err_revoke');
        $tokenB = $this->loginToken('err_revoke');
        $this->assertSame(2, PersonalAccessToken::query()->where('tokenable_id', $user->id)->count());
        $this->assertOkData($this->getJson('/api/v1/auth/me', $this->bearer($tokenA)));

        // 登出吊销：只影响当前 Token
        $this->assertOkData($this->postJson('/api/v1/auth/logout', [], $this->bearer($tokenA)));
        $response = $this->getJson('/api/v1/auth/me', $this->bearer($tokenA));
        $response->assertStatus(401);
        $this->assertBusinessCode(40100, $response);
        $this->assertSame(1, PersonalAccessToken::query()->where('tokenable_id', $user->id)->count());

        // 吊销剩余 Token（等价于管理端重置密码/停用）后旧 Token 一律 40100
        PersonalAccessToken::query()->where('tokenable_id', $user->id)->delete();
        $response = $this->getJson('/api/v1/warehouses', $this->bearer($tokenB));
        $response->assertStatus(401);
        $this->assertBusinessCode(40100, $response);
    }

    public function test_missing_permission_renders_403_40300(): void
    {
        $this->actingAsRole('warehouse');

        $response = $this->apiPost('/api/v1/roles', ['name' => 'ghost_role', 'label' => '幽灵角色', 'permissions' => []]);
        $response->assertStatus(403);
        $this->assertBusinessCode(40300, $response);
        $this->assertNull($response->json('data'));
        $this->assertSame('无权限执行该操作', $response->json('msg'), '统一中文文案（不再直出 spatie 英文）');

        // purchase 无 user.delete
        $victim = User::factory()->create();
        $this->actingAsRole('purchase');
        $response = $this->apiDelete("/api/v1/users/{$victim->id}");
        $response->assertStatus(403);
        $this->assertBusinessCode(40300, $response);
        $this->assertDatabaseHas('users', ['id' => $victim->id, 'deleted_at' => null]);
    }

    public function test_data_scope_violation_renders_403_40301(): void
    {
        $w1 = $this->makeWarehouse(['code' => 'WH-E1']);
        $w2 = $this->makeWarehouse(['code' => 'WH-E2']);
        $material = Material::factory()->create();

        $user = $this->actingAsRole('warehouse', [(int) $w1->id]);
        $response = $this->apiPost('/api/v1/inventory/adjust', [
            'warehouse_id' => $w2->id,
            'material_id' => $material->id,
            'delta' => '1',
            'reason' => '越权调整',
        ]);

        $response->assertStatus(403);
        $this->assertBusinessCode(40301, $response);
        $this->assertSame("无权访问仓库[{$w2->id}]的数据", $response->json('msg'));
        $this->assertTrue($user->hasPermissionTo('inventory.adjust'), '功能权限具备，仅数据权限越界');

        // 40300 与 40301 在响应体里可区分
        $this->actingAsRole('warehouse');
        $this->assertBusinessCode(40300, $this->apiPost('/api/v1/users', [
            'username' => 'err_ghost', 'name' => '仓管建号', 'password' => 'pass123456', 'password_confirmation' => 'pass123456',
        ]));
    }

    public function test_validation_failure_renders_422_40001_with_errors(): void
    {
        $this->actingAsRole('admin');

        $response = $this->apiPost('/api/v1/materials', []);
        $response->assertStatus(422);
        $this->assertBusinessCode(40001, $response);
        $this->assertSame('请输入物料编码', $response->json('msg'), 'msg 取第一条错误');

        $errors = $response->json('data.errors');
        $this->assertIsArray($errors);
        foreach (['code', 'name'] as $field) {
            $this->assertArrayHasKey($field, $errors);
            $this->assertIsArray($errors[$field]);
            $this->assertNotEmpty($errors[$field][0]);
        }
        // unit / manage_type 由 prepareForValidation 补默认值，不会报错
        $this->assertArrayNotHasKey('manage_type', $errors);
        $this->assertArrayNotHasKey('unit', $errors);

        // query 参数校验同样走 40001
        $response = $this->apiGet('/api/v1/users', ['size' => 0]);
        $response->assertStatus(422);
        $this->assertBusinessCode(40001, $response);
        $this->assertArrayHasKey('size', (array) $response->json('data.errors'));
    }

    public function test_missing_resource_and_route_render_404_40400(): void
    {
        $this->actingAsRole('admin');

        $response = $this->apiGet('/api/v1/users/999999');
        $response->assertStatus(404);
        $this->assertBusinessCode(40400, $response);
        $this->assertSame('资源不存在', $response->json('msg'));
        $this->assertNull($response->json('data'));

        // 物料 / 分类软删后同样 40400
        $material = Material::factory()->create();
        $material->delete();
        $this->assertBusinessCode(40400, $this->apiGet("/api/v1/materials/{$material->id}"));

        // 不存在的 API 路由
        $response = $this->getJson('/api/v1/no-such-endpoint');
        $response->assertStatus(404);
        $this->assertBusinessCode(40400, $response);
    }

    public function test_wrong_method_renders_405_40500(): void
    {
        $response = $this->postJson('/api/v1/auth/me');
        $response->assertStatus(405);
        $this->assertBusinessCode(40500, $response);
        $this->assertSame('请求方法不被允许', $response->json('msg'));

        // 集合路由不接受 PATCH/DELETE
        $this->assertBusinessCode(40500, $this->patchJson('/api/v1/materials', []));
        $this->assertBusinessCode(40500, $this->deleteJson('/api/v1/materials'));
    }

    public function test_business_conflict_renders_409_40900(): void
    {
        $this->actingAsRole('admin');
        $category = MaterialCategory::factory()->create();

        $response = $this->apiPut("/api/v1/material-categories/{$category->id}", [
            'name' => $category->name,
            'parent_id' => $category->id,
        ]);
        $response->assertStatus(409);
        $this->assertBusinessCode(40900, $response);
        $this->assertSame('父分类不能是自身', $response->json('msg'));
        $this->assertNull($response->json('data'));
        $this->assertDatabaseHas('material_category', ['id' => $category->id, 'parent_id' => 0]);
    }

    public function test_disabled_account_token_renders_401_40100(): void
    {
        $user = User::factory()->username('err_inactive')->create(['password' => 'password']);
        $user->assignRole('admin');
        $token = $this->loginToken('err_inactive');
        $this->assertOkData($this->getJson('/api/v1/auth/me', $this->bearer($token)));

        // 绕过 UserService 直接停用：user.active 中间件必须兜住
        $user->forceFill(['status' => 0])->save();
        $response = $this->getJson('/api/v1/materials', $this->bearer($token));
        $response->assertStatus(401);
        $this->assertBusinessCode(40100, $response);
        $this->assertSame('未登录或登录已失效', $response->json('msg'), 'BusinessException 走 40100 默认中文');
        $this->assertSame(0, PersonalAccessToken::query()->where('tokenable_id', $user->id)->count(), '命中即顺手吊销');
    }

    public function test_soft_deleted_account_token_renders_401_40100(): void
    {
        $user = User::factory()->username('err_gone')->create(['password' => 'password']);
        $user->assignRole('warehouse');
        $token = $this->loginToken('err_gone');

        $user->delete();

        $response = $this->getJson('/api/v1/warehouses', $this->bearer($token));
        $response->assertStatus(401);
        $this->assertBusinessCode(40100, $response);
    }

    public function test_login_throttle_renders_429_42900(): void
    {
        User::factory()->username('err_throttle')->create(['password' => 'password']);

        // RateLimiter::for('login')：同一 IP+账号 每分钟 10 次
        for ($i = 0; $i < 10; $i++) {
            $this->apiPost('/api/v1/auth/login', ['username' => 'err_throttle', 'password' => 'wrong-password']);
        }

        $response = $this->apiPost('/api/v1/auth/login', ['username' => 'err_throttle', 'password' => 'wrong-password']);
        $response->assertStatus(429);
        $this->assertBusinessCode(42900, $response);
        $this->assertSame('请求过于频繁，请稍后再试', $response->json('msg'));

        // 其他账号不受同一 key 影响
        User::factory()->username('err_throttle_other')->create(['password' => 'password']);
        $this->assertBusinessCode(40100, $this->apiPost('/api/v1/auth/login', [
            'username' => 'err_throttle_other',
            'password' => 'wrong-password',
        ]));
    }

    public function test_api_validation_failure_on_web_style_request_still_json(): void
    {
        // /api/* 一律走 API 渲染：即使客户端 Accept 不是 json，也返回 {code,msg,data}
        $this->actingAsRole('admin');
        $response = $this->withHeaders(['Accept' => 'text/html'])->post('/api/v1/materials', []);

        $response->assertStatus(422);
        $this->assertBusinessCode(40001, $response);
        $this->assertStringContainsString('application/json', (string) $response->headers->get('Content-Type'));
    }

    public function test_missing_warehouse_renders_404_not_data_scope_403(): void
    {
        $this->actingAsRole('admin');
        Warehouse::factory()->create(['code' => 'WH-SAMPLE']);

        // 已修：控制器先查存在性再判数据权限 → 不存在的仓库是 40400，越权才是 40301
        $response = $this->apiGet('/api/v1/warehouses/424242');
        $response->assertStatus(404);
        $this->assertBusinessCode(40400, $response);
        $this->assertSame('资源不存在', $response->json('msg'));
    }
}
