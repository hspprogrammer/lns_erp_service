<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Enums\ErrorCode;
use App\Exceptions\BusinessException;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 账号状态校验：停用（status=0）或已软删的用户，其 Token 一律视为失效（40100）。
 *
 * auth:sanctum 只校验 Token 是否存在且未过期，不会复查 users.status；
 * 管理员在「用户管理」里停用账号后，若旧 Token 仍可用，等于停用无效（安全缺口）。
 * 配套：UserService::update() 在把用户改为停用时会吊销其 personal_access_tokens，
 * 本中间件兜底覆盖「Token 已签发但用户随后被停用/删除」的窗口。
 */
class EnsureUserActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return $next($request);
        }

        if (! $user->isActive() || $user->trashed()) {
            // 停用即失效：顺手吊销该用户剩余 Token，避免反复命中
            $user->tokens()->delete();

            throw new BusinessException(ErrorCode::UNAUTHENTICATED->defaultMessage(), ErrorCode::UNAUTHENTICATED);
        }

        return $next($request);
    }
}
