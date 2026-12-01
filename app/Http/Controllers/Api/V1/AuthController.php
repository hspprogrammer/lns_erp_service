<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\UpdatePasswordRequest;
use App\Http\Requests\Auth\UpdateProfileRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\AuthService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

/**
 * 认证接口（《开发要求》7.2 / docs/CONVENTIONS.md 4，B 组）。
 * 薄控制器：校验 + 调 AuthService + Resource 出参。
 */
class AuthController extends Controller
{
    public function __construct(private readonly AuthService $authService) {}

    /**
     * POST /auth/login：username 或 email + password，签发 Sanctum token。
     */
    #[OA\Post(
        path: '/api/v1/auth/login',
        operationId: 'authLogin',
        summary: '登录并签发 Token（公开接口，限流）',
        tags: ['认证'],
        security: [],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(example: ['username' => 'admin', 'password' => 'Aa123456'])),
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['token' => '1|abcdefg', 'token_type' => 'Bearer', 'expires_at' => '2026-12-01T10:00:00+08:00', 'user' => ['id' => 1, 'username' => 'admin', 'name' => '管理员', 'roles' => ['admin'], 'permissions' => ['material.view'], 'accessible_warehouses' => [1]]]])),
            new OA\Response(response: 422, ref: '#/components/responses/Error40001'),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
        ]
    )]
    public function login(LoginRequest $request): JsonResponse
    {
        $credentials = $request->credentials();
        $result = $this->authService->login($credentials['username'], $credentials['password']);

        return ApiResponse::success([
            'token' => $result['token'],
            'token_type' => 'Bearer',
            'expires_at' => $result['expires_at'],
            'user' => $this->userPayload($result['user'], $request),
        ]);
    }

    /**
     * GET /auth/me：用户 + roles + permissions + accessible_warehouses。
     */
    #[OA\Get(
        path: '/api/v1/auth/me',
        operationId: 'authMe',
        summary: '获取当前登录用户信息（角色/权限/可访问仓库）',
        tags: ['认证'],
        security: [['bearerAuth' => []]],
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['id' => 1, 'username' => 'admin', 'name' => '管理员', 'roles' => ['admin'], 'permissions' => ['material.view'], 'accessible_warehouses' => [1]]])),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
        ]
    )]
    public function me(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return ApiResponse::success($this->userPayload($user, $request));
    }

    /**
     * POST /auth/refresh：吊销当前 token 后重新签发。
     */
    #[OA\Post(
        path: '/api/v1/auth/refresh',
        operationId: 'authRefresh',
        summary: '吊销当前 Token 并重新签发',
        tags: ['认证'],
        security: [['bearerAuth' => []]],
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['token' => '1|abcdefg', 'token_type' => 'Bearer', 'expires_at' => '2026-12-01T10:00:00+08:00', 'user' => ['id' => 1, 'username' => 'admin', 'name' => '管理员', 'roles' => ['admin'], 'permissions' => ['material.view'], 'accessible_warehouses' => [1]]]])),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
        ]
    )]
    public function refresh(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $result = $this->authService->refresh($user);

        return ApiResponse::success([
            'token' => $result['token'],
            'token_type' => 'Bearer',
            'expires_at' => $result['expires_at'],
            'user' => $this->userPayload($result['user'], $request),
        ]);
    }

    /**
     * POST /auth/logout：吊销当前 token。
     */
    #[OA\Post(
        path: '/api/v1/auth/logout',
        operationId: 'authLogout',
        summary: '退出登录（吊销当前 Token）',
        tags: ['认证'],
        security: [['bearerAuth' => []]],
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => null])),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
        ]
    )]
    public function logout(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->authService->logout($user);

        return ApiResponse::success(null, '已退出登录');
    }

    /**
     * PUT /auth/profile：修改本人资料。
     */
    #[OA\Put(
        path: '/api/v1/auth/profile',
        operationId: 'authProfileUpdate',
        summary: '修改本人资料',
        tags: ['认证'],
        security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(example: ['name' => '管理员', 'email' => 'admin@example.com', 'phone' => '13800000000'])),
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['id' => 1, 'username' => 'admin', 'name' => '管理员', 'roles' => ['admin'], 'permissions' => ['material.view'], 'accessible_warehouses' => [1]]])),
            new OA\Response(response: 422, ref: '#/components/responses/Error40001'),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
        ]
    )]
    public function updateProfile(UpdateProfileRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $updated = $this->authService->updateProfile($user, $request->validated());
        $updated->loadMissing('roles', 'warehouses');

        return ApiResponse::success(
            (new UserResource($updated))->additional(['with_access' => true])->resolve($request),
            '资料已更新',
        );
    }

    /**
     * PUT /auth/password：修改本人密码。
     */
    #[OA\Put(
        path: '/api/v1/auth/password',
        operationId: 'authPasswordUpdate',
        summary: '修改本人密码',
        tags: ['认证'],
        security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(example: ['old_password' => 'Aa123456', 'password' => 'Bb123456', 'password_confirmation' => 'Bb123456'])),
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => null])),
            new OA\Response(response: 422, ref: '#/components/responses/Error40001'),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 409, ref: '#/components/responses/Error40900'),
        ]
    )]
    public function updatePassword(UpdatePasswordRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->authService->updatePassword(
            $user,
            (string) $request->input('old_password'),
            (string) $request->input('password'),
        );

        return ApiResponse::success(null, '密码已修改');
    }

    /**
     * 用户完整出参（含 roles / permissions / accessible_warehouses）。
     *
     * @return array<string, mixed>
     */
    private function userPayload(User $user, Request $request): array
    {
        $user->loadMissing('roles', 'warehouses');

        /** @var array<string, mixed> $payload */
        $payload = (new UserResource($user))->additional(['with_access' => true])->resolve($request);

        return $payload;
    }
}
