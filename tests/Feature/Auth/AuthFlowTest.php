<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\Concerns\ApiTestHelpers;
use Tests\TestCase;

/**
 * 认证流程补强（《开发要求》10.2）：资料/改密/刷新/登出/停用，含 Sanctum token 实际失效断言。
 */
class AuthFlowTest extends TestCase
{
    use ApiTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    /**
     * 走真实登录接口取 token（便于断言 token 吊销后的 401）。
     */
    private function loginForToken(string $account, string $password = 'password'): string
    {
        $data = $this->assertOkData($this->apiPost('/api/v1/auth/login', [
            'username' => $account,
            'password' => $password,
        ]));

        $this->assertNotEmpty($data['token']);
        $this->assertSame('Bearer', $data['token_type']);

        return (string) $data['token'];
    }

    /**
     * @return array<string, string>
     *
     * 注：同一测试方法内连续 HTTP 请求复用同一个 RequestGuard 实例，
     * 而 RequestGuard::setRequest() 不清缓存的 $user，故先 forgetGuards()
     * 保证按本次请求的 Bearer token 重新认证（真实运行环境每个请求都是全新实例）。
     */
    private function bearer(string $token): array
    {
        auth()->forgetGuards();

        return ['Authorization' => "Bearer {$token}"];
    }

    public function test_profile_update_changes_name_email_phone_and_keeps_username(): void
    {
        $user = User::factory()->username('flow_profile')->create(['password' => 'password']);
        $token = $this->loginForToken('flow_profile');

        $data = $this->assertOkData($this->putJson('/api/v1/auth/profile', [
            'name' => '新姓名',
            'email' => 'flow-profile@example.com',
            'phone' => '13900001111',
        ], $this->bearer($token)));

        $this->assertSame('新姓名', $data['name']);
        $this->assertSame('flow-profile@example.com', $data['email']);
        $this->assertSame('13900001111', $data['phone']);
        $this->assertSame('flow_profile', $data['username'], 'username 不可改');
        $this->assertArrayHasKey('permissions', $data);
        $this->assertArrayHasKey('accessible_warehouses', $data);

        $fresh = User::query()->findOrFail($user->id);
        $this->assertSame('新姓名', $fresh->name);
        $this->assertTrue(Hash::check('password', (string) $fresh->password), '改资料不影响密码');
    }

    public function test_profile_update_validation(): void
    {
        User::factory()->username('flow_profile2')->create(['password' => 'password']);
        User::factory()->username('flow_other')->create(['email' => 'taken@example.com', 'password' => 'password']);
        $token = $this->loginForToken('flow_profile2');

        // 姓名必填
        $response = $this->putJson('/api/v1/auth/profile', ['email' => 'ok@example.com'], $this->bearer($token));
        $this->assertBusinessCode(40001, $response);
        $this->assertArrayHasKey('name', (array) $response->json('data.errors'));

        // 邮箱格式
        $this->assertBusinessCode(40001, $this->putJson('/api/v1/auth/profile', [
            'name' => '张三',
            'email' => 'not-an-email',
        ], $this->bearer($token)));

        // 邮箱被他人占用
        $response = $this->putJson('/api/v1/auth/profile', [
            'name' => '张三',
            'email' => 'taken@example.com',
        ], $this->bearer($token));
        $this->assertBusinessCode(40001, $response);
        $this->assertSame('该邮箱已被其他账号使用', $response->json('msg'));
    }

    public function test_password_update_requires_valid_payload_and_correct_old_password(): void
    {
        User::factory()->username('flow_pwd')->create(['password' => 'password']);
        $token = $this->loginForToken('flow_pwd');

        // 缺原密码
        $response = $this->putJson('/api/v1/auth/password', [
            'password' => 'brandnew123',
            'password_confirmation' => 'brandnew123',
        ], $this->bearer($token));
        $this->assertBusinessCode(40001, $response);
        $this->assertSame('请输入原密码', $response->json('msg'));

        // 新密码过短
        $response = $this->putJson('/api/v1/auth/password', [
            'old_password' => 'password',
            'password' => 'short',
            'password_confirmation' => 'short',
        ], $this->bearer($token));
        $this->assertBusinessCode(40001, $response);
        $this->assertSame('新密码至少 8 位', $response->json('msg'));

        // 两次不一致
        $response = $this->putJson('/api/v1/auth/password', [
            'old_password' => 'password',
            'password' => 'brandnew123',
            'password_confirmation' => 'brandnew456',
        ], $this->bearer($token));
        $this->assertBusinessCode(40001, $response);
        $this->assertSame('两次输入的新密码不一致', $response->json('msg'));

        // 原密码错误（业务层 40001）
        $response = $this->putJson('/api/v1/auth/password', [
            'old_password' => 'wrong-old-password',
            'password' => 'brandnew123',
            'password_confirmation' => 'brandnew123',
        ], $this->bearer($token));
        $this->assertBusinessCode(40001, $response);
        $this->assertSame('原密码不正确', $response->json('msg'));

        $this->assertTrue(
            Hash::check('password', (string) User::query()->where('username', 'flow_pwd')->value('password')),
            '改密失败不应写入新密码',
        );
    }

    public function test_password_update_success_keeps_current_token_and_revokes_other_devices(): void
    {
        $user = User::factory()->username('flow_pwd2')->create(['password' => 'password']);
        $tokenA = $this->loginForToken('flow_pwd2');
        $tokenB = $this->loginForToken('flow_pwd2');
        $this->assertNotSame($tokenA, $tokenB);
        $this->assertSame(2, PersonalAccessToken::query()->where('tokenable_id', $user->id)->count());

        $response = $this->putJson('/api/v1/auth/password', [
            'old_password' => 'password',
            'password' => 'brandnew123',
            'password_confirmation' => 'brandnew123',
        ], $this->bearer($tokenA));
        $this->assertOkData($response);
        $this->assertSame('密码已修改', $response->json('msg'));

        // 当前 token 保留，其他设备 token 全部吊销
        $this->assertSame(1, PersonalAccessToken::query()->where('tokenable_id', $user->id)->count());
        $this->assertOkData($this->getJson('/api/v1/auth/me', $this->bearer($tokenA)));
        $this->assertBusinessCode(40100, $this->getJson('/api/v1/auth/me', $this->bearer($tokenB)));

        // 旧密码不可登录，新密码可登录
        $this->assertBusinessCode(40100, $this->apiPost('/api/v1/auth/login', [
            'username' => 'flow_pwd2',
            'password' => 'password',
        ]));
        $this->assertOkData($this->apiPost('/api/v1/auth/login', [
            'username' => 'flow_pwd2',
            'password' => 'brandnew123',
        ]));
    }

    public function test_password_update_under_transient_token_revokes_all_tokens(): void
    {
        $user = $this->actingAsRole('warehouse');
        $user->createToken('api');
        $user->createToken('mobile');
        $this->assertSame(2, PersonalAccessToken::query()->where('tokenable_id', $user->id)->count());

        // actingAs 的 TransientToken 无 id：无法定位「当前 token」，按实现吊销全部
        $this->assertOkData($this->putJson('/api/v1/auth/password', [
            'old_password' => 'password',
            'password' => 'brandnew123',
            'password_confirmation' => 'brandnew123',
        ]));

        $this->assertSame(0, PersonalAccessToken::query()->where('tokenable_id', $user->id)->count());
    }

    public function test_refresh_issues_new_token_and_revokes_old_one(): void
    {
        $user = User::factory()->username('flow_refresh')->create(['password' => 'password']);
        $user->assignRole('warehouse');
        $old = $this->loginForToken('flow_refresh');

        $data = $this->assertOkData($this->postJson('/api/v1/auth/refresh', [], $this->bearer($old)));

        $new = (string) $data['token'];
        $this->assertNotSame($old, $new);
        $this->assertSame('flow_refresh', $data['user']['username']);
        $this->assertSame(['warehouse'], $data['user']['roles']);
        $this->assertNotNull($data['expires_at']);
        $this->assertSame(1, PersonalAccessToken::query()->where('tokenable_id', $user->id)->count());

        $this->assertBusinessCode(40100, $this->getJson('/api/v1/auth/me', $this->bearer($old)));
        $this->assertOkData($this->getJson('/api/v1/auth/me', $this->bearer($new)));
    }

    public function test_refresh_and_logout_under_acting_as(): void
    {
        $this->actingAsRole('warehouse');

        $data = $this->assertOkData($this->apiPost('/api/v1/auth/refresh'));
        $this->assertNotEmpty($data['token']);

        $response = $this->apiPost('/api/v1/auth/logout');
        $this->assertOkData($response);
        $this->assertSame('已退出登录', $response->json('msg'));
    }

    public function test_logout_revokes_token_so_me_returns_40100(): void
    {
        $user = User::factory()->username('flow_logout')->create(['password' => 'password']);
        $token = $this->loginForToken('flow_logout');
        $this->assertSame(1, PersonalAccessToken::query()->where('tokenable_id', $user->id)->count());

        $response = $this->postJson('/api/v1/auth/logout', [], $this->bearer($token));
        $this->assertOkData($response);
        $this->assertSame('已退出登录', $response->json('msg'));

        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_type' => User::class, 'tokenable_id' => $user->id]);

        $me = $this->getJson('/api/v1/auth/me', $this->bearer($token));
        $me->assertStatus(401);
        $this->assertBusinessCode(40100, $me);
    }

    public function test_logout_only_affects_current_device(): void
    {
        $user = User::factory()->username('flow_multi')->create(['password' => 'password']);
        $pc = $this->loginForToken('flow_multi');
        $mobile = $this->loginForToken('flow_multi');

        $this->assertOkData($this->postJson('/api/v1/auth/logout', [], $this->bearer($pc)));

        $this->assertBusinessCode(40100, $this->getJson('/api/v1/auth/me', $this->bearer($pc)));
        $this->assertOkData($this->getJson('/api/v1/auth/me', $this->bearer($mobile)));
    }

    public function test_login_response_carries_roles_permissions_and_warehouses(): void
    {
        $warehouse = $this->makeWarehouse();
        $user = User::factory()->username('flow_payload')->create(['password' => 'password']);
        $user->assignRole('warehouse');
        $user->warehouses()->sync([$warehouse->id]);

        $data = $this->assertOkData($this->apiPost('/api/v1/auth/login', [
            'username' => 'flow_payload',
            'password' => 'password',
        ]));

        $this->assertNotNull($data['expires_at'], '.env 配置 SANCTUM_TOKEN_EXPIRATION_DAYS=7');
        $this->assertSame(['warehouse'], $data['user']['roles']);
        $this->assertContains('inventory.adjust', $data['user']['permissions']);
        $this->assertSame([(int) $warehouse->id], array_column($data['user']['accessible_warehouses'], 'id'));
        $this->assertNotNull($user->fresh()->last_login_at);
    }

    public function test_token_never_expires_when_days_is_zero(): void
    {
        Env::getRepository()->set('SANCTUM_TOKEN_EXPIRATION_DAYS', '0');

        try {
            User::factory()->username('flow_never')->create(['password' => 'password']);

            $data = $this->assertOkData($this->apiPost('/api/v1/auth/login', [
                'username' => 'flow_never',
                'password' => 'password',
            ]));

            // days <= 0 视为永不过期：expires_at 为 null 且 token 落库无过期时间
            $this->assertNull($data['expires_at']);
            $this->assertNull(PersonalAccessToken::query()->latest('id')->value('expires_at'));
            $this->assertOkData($this->getJson('/api/v1/auth/me', $this->bearer((string) $data['token'])));
        } finally {
            Env::getRepository()->clear('SANCTUM_TOKEN_EXPIRATION_DAYS');
        }
    }

    public function test_disabled_user_existing_token_and_relogin(): void
    {
        $user = User::factory()->username('flow_disabled')->create(['password' => 'password']);
        $token = $this->loginForToken('flow_disabled');

        $user->forceFill(['status' => 0])->save();
        $this->assertFalse($user->fresh()->isActive());

        // 停用即失效：user.active 中间件把停用用户的已签发 Token 视为无效（40100），
        // 并顺手吊销（《开发要求》9.2：Token 支持吊销）
        $this->assertBusinessCode(40100, $this->getJson('/api/v1/auth/me', $this->bearer($token)));
        $this->assertSame(0, $user->tokens()->count());

        // 停用账号无法再次登录（40300）
        $response = $this->apiPost('/api/v1/auth/login', [
            'username' => 'flow_disabled',
            'password' => 'password',
        ]);
        $response->assertStatus(403);
        $this->assertBusinessCode(40300, $response);
        $this->assertSame('账号已停用，请联系管理员', $response->json('msg'));
    }

    public function test_disable_via_user_api_revokes_tokens(): void
    {
        $admin = User::factory()->username('flow_disable_admin')->create(['password' => 'password']);
        $admin->assignRole('admin');
        $adminToken = $this->loginForToken('flow_disable_admin');

        $user = User::factory()->username('flow_disable_api')->create(['password' => 'password']);
        $user->assignRole('warehouse');
        $token = $this->loginForToken('flow_disable_api');
        $me = $this->assertOkData($this->getJson('/api/v1/auth/me', $this->bearer($token)));
        $this->assertSame('flow_disable_api', $me['username']);

        $this->assertOkData($this->putJson("/api/v1/users/{$user->id}", [
            'name' => $user->name,
            'email' => $user->email,
            'status' => 0,
        ], $this->bearer($adminToken)));

        // 通过管理接口停用同样立即吊销 Token
        $this->assertSame(0, $user->tokens()->count());
        $this->assertBusinessCode(40100, $this->getJson('/api/v1/auth/me', $this->bearer($token)));
    }

    public function test_deleted_user_cannot_login(): void
    {
        $user = User::factory()->username('flow_deleted')->create(['password' => 'password']);
        $user->delete();

        $this->assertBusinessCode(40100, $this->apiPost('/api/v1/auth/login', [
            'username' => 'flow_deleted',
            'password' => 'password',
        ]));
    }
}
