<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ApiTestHelpers;
use Tests\TestCase;

/**
 * 登录接口测试：成功（username/email）、停用拒绝、错误密码 40100。
 */
class AuthLoginTest extends TestCase
{
    use ApiTestHelpers, RefreshDatabase;

    public function test_login_success_with_username(): void
    {
        $user = User::factory()->username('tester01')->create(['password' => 'password', 'name' => '测试员']);

        $data = $this->assertOkData($this->apiPost('/api/v1/auth/login', [
            'username' => 'tester01',
            'password' => 'password',
        ]));

        $this->assertNotEmpty($data['token']);
        $this->assertSame('Bearer', $data['token_type']);
        $this->assertSame('tester01', $data['user']['username']);
        $this->assertSame('测试员', $data['user']['name']);
        $this->assertNotNull(User::query()->find($user->id)?->last_login_at);
    }

    public function test_login_success_with_email(): void
    {
        User::factory()->create(['email' => 'tester02@example.com', 'password' => 'password']);

        $data = $this->assertOkData($this->apiPost('/api/v1/auth/login', [
            'username' => 'tester02@example.com',
            'password' => 'password',
        ]));

        $this->assertNotEmpty($data['token']);
        $this->assertSame('tester02@example.com', $data['user']['email']);
    }

    public function test_login_disabled_user_rejected(): void
    {
        User::factory()->username('disabled01')->disabled()->create(['password' => 'password']);

        $response = $this->apiPost('/api/v1/auth/login', [
            'username' => 'disabled01',
            'password' => 'password',
        ]);

        $response->assertStatus(403);
        $this->assertBusinessCode(40300, $response);
    }

    public function test_login_wrong_password_40100(): void
    {
        User::factory()->username('tester03')->create(['password' => 'password']);

        $response = $this->apiPost('/api/v1/auth/login', [
            'username' => 'tester03',
            'password' => 'wrong-password',
        ]);

        $response->assertStatus(401);
        $this->assertBusinessCode(40100, $response);
    }

    public function test_login_unknown_account_40100(): void
    {
        $response = $this->apiPost('/api/v1/auth/login', [
            'username' => 'nobody-here',
            'password' => 'password',
        ]);

        $response->assertStatus(401);
        $this->assertBusinessCode(40100, $response);
    }

    public function test_me_requires_token(): void
    {
        $response = $this->apiGet('/api/v1/auth/me');

        $response->assertStatus(401);
        $this->assertBusinessCode(40100, $response);
    }
}
