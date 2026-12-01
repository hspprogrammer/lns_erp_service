<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\ErrorCode;
use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Warehouse\ListWarehouseRequest;
use App\Http\Requests\Warehouse\StoreWarehouseRequest;
use App\Http\Requests\Warehouse\UpdateWarehouseRequest;
use App\Http\Resources\WarehouseResource;
use App\Models\InboundOrder;
use App\Models\Inventory;
use App\Models\OutboundOrder;
use App\Models\ReturnOrder;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

/**
 * 仓库接口（《开发要求》4.1 / 3.2，B 组）。
 *
 * 数据权限：列表按 accessibleWarehouseIds() 过滤（admin 全量）；
 * 单仓操作先 assertCanAccessWarehouse（越权 40301，路由 {id} 参数中间件看不到，这里兜底）。
 */
class WarehouseController extends Controller
{
    /**
     * GET /warehouses
     */
    #[OA\Get(
        path: '/api/v1/warehouses',
        operationId: 'warehousesIndex',
        summary: '分页查询仓库列表（按数据权限过滤）',
        tags: ['仓库'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'page', in: 'query', description: '页码', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'size', in: 'query', description: '每页条数（≤200）', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'keyword', in: 'query', description: '关键字（编码/名称/单号）', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'type', in: 'query', description: '类型（RAW/SEMI/FINISHED）', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'status', in: 'query', description: '状态（0停用/1启用）', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['list' => [['id' => 1, 'code' => 'WH01', 'name' => '原料仓', 'type' => 'RAW', 'status' => 1]], 'total' => 1, 'page' => 1, 'size' => 20]])),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
        ]
    )]
    public function index(ListWarehouseRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $filters = $request->filters();

        $query = Warehouse::query()
            ->ofIds($user->accessibleWarehouseIds())
            ->keyword($filters['keyword'])
            ->ofType($filters['type']);

        if ($filters['status'] !== null && $filters['status'] !== '') {
            $query->where('warehouse.status', (int) $filters['status']);
        }

        $paginator = $query->orderBy('warehouse.code')->paginate($filters['size'], ['*'], 'page', $filters['page']);
        $paginator->through(fn (Warehouse $warehouse): array => (new WarehouseResource($warehouse))->toArray($request));

        return ApiResponse::paginated($paginator);
    }

    /**
     * GET /warehouses/options：全量启用仓库（不受数据权限过滤），仅用于管理员
     * 给他人配置数据权限；权限（user.update）由路由中间件控制。
     * 注意：路由必须注册在 warehouses/{id} 之前，否则 options 会被当作 {id}。
     */
    #[OA\Get(
        path: '/api/v1/warehouses/options',
        operationId: 'warehousesOptions',
        summary: '全量启用仓库选项（管理员配置数据权限用）',
        tags: ['仓库'],
        security: [['bearerAuth' => []]],
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => [['id' => 1, 'name' => '原料仓']]])),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
        ]
    )]
    public function options(): JsonResponse
    {
        $warehouses = Warehouse::query()->enabled()->orderBy('code')->get();

        return ApiResponse::success($warehouses->map(fn (Warehouse $warehouse): array => [
            'id' => (int) $warehouse->id,
            'code' => $warehouse->code,
            'name' => $warehouse->name,
            'type' => $warehouse->type->value,
        ])->all());
    }

    /**
     * GET /warehouses/{id}
     */
    #[OA\Get(
        path: '/api/v1/warehouses/{id}',
        operationId: 'warehousesShow',
        summary: '查询仓库详情',
        tags: ['仓库'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: '仓库ID', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['id' => 1, 'code' => 'WH01', 'name' => '原料仓', 'type' => 'RAW', 'status' => 1]])),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
        ]
    )]
    public function show(Request $request, int $id): JsonResponse
    {
        $warehouse = $this->accessibleOrFail($request, $id);

        return ApiResponse::success(new WarehouseResource($warehouse));
    }

    /**
     * POST /warehouses：创建人自动获得该仓库数据权限（admin 天然全量）。
     */
    #[OA\Post(
        path: '/api/v1/warehouses',
        operationId: 'warehousesStore',
        summary: '新增仓库',
        tags: ['仓库'],
        security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(example: ['code' => 'WH01', 'name' => '原料仓', 'type' => 'RAW', 'status' => 1, 'remark' => ''])),
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['id' => 1, 'code' => 'WH01', 'name' => '原料仓', 'type' => 'RAW', 'status' => 1]])),
            new OA\Response(response: 422, ref: '#/components/responses/Error40001'),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
        ]
    )]
    public function store(StoreWarehouseRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $data = $request->validated();
        $data['status'] = (int) ($data['status'] ?? 1);
        $warehouse = Warehouse::query()->create($data);

        if (! $user->isAdmin()) {
            $user->warehouses()->syncWithoutDetaching([(int) $warehouse->id]);
        }

        return ApiResponse::success(new WarehouseResource($warehouse), '创建成功');
    }

    /**
     * PUT /warehouses/{id}
     */
    #[OA\Put(
        path: '/api/v1/warehouses/{id}',
        operationId: 'warehousesUpdate',
        summary: '编辑仓库',
        tags: ['仓库'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: '仓库ID', schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(example: ['code' => 'WH01', 'name' => '原料仓', 'type' => 'RAW', 'status' => 1, 'remark' => ''])),
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['id' => 1, 'code' => 'WH01', 'name' => '原料仓', 'type' => 'RAW', 'status' => 1]])),
            new OA\Response(response: 422, ref: '#/components/responses/Error40001'),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40301'),
        ]
    )]
    public function update(UpdateWarehouseRequest $request, int $id): JsonResponse
    {
        $warehouse = $this->accessibleOrFail($request, $id);
        $data = $request->validated();
        // null 视为未修改，避免把 NOT NULL 列写成 null
        if (array_key_exists('status', $data) && $data['status'] === null) {
            unset($data['status']);
        }
        $warehouse->fill($data)->save();

        return ApiResponse::success(new WarehouseResource($warehouse->refresh()), '更新成功');
    }

    /**
     * DELETE /warehouses/{id}：软删；有库存或单据引用时 40900 拒绝（提示改用停用）。
     */
    #[OA\Delete(
        path: '/api/v1/warehouses/{id}',
        operationId: 'warehousesDestroy',
        summary: '删除仓库',
        tags: ['仓库'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: '仓库ID', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => null])),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40301'),
            new OA\Response(response: 409, ref: '#/components/responses/Error40900'),
        ]
    )]
    public function destroy(Request $request, int $id): JsonResponse
    {
        $warehouse = $this->accessibleOrFail($request, $id);

        $references = [
            '库存记录' => Inventory::query()->ofWarehouse((int) $warehouse->id)->exists(),
            '入库单' => InboundOrder::query()->ofWarehouses([(int) $warehouse->id])->exists(),
            '领料单' => OutboundOrder::query()->ofWarehouses([(int) $warehouse->id])->exists(),
            '退库单' => ReturnOrder::query()->ofWarehouses([(int) $warehouse->id])->exists(),
        ];

        $referenced = array_keys(array_filter($references));

        if ($referenced !== []) {
            throw new BusinessException(
                sprintf('仓库[%s]已存在%s，不能删除；如不再使用请停用', $warehouse->code, implode('、', $referenced)),
                ErrorCode::BUSINESS_CONFLICT,
            );
        }

        $warehouse->users()->detach();
        $warehouse->delete();

        return ApiResponse::success(null, '删除成功');
    }

    /**
     * 数据权限校验 + 取仓库（不存在 40400，越权 40301）。
     *
     * 顺序必须是「先查存在、再判越权」：反过来会让不存在的 id 一律落到 40301
     * （不存在的仓库不在 accessibleWarehouseIds 里），前端拿不到 40400 语义。
     */
    private function accessibleOrFail(Request $request, int $id): Warehouse
    {
        /** @var User $user */
        $user = $request->user();
        $warehouse = Warehouse::query()->findOrFail($id);
        $user->assertCanAccessWarehouse((int) $warehouse->id);

        return $warehouse;
    }
}
