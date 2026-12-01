<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\ErrorCode;
use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Purchase\IndexPurchaseOrderRequest;
use App\Http\Requests\Purchase\ReceivePurchaseOrderRequest;
use App\Http\Requests\Purchase\StorePurchaseOrderRequest;
use App\Http\Requests\Purchase\UpdatePurchaseOrderRequest;
use App\Http\Resources\PurchaseOrderResource;
use App\Models\User;
use App\Services\PurchaseService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

/**
 * 采购单接口（《开发要求》4.4 / 5.4，docs/CONVENTIONS.md 7.2 跨模块契约）。
 */
class PurchaseOrderController extends Controller
{
    public function __construct(private readonly PurchaseService $service) {}

    /**
     * GET /api/v1/purchase-orders
     */
    #[OA\Get(
        path: '/api/v1/purchase-orders',
        operationId: 'purchaseOrdersIndex',
        summary: '分页查询采购单列表',
        tags: ['采购'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'keyword', in: 'query', description: '关键字（编码/名称/单号）', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'status', in: 'query', description: '状态（DRAFT/ORDERED/PARTIAL/RECEIVED/CANCELLED）', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'supplier_id', in: 'query', description: '供应商ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'project_id', in: 'query', description: '项目ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'start_date', in: 'query', description: '开始日期（YYYY-MM-DD）', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'end_date', in: 'query', description: '结束日期（YYYY-MM-DD）', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'page', in: 'query', description: '页码', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'size', in: 'query', description: '每页条数（≤200）', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['list' => [['id' => 1, 'order_no' => 'PO20261130001', 'status' => 'ORDERED', 'supplier_id' => 1]], 'total' => 1, 'page' => 1, 'size' => 20]])),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
        ]
    )]
    public function index(IndexPurchaseOrderRequest $request): JsonResponse
    {
        ['page' => $page, 'size' => $size] = $request->pagination();

        $paginator = $this->service->paginate($request->filters(), $page, $size);
        $paginator->setCollection(collect(PurchaseOrderResource::collection($paginator->getCollection())->resolve($request)));

        return ApiResponse::paginated($paginator);
    }

    /**
     * POST /api/v1/purchase-orders
     */
    #[OA\Post(
        path: '/api/v1/purchase-orders',
        operationId: 'purchaseOrdersStore',
        summary: '创建采购单',
        tags: ['采购'],
        security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(example: ['supplier_id' => 1, 'project_id' => 1, 'status' => 'ORDERED', 'ordered_at' => '2026-11-30', 'expected_at' => '2026-12-10', 'remark' => '', 'items' => [['material_id' => 1, 'qty' => '100.000', 'unit_price' => '99.50', 'source' => 'PURCHASE']]])),
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['id' => 1, 'order_no' => 'PO20261130001', 'status' => 'ORDERED']])),
            new OA\Response(response: 422, ref: '#/components/responses/Error40001'),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
        ]
    )]
    public function store(StorePurchaseOrderRequest $request): JsonResponse
    {
        $order = $this->service->create($request->validated(), $this->user($request));

        return ApiResponse::success(PurchaseOrderResource::make($order), '创建成功');
    }

    /**
     * GET /api/v1/purchase-orders/{id}
     */
    #[OA\Get(
        path: '/api/v1/purchase-orders/{id}',
        operationId: 'purchaseOrdersShow',
        summary: '查询采购单详情（含明细与到货进度）',
        tags: ['采购'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: '采购单ID', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['id' => 1, 'order_no' => 'PO20261130001', 'status' => 'PARTIAL', 'items' => [['id' => 1, 'material_id' => 1, 'qty' => '100.000', 'received_qty' => '50.000']]]])),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
        ]
    )]
    public function show(string $id): JsonResponse
    {
        return ApiResponse::success(PurchaseOrderResource::make($this->service->find($id)));
    }

    /**
     * PUT /api/v1/purchase-orders/{id}（仅 DRAFT 可改，可顺带下单 ORDERED）
     */
    #[OA\Put(
        path: '/api/v1/purchase-orders/{id}',
        operationId: 'purchaseOrdersUpdate',
        summary: '编辑采购单（DRAFT 可改明细，ORDERED 仅补字段）',
        tags: ['采购'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: '采购单ID', schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(example: ['supplier_id' => 1, 'project_id' => 1, 'status' => 'ORDERED', 'ordered_at' => '2026-11-30', 'expected_at' => '2026-12-10', 'remark' => '', 'items' => [['material_id' => 1, 'qty' => '100.000', 'unit_price' => '99.50']]])),
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['id' => 1, 'order_no' => 'PO20261130001', 'status' => 'ORDERED']])),
            new OA\Response(response: 422, ref: '#/components/responses/Error40001'),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
            new OA\Response(response: 409, ref: '#/components/responses/Error40900'),
        ]
    )]
    public function update(UpdatePurchaseOrderRequest $request, string $id): JsonResponse
    {
        $order = $this->service->update($this->service->find($id), $request->validated());

        return ApiResponse::success(PurchaseOrderResource::make($order), '更新成功');
    }

    /**
     * POST /api/v1/purchase-orders/{id}/receive
     *
     * mode=WAREHOUSE：调 A 组契约生成已确认入库单并增库存；
     * mode=DIRECT   ：recordDirectOut + UpdateProjectConsumption(direct)，不动 inventory。
     */
    #[OA\Post(
        path: '/api/v1/purchase-orders/{id}/receive',
        operationId: 'purchaseOrdersReceive',
        summary: '到货登记（WAREHOUSE 入库 / DIRECT 直发项目）',
        tags: ['采购'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: '采购单ID', schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(example: ['mode' => 'WAREHOUSE', 'warehouse_id' => 1, 'project_id' => null, 'remark' => '', 'items' => [['purchase_order_item_id' => 1, 'qty' => '50.000', 'unit_price' => '99.50']]])),
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['id' => 1, 'status' => 'PARTIAL']])),
            new OA\Response(response: 422, ref: '#/components/responses/Error40001'),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
            new OA\Response(response: 409, ref: '#/components/responses/Error40900'),
        ]
    )]
    public function receive(ReceivePurchaseOrderRequest $request, string $id): JsonResponse
    {
        $result = $this->service->receive($this->service->find($id), $request->validated(), $this->user($request));

        $order = $result['purchase_order'] ?? null;
        $result['purchase_order'] = $order === null ? null : PurchaseOrderResource::make($order);

        return ApiResponse::success($result, '到货登记成功');
    }

    /**
     * POST /api/v1/purchase-orders/{id}/cancel
     */
    #[OA\Post(
        path: '/api/v1/purchase-orders/{id}/cancel',
        operationId: 'purchaseOrdersCancel',
        summary: '作废采购单',
        tags: ['采购'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: '采购单ID', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['id' => 1, 'status' => 'CANCELLED']])),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
            new OA\Response(response: 409, ref: '#/components/responses/Error40900'),
        ]
    )]
    public function cancel(Request $request, string $id): JsonResponse
    {
        $remark = $request->input('remark');

        $order = $this->service->cancel($this->service->find($id), is_string($remark) ? $remark : null);

        return ApiResponse::success(PurchaseOrderResource::make($order), '已取消');
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        if (! $user instanceof User) {
            throw new BusinessException(ErrorCode::UNAUTHENTICATED->defaultMessage(), ErrorCode::UNAUTHENTICATED);
        }

        return $user;
    }
}
