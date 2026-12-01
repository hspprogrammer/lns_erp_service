<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\System\StoreRoleRequest;
use App\Http\Requests\System\UpdateRoleRequest;
use App\Http\Resources\RoleResource;
use App\Models\User;
use App\Services\UserService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;
use Spatie\Permission\Models\Role;

/**
 * 角色管理接口（《开发要求》9.2 / 3.1，B 组）。
 * 权限码合法性由 FormRequest Rule::in(Permission::all()) 校验；
 * 保护规则（admin 角色不可改删 / 不能删自持角色）在 UserService。
 */
class RoleController extends Controller
{
    public function __construct(private readonly UserService $userService) {}

    /**
     * GET /roles
     */
    #[OA\Get(
        path: '/api/v1/roles',
        operationId: 'rolesIndex',
        summary: '查询角色列表（含权限码）',
        tags: ['系统'],
        security: [['bearerAuth' => []]],
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => [['id' => 1, 'name' => 'admin', 'permissions' => ['material.view']]]])),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
        ]
    )]
    public function index(Request $request): JsonResponse
    {
        $roles = $this->userService->allRoles();

        return ApiResponse::success(RoleResource::collection($roles)->resolve($request));
    }

    /**
     * POST /roles：新建 + 权限同步。
     */
    #[OA\Post(
        path: '/api/v1/roles',
        operationId: 'rolesStore',
        summary: '创建角色',
        tags: ['系统'],
        security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(example: ['name' => 'admin', 'permissions' => ['project.view', 'bom.view']])),
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['id' => 5, 'name' => 'admin']])),
            new OA\Response(response: 422, ref: '#/components/responses/Error40001'),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
        ]
    )]
    public function store(StoreRoleRequest $request): JsonResponse
    {
        $role = $this->userService->createRole($request->validated());

        return ApiResponse::success(new RoleResource($role), '创建成功');
    }

    /**
     * PUT /roles/{id}：权限同步（admin 角色不可修改）。
     */
    #[OA\Put(
        path: '/api/v1/roles/{id}',
        operationId: 'rolesUpdate',
        summary: '编辑角色（权限码整体覆盖）',
        tags: ['系统'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: '角色ID', schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(example: ['name' => 'admin', 'permissions' => ['project.view', 'bom.view']])),
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['id' => 1, 'name' => 'admin']])),
            new OA\Response(response: 422, ref: '#/components/responses/Error40001'),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
            new OA\Response(response: 409, ref: '#/components/responses/Error40900'),
        ]
    )]
    public function update(UpdateRoleRequest $request, int $id): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $role = Role::query()->findOrFail($id);
        $role = $this->userService->updateRole($role, $request->validated(), $actor);

        return ApiResponse::success(new RoleResource($role), '更新成功');
    }

    /**
     * DELETE /roles/{id}：禁止删除 admin 角色与自己持有的角色。
     */
    #[OA\Delete(
        path: '/api/v1/roles/{id}',
        operationId: 'rolesDestroy',
        summary: '删除角色（内置角色不可删）',
        tags: ['系统'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: '角色ID', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => null])),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
            new OA\Response(response: 409, ref: '#/components/responses/Error40900'),
        ]
    )]
    public function destroy(Request $request, int $id): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $role = Role::query()->findOrFail($id);
        $this->userService->deleteRole($role, $actor);

        return ApiResponse::success(null, '删除成功');
    }

    /**
     * GET /permissions：分组权限树（角色授权页数据源）。
     */
    #[OA\Get(
        path: '/api/v1/permissions',
        operationId: 'permissionsIndex',
        summary: '查询权限码字典（按分组）',
        tags: ['系统'],
        security: [['bearerAuth' => []]],
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => [['group' => 'material', 'label' => '物料', 'permissions' => [['value' => 'material.view', 'label' => '物料查看']]]]])),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
        ]
    )]
    public function permissions(): JsonResponse
    {
        return ApiResponse::success(EnumController::permissionGroups());
    }
}
