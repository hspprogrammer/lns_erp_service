<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\System\ListUserRequest;
use App\Http\Requests\System\ResetPasswordRequest;
use App\Http\Requests\System\StoreUserRequest;
use App\Http\Requests\System\SyncUserWarehousesRequest;
use App\Http\Requests\System\UpdateUserRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\UserService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

/**
 * 用户管理接口（《开发要求》9.2 / 3.2，B 组）。
 * 保护规则（不能删自己 / 不能删 admin / 不能改自己角色与状态）在 UserService。
 */
class UserController extends Controller
{
    public function __construct(private readonly UserService $userService) {}

    /**
     * GET /users
     */
    #[OA\Get(
        path: '/api/v1/users',
        operationId: 'usersIndex',
        summary: '分页查询用户列表',
        tags: ['系统'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'page', in: 'query', description: '页码', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'size', in: 'query', description: '每页条数（≤200）', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'keyword', in: 'query', description: '关键字（编码/名称/单号）', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'status', in: 'query', description: '状态（0停用/1启用）', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'role', in: 'query', description: '角色名过滤', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['list' => [['id' => 1, 'username' => 'admin', 'name' => '管理员', 'roles' => ['admin'], 'status' => 1]], 'total' => 1, 'page' => 1, 'size' => 20]])),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
        ]
    )]
    public function index(ListUserRequest $request): JsonResponse
    {
        $paginator = $this->userService->paginate($request->filters());
        $paginator->through(fn (User $user): array => (new UserResource($user))->toArray($request));

        return ApiResponse::paginated($paginator);
    }

    /**
     * POST /users：新建 + 角色分配 + 数据权限仓库同步。
     */
    #[OA\Post(
        path: '/api/v1/users',
        operationId: 'usersStore',
        summary: '创建用户',
        tags: ['系统'],
        security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(example: ['username' => 'wh01', 'name' => '仓管员', 'email' => 'wh@example.com', 'phone' => '13800000001', 'password' => 'Aa123456', 'password_confirmation' => 'Aa123456', 'status' => 1, 'remark' => '', 'roles' => ['admin'], 'warehouse_ids' => [1]])),
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['id' => 2, 'username' => 'wh01', 'name' => '仓管员']])),
            new OA\Response(response: 422, ref: '#/components/responses/Error40001'),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
        ]
    )]
    public function store(StoreUserRequest $request): JsonResponse
    {
        $user = $this->userService->create($request->validated());

        return ApiResponse::success(new UserResource($user), '创建成功');
    }

    /**
     * GET /users/{id}
     */
    #[OA\Get(
        path: '/api/v1/users/{id}',
        operationId: 'usersShow',
        summary: '查询用户详情（含角色与数据权限）',
        tags: ['系统'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: '用户ID', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['id' => 1, 'username' => 'admin', 'name' => '管理员', 'roles' => ['admin'], 'permissions' => ['material.view'], 'warehouse_ids' => [1]]])),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
        ]
    )]
    public function show(Request $request, int $id): JsonResponse
    {
        $user = User::query()->findOrFail($id);
        $user->loadMissing('roles', 'warehouses');

        return ApiResponse::success(
            (new UserResource($user))->additional(['with_access' => true])->resolve($request),
        );
    }

    /**
     * GET /users/options：用户下拉（id/name/username/roles），最多 200 条，仅启用用户。
     * 权限（project.view 或 user.view 任一）由路由中间件控制。
     */
    #[OA\Get(
        path: '/api/v1/users/options',
        operationId: 'usersOptions',
        summary: '用户下拉选项（项目负责人选择用）',
        tags: ['系统'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'keyword', in: 'query', description: '关键字（用户名/姓名）', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => [['id' => 1, 'name' => '管理员']]])),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
        ]
    )]
    public function options(Request $request): JsonResponse
    {
        $keyword = trim((string) $request->input('keyword', ''));

        $query = User::query()->with('roles')->where('status', 1);

        if ($keyword !== '') {
            $like = '%'.$keyword.'%';
            $query->where(function ($q) use ($like): void {
                $q->where('username', 'like', $like)
                    ->orWhere('name', 'like', $like);
            });
        }

        $users = $query->orderBy('id')->limit(200)->get();

        return ApiResponse::success($users->map(fn (User $user): array => [
            'id' => (int) $user->id,
            'name' => $user->name,
            'username' => $user->username,
            'roles' => $user->getRoleNames()->all(),
        ])->all());
    }

    /**
     * PUT /users/{id}
     */
    #[OA\Put(
        path: '/api/v1/users/{id}',
        operationId: 'usersUpdate',
        summary: '编辑用户',
        tags: ['系统'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: '用户ID', schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(example: ['name' => '管理员', 'email' => 'admin@example.com', 'phone' => '13800000000', 'status' => 1, 'remark' => '', 'roles' => ['admin'], 'warehouse_ids' => [1]])),
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['id' => 1, 'username' => 'admin', 'name' => '管理员']])),
            new OA\Response(response: 422, ref: '#/components/responses/Error40001'),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
        ]
    )]
    public function update(UpdateUserRequest $request, int $id): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $user = User::query()->findOrFail($id);
        $user = $this->userService->update($user, $request->validated(), $actor);

        return ApiResponse::success(new UserResource($user), '更新成功');
    }

    /**
     * DELETE /users/{id}：软删（禁止删自己 / admin 用户）。
     */
    #[OA\Delete(
        path: '/api/v1/users/{id}',
        operationId: 'usersDestroy',
        summary: '删除用户',
        tags: ['系统'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: '用户ID', schema: new OA\Schema(type: 'integer')),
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
        $user = User::query()->findOrFail($id);
        $this->userService->delete($user, $actor);

        return ApiResponse::success(null, '删除成功');
    }

    /**
     * POST /users/{id}/reset-password
     */
    #[OA\Post(
        path: '/api/v1/users/{id}/reset-password',
        operationId: 'usersResetPassword',
        summary: '重置用户密码',
        tags: ['系统'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: '用户ID', schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(example: ['password' => 'Aa123456', 'password_confirmation' => 'Aa123456'])),
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => null])),
            new OA\Response(response: 422, ref: '#/components/responses/Error40001'),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
        ]
    )]
    public function resetPassword(ResetPasswordRequest $request, int $id): JsonResponse
    {
        $user = User::query()->findOrFail($id);
        $this->userService->resetPassword($user, (string) $request->input('password'));

        return ApiResponse::success(null, '密码已重置');
    }

    /**
     * PUT /users/{id}/warehouses：数据权限仓库同步（3.2）。
     */
    #[OA\Put(
        path: '/api/v1/users/{id}/warehouses',
        operationId: 'usersWarehouses',
        summary: '同步用户可访问仓库（数据权限）',
        tags: ['系统'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: '用户ID', schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(example: ['warehouse_ids' => [1, 2]])),
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['id' => 1, 'warehouse_ids' => [1, 2]]])),
            new OA\Response(response: 422, ref: '#/components/responses/Error40001'),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
        ]
    )]
    public function syncWarehouses(SyncUserWarehousesRequest $request, int $id): JsonResponse
    {
        $user = User::query()->findOrFail($id);
        $warehouseIds = $this->userService->syncWarehouses($user, $request->intList('warehouse_ids'));

        return ApiResponse::success(['warehouse_ids' => $warehouseIds], '数据权限已更新');
    }
}
