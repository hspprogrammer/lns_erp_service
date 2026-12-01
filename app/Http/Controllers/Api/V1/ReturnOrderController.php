<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\ReturnOrder\ReturnOrderIndexRequest;
use App\Http\Requests\ReturnOrder\ReturnOrderStoreRequest;
use App\Http\Requests\ReturnOrder\ReturnOrderUpdateRequest;
use App\Http\Resources\ReturnOrderResource;
use App\Models\ReturnOrder;
use App\Models\User;
use App\Services\ReturnOrderService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

/**
 * 项目退库单接口（A 组）：DRAFT → CONFIRMED | CANCELLED（§7.3）。
 */
class ReturnOrderController extends Controller
{
    public function __construct(private readonly ReturnOrderService $service) {}

    /**
     * GET /return-orders
     */
    #[OA\Get(
        path: '/api/v1/return-orders',
        operationId: 'returnOrdersIndex',
        summary: '分页查询退库单列表',
        tags: ['退库'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'page', in: 'query', description: '页码', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'size', in: 'query', description: '每页条数（≤200）', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'keyword', in: 'query', description: '关键字（编码/名称/单号）', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'warehouse_id', in: 'query', description: '仓库ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'status', in: 'query', description: '状态（DRAFT/CONFIRMED/CANCELLED）', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'project_id', in: 'query', description: '项目ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'outbound_order_id', in: 'query', description: '关联领料单ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'start_date', in: 'query', description: '开始日期（YYYY-MM-DD）', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'end_date', in: 'query', description: '结束日期（YYYY-MM-DD）', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['list' => [['id' => 1, 'order_no' => 'RT20261130001', 'status' => 'DRAFT', 'project_id' => 1, 'warehouse_id' => 1]], 'total' => 1, 'page' => 1, 'size' => 20]])),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
        ]
    )]
    public function index(ReturnOrderIndexRequest $request): JsonResponse
    {
        $paginator = $this->service->paginate($request, $this->user($request))
            ->through(fn (ReturnOrder $order) => new ReturnOrderResource($order));

        return ApiResponse::paginated($paginator);
    }

    /**
     * POST /return-orders
     */
    #[OA\Post(
        path: '/api/v1/return-orders',
        operationId: 'returnOrdersStore',
        summary: '创建退库单（草稿，良品入库+报废）',
        tags: ['退库'],
        security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(example: ['project_id' => 1, 'warehouse_id' => 1, 'outbound_order_id' => 1, 'remark' => '', 'items' => [['material_id' => 1, 'good_qty' => '4.000', 'scrap_qty' => '1.000']]])),
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['id' => 1, 'order_no' => 'RT20261130001', 'status' => 'DRAFT']])),
            new OA\Response(response: 422, ref: '#/components/responses/Error40001'),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40301'),
        ]
    )]
    public function store(ReturnOrderStoreRequest $request): JsonResponse
    {
        $order = $this->service->store($request->validated(), $this->user($request));

        return ApiResponse::success(new ReturnOrderResource($order), '退库单创建成功');
    }

    /**
     * GET /return-orders/{id}
     */
    #[OA\Get(
        path: '/api/v1/return-orders/{id}',
        operationId: 'returnOrdersShow',
        summary: '查询退库单详情（含明细）',
        tags: ['退库'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: '退库单ID', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['id' => 1, 'order_no' => 'RT20261130001', 'status' => 'DRAFT', 'items' => [['material_id' => 1, 'good_qty' => '4.000', 'scrap_qty' => '1.000']]]])),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
        ]
    )]
    public function show(Request $request, int $id): JsonResponse
    {
        $order = $this->service->find($id, $this->user($request));

        return ApiResponse::success(new ReturnOrderResource($order));
    }

    /**
     * PUT /return-orders/{id}
     */
    #[OA\Put(
        path: '/api/v1/return-orders/{id}',
        operationId: 'returnOrdersUpdate',
        summary: '编辑草稿退库单',
        tags: ['退库'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: '退库单ID', schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(example: ['warehouse_id' => 1, 'outbound_order_id' => 1, 'remark' => '', 'items' => [['material_id' => 1, 'good_qty' => '4.000', 'scrap_qty' => '1.000']]])),
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['id' => 1, 'order_no' => 'RT20261130001', 'status' => 'DRAFT']])),
            new OA\Response(response: 422, ref: '#/components/responses/Error40001'),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40301'),
            new OA\Response(response: 409, ref: '#/components/responses/Error40900'),
        ]
    )]
    public function update(ReturnOrderUpdateRequest $request, int $id): JsonResponse
    {
        $order = $this->service->update($id, $request->validated(), $this->user($request));

        return ApiResponse::success(new ReturnOrderResource($order), '退库单已更新');
    }

    /**
     * POST /return-orders/{id}/confirm：良品 RETURN 入库 + 报废 SCRAP 流水；重复确认 40900。
     */
    #[OA\Post(
        path: '/api/v1/return-orders/{id}/confirm',
        operationId: 'returnOrdersConfirm',
        summary: '确认退库（良品入库+报废，回填流水）',
        tags: ['退库'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: '退库单ID', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['id' => 1, 'status' => 'CONFIRMED']])),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
            new OA\Response(response: 409, ref: '#/components/responses/Error40900'),
        ]
    )]
    public function confirm(Request $request, int $id): JsonResponse
    {
        $order = $this->service->confirm($id, $this->user($request));

        return ApiResponse::success(new ReturnOrderResource($order), '退库单已确认');
    }

    /**
     * POST /return-orders/{id}/cancel
     */
    #[OA\Post(
        path: '/api/v1/return-orders/{id}/cancel',
        operationId: 'returnOrdersCancel',
        summary: '作废退库单',
        tags: ['退库'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: '退库单ID', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['id' => 1, 'status' => 'CANCELLED']])),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
            new OA\Response(response: 409, ref: '#/components/responses/Error40900'),
        ]
    )]
    public function cancel(Request $request, int $id): JsonResponse
    {
        $remark = $request->filled('remark') ? (string) $request->input('remark') : null;
        $order = $this->service->cancel($id, $this->user($request), $remark);

        return ApiResponse::success(new ReturnOrderResource($order), '退库单已取消');
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
