<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Outbound\OutboundApproveRequest;
use App\Http\Requests\Outbound\OutboundBomLinesRequest;
use App\Http\Requests\Outbound\OutboundConfirmRequest;
use App\Http\Requests\Outbound\OutboundIndexRequest;
use App\Http\Requests\Outbound\OutboundRejectRequest;
use App\Http\Requests\Outbound\OutboundStoreRequest;
use App\Http\Requests\Outbound\OutboundUpdateRequest;
use App\Http\Resources\OutboundOrderBomLineResource;
use App\Http\Resources\OutboundOrderResource;
use App\Models\OutboundOrder;
use App\Models\User;
use App\Services\OutboundOrderService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use OpenApi\Attributes as OA;

/**
 * 领料出库单接口（A 组）：DRAFT → SUBMITTED → APPROVED → CONFIRMED（§7.3 单级审批）。
 */
class OutboundOrderController extends Controller
{
    public function __construct(private readonly OutboundOrderService $service) {}

    /**
     * GET /outbound-orders
     */
    #[OA\Get(
        path: '/api/v1/outbound-orders',
        operationId: 'outboundOrdersIndex',
        summary: '分页查询领料出库单列表',
        tags: ['出库'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'page', in: 'query', description: '页码', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'size', in: 'query', description: '每页条数（≤200）', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'keyword', in: 'query', description: '关键字（编码/名称/单号）', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'warehouse_id', in: 'query', description: '仓库ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'status', in: 'query', description: '状态（DRAFT/SUBMITTED/APPROVED/CONFIRMED/CANCELLED）', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'project_id', in: 'query', description: '项目ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'applicant_id', in: 'query', description: '申请人ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'pending_me', in: 'query', description: '待我审批（true/false）', schema: new OA\Schema(type: 'boolean')),
            new OA\Parameter(name: 'start_date', in: 'query', description: '开始日期（YYYY-MM-DD）', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'end_date', in: 'query', description: '结束日期（YYYY-MM-DD）', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['list' => [['id' => 1, 'order_no' => 'OB20261130001', 'status' => 'SUBMITTED', 'project_id' => 1, 'warehouse_id' => 1]], 'total' => 1, 'page' => 1, 'size' => 20]])),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
        ]
    )]
    public function index(OutboundIndexRequest $request): JsonResponse
    {
        $paginator = $this->service->paginate($request, $this->user($request))
            ->through(fn (OutboundOrder $order) => new OutboundOrderResource($order));

        return ApiResponse::paginated($paginator);
    }

    /**
     * GET /outbound-orders/bom-lines：BOM 需求 / 已领 / 已退 / 剩余可领（前端领料页数据源）。
     */
    #[OA\Get(
        path: '/api/v1/outbound-orders/bom-lines',
        operationId: 'outboundOrdersBomLines',
        summary: '按项目 BOM 生成领料建议行',
        tags: ['出库'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'project_id', in: 'query', required: true, description: '项目ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'bom_version_id', in: 'query', description: 'BOM版本ID（默认生效版）', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => [['material_id' => 1, 'material_name' => '断路器', 'bom_qty' => '10.000', 'issued_qty' => '4.000', 'suggest_qty' => '6.000']]])),
            new OA\Response(response: 422, ref: '#/components/responses/Error40001'),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
        ]
    )]
    public function bomLines(OutboundBomLinesRequest $request): JsonResponse
    {
        $bomVersionId = $request->filled('bom_version_id') ? (int) $request->input('bom_version_id') : null;
        $lines = $this->service->bomLines((int) $request->input('project_id'), $bomVersionId);

        return ApiResponse::success(OutboundOrderBomLineResource::collection(new Collection($lines)));
    }

    /**
     * POST /outbound-orders
     */
    #[OA\Post(
        path: '/api/v1/outbound-orders',
        operationId: 'outboundOrdersStore',
        summary: '创建领料单（草稿）',
        tags: ['出库'],
        security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(example: ['project_id' => 1, 'warehouse_id' => 1, 'bom_version_id' => 1, 'remark' => '', 'items' => [['material_id' => 1, 'apply_qty' => '5.000']]])),
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['id' => 1, 'order_no' => 'OB20261130001', 'status' => 'DRAFT']])),
            new OA\Response(response: 422, ref: '#/components/responses/Error40001'),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40301'),
        ]
    )]
    public function store(OutboundStoreRequest $request): JsonResponse
    {
        $order = $this->service->store($request->validated(), $this->user($request));

        return ApiResponse::success(new OutboundOrderResource($order), '领料单创建成功');
    }

    /**
     * GET /outbound-orders/{id}
     */
    #[OA\Get(
        path: '/api/v1/outbound-orders/{id}',
        operationId: 'outboundOrdersShow',
        summary: '查询领料单详情（含明细）',
        tags: ['出库'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: '领料单ID', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['id' => 1, 'order_no' => 'OB20261130001', 'status' => 'DRAFT', 'items' => [['material_id' => 1, 'apply_qty' => '5.000']]]])),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
        ]
    )]
    public function show(Request $request, int $id): JsonResponse
    {
        $order = $this->service->find($id, $this->user($request));

        return ApiResponse::success(new OutboundOrderResource($order));
    }

    /**
     * PUT /outbound-orders/{id}
     */
    #[OA\Put(
        path: '/api/v1/outbound-orders/{id}',
        operationId: 'outboundOrdersUpdate',
        summary: '编辑草稿领料单',
        tags: ['出库'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: '领料单ID', schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(example: ['warehouse_id' => 1, 'remark' => '', 'items' => [['material_id' => 1, 'apply_qty' => '5.000']]])),
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['id' => 1, 'order_no' => 'OB20261130001', 'status' => 'DRAFT']])),
            new OA\Response(response: 422, ref: '#/components/responses/Error40001'),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40301'),
            new OA\Response(response: 409, ref: '#/components/responses/Error40900'),
        ]
    )]
    public function update(OutboundUpdateRequest $request, int $id): JsonResponse
    {
        $order = $this->service->update($id, $request->validated(), $this->user($request));

        return ApiResponse::success(new OutboundOrderResource($order), '领料单已更新');
    }

    /**
     * POST /outbound-orders/{id}/submit
     */
    #[OA\Post(
        path: '/api/v1/outbound-orders/{id}/submit',
        operationId: 'outboundOrdersSubmit',
        summary: '提交领料单进入审批',
        tags: ['出库'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: '领料单ID', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['id' => 1, 'status' => 'SUBMITTED']])),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
            new OA\Response(response: 409, ref: '#/components/responses/Error40900'),
        ]
    )]
    public function submit(Request $request, int $id): JsonResponse
    {
        $order = $this->service->submit($id, $this->user($request));

        return ApiResponse::success(new OutboundOrderResource($order), '领料单已提交审批');
    }

    /**
     * POST /outbound-orders/{id}/approve：存在超领行需 allow_exceed=true 放行。
     */
    #[OA\Post(
        path: '/api/v1/outbound-orders/{id}/approve',
        operationId: 'outboundOrdersApprove',
        summary: '审批通过领料单（超 BOM 需 allow_exceed 放行）',
        tags: ['出库'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: '领料单ID', schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(required: false, content: new OA\JsonContent(example: ['allow_exceed' => false, 'remark' => ''])),
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['id' => 1, 'status' => 'APPROVED']])),
            new OA\Response(response: 422, ref: '#/components/responses/Error40001'),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
            new OA\Response(response: 409, ref: '#/components/responses/Error40900'),
        ]
    )]
    public function approve(OutboundApproveRequest $request, int $id): JsonResponse
    {
        $remark = $request->filled('remark') ? (string) $request->input('remark') : null;
        $order = $this->service->approve($id, $this->user($request), $request->boolean('allow_exceed'), $remark);

        return ApiResponse::success(new OutboundOrderResource($order), '领料单已审批');
    }

    /**
     * POST /outbound-orders/{id}/reject：SUBMITTED → DRAFT。
     */
    #[OA\Post(
        path: '/api/v1/outbound-orders/{id}/reject',
        operationId: 'outboundOrdersReject',
        summary: '驳回领料单（回到草稿）',
        tags: ['出库'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: '领料单ID', schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(required: false, content: new OA\JsonContent(example: ['remark' => '用量有误'])),
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['id' => 1, 'status' => 'DRAFT']])),
            new OA\Response(response: 422, ref: '#/components/responses/Error40001'),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
            new OA\Response(response: 409, ref: '#/components/responses/Error40900'),
        ]
    )]
    public function reject(OutboundRejectRequest $request, int $id): JsonResponse
    {
        $remark = $request->filled('remark') ? (string) $request->input('remark') : null;
        $order = $this->service->reject($id, $this->user($request), $remark);

        return ApiResponse::success(new OutboundOrderResource($order), '领料单已驳回');
    }

    /**
     * POST /outbound-orders/{id}/confirm：逐行 decrease(OUT) + 消耗汇总 Job；重复确认 40900。
     */
    #[OA\Post(
        path: '/api/v1/outbound-orders/{id}/confirm',
        operationId: 'outboundOrdersConfirm',
        summary: '确认出库（扣减库存并生成流水）',
        tags: ['出库'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: '领料单ID', schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(required: false, content: new OA\JsonContent(example: ['items' => [['id' => 1, 'actual_qty' => '5.000']], 'remark' => ''])),
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['id' => 1, 'status' => 'CONFIRMED']])),
            new OA\Response(response: 422, ref: '#/components/responses/Error40001'),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
            new OA\Response(response: 409, ref: '#/components/responses/Error40900'),
        ]
    )]
    public function confirm(OutboundConfirmRequest $request, int $id): JsonResponse
    {
        $order = $this->service->confirm($id, $this->user($request), $request->actualQtys());

        return ApiResponse::success(new OutboundOrderResource($order), '领料单已确认出库');
    }

    /**
     * POST /outbound-orders/{id}/cancel
     */
    #[OA\Post(
        path: '/api/v1/outbound-orders/{id}/cancel',
        operationId: 'outboundOrdersCancel',
        summary: '作废领料单',
        tags: ['出库'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: '领料单ID', schema: new OA\Schema(type: 'integer')),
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

        return ApiResponse::success(new OutboundOrderResource($order), '领料单已取消');
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
