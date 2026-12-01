<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ErrorCode;
use App\Exceptions\BusinessException;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\NewAccessToken;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * 认证服务（《开发要求》3.1 / 7.2 认证模块，B 组）。
 *
 * - 登录支持 username 或 email（登录限流由路由 throttle:login 承担）；
 * - token 过期时间读 env SANCTUM_TOKEN_EXPIRATION_DAYS（<=0 视为永不过期），
 *   config/sanctum.php 为共享文件不修改，这里用 createToken($name, $abilities, $expiresAt) 实现；
 * - refresh = 吊销当前 token + 重新签发。
 */
class AuthService
{
    /** token 名称（区分设备来源时可扩展）。 */
    private const TOKEN_NAME = 'api';

    /**
     * 账号密码登录：校验 status=1，写 last_login_at，签发 Sanctum token。
     *
     * @return array{token: string, expires_at: string|null, user: User}
     */
    public function login(string $account, string $password): array
    {
        $account = trim($account);

        /** @var User|null $user */
        $user = User::query()
            ->where(fn ($q) => $q->where('username', $account)->orWhere('email', $account))
            ->first();

        // 用户不存在与密码错误返回同一提示，避免账号枚举
        if ($user === null || ! Hash::check($password, $user->password)) {
            throw new BusinessException('账号或密码错误', ErrorCode::UNAUTHENTICATED);
        }

        if (! $user->isActive()) {
            throw new BusinessException('账号已停用，请联系管理员', ErrorCode::FORBIDDEN);
        }

        $user->forceFill(['last_login_at' => now()])->saveQuietly();

        $accessToken = $this->issueToken($user);

        return [
            'token' => $accessToken->plainTextToken,
            'expires_at' => $this->expiresAt()?->toIso8601String(),
            'user' => $user,
        ];
    }

    /**
     * 吊销当前 token 并重新签发（POST /auth/refresh）。
     *
     * @return array{token: string, expires_at: string|null, user: User}
     */
    public function refresh(User $user): array
    {
        $this->revokeCurrentToken($user);

        $accessToken = $this->issueToken($user);

        return [
            'token' => $accessToken->plainTextToken,
            'expires_at' => $this->expiresAt()?->toIso8601String(),
            'user' => $user,
        ];
    }

    /**
     * 退出登录：只吊销当前 token（其余设备不受影响）。
     */
    public function logout(User $user): void
    {
        $this->revokeCurrentToken($user);
    }

    /**
     * 修改本人资料（username 不可改）。
     *
     * @param  array{name?: string, email?: string|null, phone?: string|null}  $data
     */
    public function updateProfile(User $user, array $data): User
    {
        $user->fill($data)->save();

        return $user->refresh();
    }

    /**
     * 修改本人密码：校验旧密码，成功后吊销除当前 token 外的其他 token。
     */
    public function updatePassword(User $user, string $oldPassword, string $newPassword): void
    {
        if (! Hash::check($oldPassword, $user->password)) {
            throw new BusinessException('原密码不正确', ErrorCode::VALIDATION_FAILED);
        }

        $user->forceFill(['password' => $newPassword])->save();

        $currentId = $user->currentAccessToken() instanceof PersonalAccessToken
            ? $user->currentAccessToken()->id
            : null;

        $query = $user->tokens();
        if ($currentId !== null) {
            $query->whereKeyNot($currentId);
        }
        $query->delete();
    }

    /**
     * 签发 token：过期时间 = now + SANCTUM_TOKEN_EXPIRATION_DAYS 天。
     */
    private function issueToken(User $user): NewAccessToken
    {
        return $user->createToken(self::TOKEN_NAME, ['*'], $this->expiresAt());
    }

    private function expiresAt(): ?Carbon
    {
        $days = (int) env('SANCTUM_TOKEN_EXPIRATION_DAYS', 7);

        return $days > 0 ? now()->addDays($days) : null;
    }

    /**
     * 吊销当前 token；测试态 actingAs 的 TransientToken 无 id，直接跳过。
     */
    private function revokeCurrentToken(User $user): void
    {
        $token = $user->currentAccessToken();

        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }
    }
}
