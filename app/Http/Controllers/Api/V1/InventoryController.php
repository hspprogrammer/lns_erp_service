<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Inventory\InventoryAdjustRequest;
use App\Http\Requests\Inventory\InventoryIndexRequest;
use App\Http\Requests\Inventory\InventoryLowStockRequest;
use App\Http\Requests\Inventory\InventoryTxnIndexRequest;
use App\Http\Resources\InventoryResource;
use App\Http\Resources\InventoryTxnResource;
use App\Models\Inventory;
use App\Models\InventoryTxn;
use App\Models\User;
use App\Services\InventoryQueryService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

/**
 * 库存接口（A 组，routes/api.php「库存」段）：只做校验 + 调 Service + Resource 出参。
 */
class InventoryController extends Controller
{
    public function __construct(private readonly InventoryQueryService $service) {}

    /**
     * GET /inventory：分页 + 关键字 + 仓库 + 物料 + has_stock/low_stock + 时间范围。
     */
    #[OA\Get(
        path: '/api/v1/inventory',
        operationId: 'inventoryIndex',
        summary: '分页查询库存列表',
        tags: ['库存'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'page', in: 'query', description: '页码', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'size', in: 'query', description: '每页条数（≤200）', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'keyword', in: 'query', description: '关键字（物料编码/名称）', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'warehouse_id', in: 'query', description: '仓库ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'material_id', in: 'query', description: '物料ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'has_stock', in: 'query', description: '仅看有库存（true/false）', schema: new OA\Schema(type: 'boolean')),
            new OA\Parameter(name: 'low_stock', in: 'query', description: '仅看低库存（true/false）', schema: new OA\Schema(type: 'boolean')),
            new OA\Parameter(name: 'start_date', in: 'query', description: '开始日期（YYYY-MM-DD）', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'end_date', in: 'query', description: '结束日期（YYYY-MM-DD）', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['list' => [['warehouse_id' => 1, 'warehouse_name' => '原料仓', 'material_id' => 1, 'material_code' => 'M001', 'material_name' => '断路器', 'unit' => '个', 'qty' => '100.000', 'safety_qty' => '10.000']], 'total' => 1, 'page' => 1, 'size' => 20]])),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
        ]
    )]
    public function index(InventoryIndexRequest $request): JsonResponse
    {
        $paginator = $this->service->paginate($request, $this->user($request))
            ->through(fn (Inventory $inventory) => new InventoryResource($inventory));

        return ApiResponse::paginated($paginator);
    }

    /**
     * GET /inventory/low-stock：qty <= material.safety_qty 且 safety_qty > 0。
     */
    #[OA\Get(
        path: '/api/v1/inventory/low-stock',
        operationId: 'inventoryLowStock',
        summary: '分页查询低库存预警列表',
        tags: ['库存'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'page', in: 'query', description: '页码', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'size', in: 'query', description: '每页条数（≤200）', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'keyword', in: 'query', description: '关键字（物料编码/名称）', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'warehouse_id', in: 'query', description: '仓库ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'material_id', in: 'query', description: '物料ID', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['list' => [['warehouse_id' => 1, 'material_id' => 1, 'material_code' => 'M001', 'material_name' => '断路器', 'qty' => '5.000', 'safety_qty' => '10.000']], 'total' => 1, 'page' => 1, 'size' => 20]])),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
        ]
    )]
    public function lowStock(InventoryLowStockRequest $request): JsonResponse
    {
        $paginator = $this->service->paginateLowStock($request, $this->user($request))
            ->through(fn (Inventory $inventory) => new InventoryResource($inventory));

        return ApiResponse::paginated($paginator);
    }

    /**
     * GET /inventory/txns：库存流水（唯一真相来源）。
     */
    #[OA\Get(
        path: '/api/v1/inventory/txns',
        operationId: 'inventoryTxns',
        summary: '分页查询库存流水',
        tags: ['库存'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'page', in: 'query', description: '页码', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'size', in: 'query', description: '每页条数（≤200）', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'keyword', in: 'query', description: '关键字（编码/名称/单号）', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'warehouse_id', in: 'query', description: '仓库ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'material_id', in: 'query', description: '物料ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'project_id', in: 'query', description: '项目ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'biz_type', in: 'query', description: '业务类型（PURCHASE_IN/OUT/RETURN/TRANSFER/ADJUST/SCRAP/DIRECT_OUT）', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'start_date', in: 'query', description: '开始日期（YYYY-MM-DD）', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'end_date', in: 'query', description: '结束日期（YYYY-MM-DD）', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['list' => [['id' => 1, 'biz_type' => 'OUT', 'qty' => '-10.000', 'warehouse_id' => 1, 'material_id' => 1, 'project_id' => 1, 'created_at' => '2026-11-30T10:00:00+08:00']], 'total' => 1, 'page' => 1, 'size' => 20]])),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
        ]
    )]
    public function txns(InventoryTxnIndexRequest $request): JsonResponse
    {
        $paginator = $this->service->paginateTxns($request, $this->user($request))
            ->through(fn (InventoryTxn $txn) => new InventoryTxnResource($txn));

        return ApiResponse::paginated($paginator);
    }

    /**
     * POST /inventory/adjust：库存调整（ADJUST，正负皆可）。
     */
    #[OA\Post(
        path: '/api/v1/inventory/adjust',
        operationId: 'inventoryAdjust',
        summary: '库存调整（盘盈为正、盘损为负）',
        tags: ['库存'],
        security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(example: ['warehouse_id' => 1, 'material_id' => 1, 'delta' => '-2.000', 'remark' => '盘损'])),
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['qty' => '98.000']])),
            new OA\Response(response: 422, ref: '#/components/responses/Error40001'),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40301'),
            new OA\Response(response: 409, ref: '#/components/responses/Error40900'),
        ]
    )]
    public function adjust(InventoryAdjustRequest $request): JsonResponse
    {
        $txn = $this->service->adjust($request, $this->user($request));

        return ApiResponse::success(new InventoryTxnResource($txn), '库存调整成功');
    }

    /**
     * GET /inventory/reconcile：对账差异清单（只读；修复走 artisan inventory:reconcile --fix）。
     */
    #[OA\Get(
        path: '/api/v1/inventory/reconcile',
        operationId: 'inventoryReconcile',
        summary: '库存对账（台账与流水核对）',
        tags: ['库存'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'warehouse_id', in: 'query', description: '仓库ID', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => []])),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
        ]
    )]
    public function reconcile(Request $request): JsonResponse
    {
        $user = $this->user($request);

        $warehouseId = $request->input('warehouse_id');
        $warehouseId = ($warehouseId === null || $warehouseId === '') ? null : (int) $warehouseId;

        if ($warehouseId !== null) {
            $user->assertCanAccessWarehouse($warehouseId);
        }

        $result = $this->service->reconcile($warehouseId, false);

        return ApiResponse::success([
            'diff_count' => count($result['diffs']),
            'diffs' => $result['diffs'],
        ]);
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
