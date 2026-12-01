<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\ErrorCode;
use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Supplier\ListSupplierRequest;
use App\Http\Requests\Supplier\StoreSupplierRequest;
use App\Http\Requests\Supplier\UpdateSupplierRequest;
use App\Http\Resources\SupplierResource;
use App\Models\InboundOrder;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

/**
 * 供应商接口（《开发要求》4.4，B 组）。无仓库维度，不做数据权限过滤。
 */
class SupplierController extends Controller
{
    /**
     * GET /suppliers
     */
    #[OA\Get(
        path: '/api/v1/suppliers',
        operationId: 'suppliersIndex',
        summary: '分页查询供应商列表',
        tags: ['仓库'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'page', in: 'query', description: '页码', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'size', in: 'query', description: '每页条数（≤200）', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'keyword', in: 'query', description: '关键字（编码/名称/单号）', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'status', in: 'query', description: '状态（0停用/1启用）', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['list' => [['id' => 1, 'code' => 'S001', 'name' => '供应商A', 'contact' => '张三', 'phone' => '13800000000', 'status' => 1]], 'total' => 1, 'page' => 1, 'size' => 20]])),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
        ]
    )]
    public function index(ListSupplierRequest $request): JsonResponse
    {
        $filters = $request->filters();

        $query = Supplier::query()->keyword($filters['keyword']);

        if ($filters['status'] !== null && $filters['status'] !== '') {
            $query->where('supplier.status', (int) $filters['status']);
        }

        $paginator = $query->orderByDesc('supplier.id')->paginate($filters['size'], ['*'], 'page', $filters['page']);
        $paginator->through(fn (Supplier $supplier): array => (new SupplierResource($supplier))->toArray($request));

        return ApiResponse::paginated($paginator);
    }

    /**
     * POST /suppliers
     */
    #[OA\Post(
        path: '/api/v1/suppliers',
        operationId: 'suppliersStore',
        summary: '新增供应商',
        tags: ['仓库'],
        security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(example: ['code' => 'S001', 'name' => '供应商A', 'contact' => '张三', 'phone' => '13800000000', 'address' => '上海市', 'status' => 1, 'remark' => ''])),
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['id' => 1, 'code' => 'S001', 'name' => '供应商A', 'contact' => '张三', 'phone' => '13800000000', 'status' => 1]])),
            new OA\Response(response: 422, ref: '#/components/responses/Error40001'),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
        ]
    )]
    public function store(StoreSupplierRequest $request): JsonResponse
    {
        $data = $request->validated();
        $data['status'] = (int) ($data['status'] ?? 1);
        $supplier = Supplier::query()->create($data);

        return ApiResponse::success(new SupplierResource($supplier), '创建成功');
    }

    /**
     * PUT /suppliers/{id}
     */
    #[OA\Put(
        path: '/api/v1/suppliers/{id}',
        operationId: 'suppliersUpdate',
        summary: '编辑供应商',
        tags: ['仓库'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: '供应商ID', schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(example: ['code' => 'S001', 'name' => '供应商A', 'contact' => '张三', 'phone' => '13800000000', 'address' => '上海市', 'status' => 1, 'remark' => ''])),
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['id' => 1, 'code' => 'S001', 'name' => '供应商A', 'contact' => '张三', 'phone' => '13800000000', 'status' => 1]])),
            new OA\Response(response: 422, ref: '#/components/responses/Error40001'),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
        ]
    )]
    public function update(UpdateSupplierRequest $request, int $id): JsonResponse
    {
        $supplier = Supplier::query()->findOrFail($id);
        $data = $request->validated();
        // null 视为未修改，避免把 NOT NULL 列写成 null
        if (array_key_exists('status', $data) && $data['status'] === null) {
            unset($data['status']);
        }
        $supplier->fill($data)->save();

        return ApiResponse::success(new SupplierResource($supplier->refresh()), '更新成功');
    }

    /**
     * DELETE /suppliers/{id}：软删；被采购单/入库单引用时 40900 拒绝（提示改用停用）。
     */
    #[OA\Delete(
        path: '/api/v1/suppliers/{id}',
        operationId: 'suppliersDestroy',
        summary: '删除供应商',
        tags: ['仓库'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: '供应商ID', schema: new OA\Schema(type: 'integer')),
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
        $supplier = Supplier::query()->findOrFail($id);

        $referencedBy = [];
        if (PurchaseOrder::query()->where('supplier_id', $supplier->id)->exists()) {
            $referencedBy[] = '采购单';
        }
        if (InboundOrder::query()->where('supplier_id', $supplier->id)->exists()) {
            $referencedBy[] = '入库单';
        }

        if ($referencedBy !== []) {
            throw new BusinessException(
                sprintf('供应商[%s]已被%s引用，不能删除；如不再合作请停用', $supplier->code, implode('、', $referencedBy)),
                ErrorCode::BUSINESS_CONFLICT,
            );
        }

        $supplier->delete();

        return ApiResponse::success(null, '删除成功');
    }
}
