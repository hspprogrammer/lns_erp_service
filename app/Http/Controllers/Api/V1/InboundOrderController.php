<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Inbound\InboundIndexRequest;
use App\Http\Requests\Inbound\InboundStoreRequest;
use App\Http\Requests\Inbound\InboundUpdateRequest;
use App\Http\Resources\InboundOrderResource;
use App\Models\InboundOrder;
use App\Models\User;
use App\Services\InboundOrderService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

/**
 * 入库单接口（A 组）：DRAFT → CONFIRMED | CANCELLED（§7.3）。
 */
class InboundOrderController extends Controller
{
    public function __construct(private readonly InboundOrderService $service) {}

    /**
     * GET /inbound-orders
     */
    #[OA\Get(
        path: '/api/v1/inbound-orders',
        operationId: 'inboundOrdersIndex',
        summary: '分页查询入库单列表',
        tags: ['入库'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'page', in: 'query', description: '页码', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'size', in: 'query', description: '每页条数（≤200）', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'keyword', in: 'query', description: '关键字（编码/名称/单号）', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'warehouse_id', in: 'query', description: '仓库ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'status', in: 'query', description: '状态（DRAFT/CONFIRMED/CANCELLED）', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'type', in: 'query', description: '类型（PURCHASE/RETURN_IN/ADJUST_IN）', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'supplier_id', in: 'query', description: '供应商ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'project_id', in: 'query', description: '项目ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'start_date', in: 'query', description: '开始日期（YYYY-MM-DD）', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'end_date', in: 'query', description: '结束日期（YYYY-MM-DD）', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['list' => [['id' => 1, 'order_no' => 'IB20261130001', 'type' => 'PURCHASE', 'status' => 'DRAFT', 'warehouse_id' => 1, 'supplier_id' => 1]], 'total' => 1, 'page' => 1, 'size' => 20]])),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
        ]
    )]
    public function index(InboundIndexRequest $request): JsonResponse
    {
        $paginator = $this->service->paginate($request, $this->user($request))
            ->through(fn (InboundOrder $order) => new InboundOrderResource($order));

        return ApiResponse::paginated($paginator);
    }

    /**
     * POST /inbound-orders
     */
    #[OA\Post(
        path: '/api/v1/inbound-orders',
        operationId: 'inboundOrdersStore',
        summary: '创建入库单（草稿）',
        tags: ['入库'],
        security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(example: ['type' => 'PURCHASE', 'warehouse_id' => 1, 'supplier_id' => 1, 'project_id' => null, 'remark' => '', 'items' => [['material_id' => 1, 'qty' => '10.000', 'unit_price' => '99.50', 'remark' => '']]])),
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['id' => 1, 'order_no' => 'IB20261130001', 'status' => 'DRAFT']])),
            new OA\Response(response: 422, ref: '#/components/responses/Error40001'),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40301'),
        ]
    )]
    public function store(InboundStoreRequest $request): JsonResponse
    {
        $order = $this->service->store($request->validated(), $this->user($request));

        return ApiResponse::success(new InboundOrderResource($order), '入库单创建成功');
    }

    /**
     * GET /inbound-orders/{id}
     */
    #[OA\Get(
        path: '/api/v1/inbound-orders/{id}',
        operationId: 'inboundOrdersShow',
        summary: '查询入库单详情（含明细）',
        tags: ['入库'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: '入库单ID', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['id' => 1, 'order_no' => 'IB20261130001', 'type' => 'PURCHASE', 'status' => 'DRAFT', 'items' => [['material_id' => 1, 'qty' => '10.000', 'unit_price' => '99.50']]]])),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
        ]
    )]
    public function show(Request $request, int $id): JsonResponse
    {
        $order = $this->service->find($id, $this->user($request));

        return ApiResponse::success(new InboundOrderResource($order));
    }

    /**
     * PUT /inbound-orders/{id}
     */
    #[OA\Put(
        path: '/api/v1/inbound-orders/{id}',
        operationId: 'inboundOrdersUpdate',
        summary: '编辑草稿入库单',
        tags: ['入库'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: '入库单ID', schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(example: ['warehouse_id' => 1, 'supplier_id' => 1, 'project_id' => null, 'remark' => '', 'items' => [['material_id' => 1, 'qty' => '10.000', 'unit_price' => '99.50']]])),
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['id' => 1, 'order_no' => 'IB20261130001', 'status' => 'DRAFT']])),
            new OA\Response(response: 422, ref: '#/components/responses/Error40001'),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40301'),
            new OA\Response(response: 409, ref: '#/components/responses/Error40900'),
        ]
    )]
    public function update(InboundUpdateRequest $request, int $id): JsonResponse
    {
        $order = $this->service->update($id, $request->validated(), $this->user($request));

        return ApiResponse::success(new InboundOrderResource($order), '入库单已更新');
    }

    /**
     * POST /inbound-orders/{id}/confirm：确认入库（库存双写；重复确认 40900）。
     */
    #[OA\Post(
        path: '/api/v1/inbound-orders/{id}/confirm',
        operationId: 'inboundOrdersConfirm',
        summary: '确认入库（写库存与流水）',
        tags: ['入库'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: '入库单ID', schema: new OA\Schema(type: 'integer')),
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

        return ApiResponse::success(new InboundOrderResource($order), '入库单已确认');
    }

    /**
     * POST /inbound-orders/{id}/cancel
     */
    #[OA\Post(
        path: '/api/v1/inbound-orders/{id}/cancel',
        operationId: 'inboundOrdersCancel',
        summary: '作废入库单',
        tags: ['入库'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: '入库单ID', schema: new OA\Schema(type: 'integer')),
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

        return ApiResponse::success(new InboundOrderResource($order), '入库单已作废');
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
