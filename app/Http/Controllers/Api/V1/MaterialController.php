<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Material\ListMaterialRequest;
use App\Http\Requests\Material\QrcodeBatchRequest;
use App\Http\Requests\Material\StoreMaterialRequest;
use App\Http\Requests\Material\UpdateMaterialRequest;
use App\Http\Resources\MaterialResource;
use App\Models\Material;
use App\Services\MaterialService;
use App\Services\QrLabelService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use OpenApi\Attributes as OA;

/**
 * 物料接口（《开发要求》7.2 物料模块 / 6.1-6.2 二维码标签，B 组）。
 */
class MaterialController extends Controller
{
    public function __construct(
        private readonly MaterialService $materialService,
        private readonly QrLabelService $qrLabelService,
    ) {}

    /**
     * GET /materials：keyword / 分类（含子分类）/ 状态 / 管理方式筛选分页。
     */
    #[OA\Get(
        path: '/api/v1/materials',
        operationId: 'materialsIndex',
        summary: '分页查询物料列表',
        tags: ['物料'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'page', in: 'query', description: '页码', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'size', in: 'query', description: '每页条数（≤200）', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'keyword', in: 'query', description: '关键字（编码/名称/单号）', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'category_id', in: 'query', description: '分类ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'status', in: 'query', description: '状态（0停用/1启用）', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'manage_type', in: 'query', description: '管理方式（QTY/BATCH/SERIAL）', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['list' => [['id' => 1, 'code' => 'M001', 'name' => '断路器', 'spec' => '63A', 'unit' => '个', 'category_id' => 1, 'manage_type' => 'QTY', 'safety_qty' => '10.000', 'purchase_price' => '99.50', 'status' => 1]], 'total' => 1, 'page' => 1, 'size' => 20]])),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
        ]
    )]
    public function index(ListMaterialRequest $request): JsonResponse
    {
        $paginator = $this->materialService->paginate($request->filters());
        $paginator->through(fn (Material $material): array => (new MaterialResource($material))->toArray($request));

        return ApiResponse::paginated($paginator);
    }

    /**
     * POST /materials：新建（自动生成 8 位短码）。
     */
    #[OA\Post(
        path: '/api/v1/materials',
        operationId: 'materialsStore',
        summary: '新增物料',
        tags: ['物料'],
        security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(example: ['code' => 'M001', 'name' => '断路器', 'spec' => '63A', 'unit' => '个', 'category_id' => 1, 'manage_type' => 'QTY', 'safety_qty' => '10.000', 'purchase_price' => '99.50', 'status' => 1, 'remark' => ''])),
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['id' => 1, 'code' => 'M001', 'name' => '断路器', 'spec' => '63A', 'unit' => '个', 'category_id' => 1, 'manage_type' => 'QTY', 'safety_qty' => '10.000', 'purchase_price' => '99.50', 'status' => 1]])),
            new OA\Response(response: 422, ref: '#/components/responses/Error40001'),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
        ]
    )]
    public function store(StoreMaterialRequest $request): JsonResponse
    {
        $material = $this->materialService->create($request->validated());

        return ApiResponse::success(new MaterialResource($material), '创建成功');
    }

    /**
     * GET /materials/{id}
     */
    #[OA\Get(
        path: '/api/v1/materials/{id}',
        operationId: 'materialsShow',
        summary: '查询物料详情',
        tags: ['物料'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: '物料ID', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['id' => 1, 'code' => 'M001', 'name' => '断路器', 'spec' => '63A', 'unit' => '个', 'category_id' => 1, 'manage_type' => 'QTY', 'safety_qty' => '10.000', 'purchase_price' => '99.50', 'status' => 1]])),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
        ]
    )]
    public function show(int $id): JsonResponse
    {
        $material = Material::query()->with('category')->findOrFail($id);

        return ApiResponse::success(new MaterialResource($material));
    }

    /**
     * PUT /materials/{id}
     */
    #[OA\Put(
        path: '/api/v1/materials/{id}',
        operationId: 'materialsUpdate',
        summary: '编辑物料',
        tags: ['物料'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: '物料ID', schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(example: ['code' => 'M001', 'name' => '断路器', 'spec' => '63A', 'unit' => '个', 'category_id' => 1, 'manage_type' => 'QTY', 'safety_qty' => '10.000', 'purchase_price' => '99.50', 'status' => 1, 'remark' => ''])),
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['id' => 1, 'code' => 'M001', 'name' => '断路器', 'spec' => '63A', 'unit' => '个', 'category_id' => 1, 'manage_type' => 'QTY', 'safety_qty' => '10.000', 'purchase_price' => '99.50', 'status' => 1]])),
            new OA\Response(response: 422, ref: '#/components/responses/Error40001'),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
        ]
    )]
    public function update(UpdateMaterialRequest $request, int $id): JsonResponse
    {
        $material = Material::query()->findOrFail($id);
        $material = $this->materialService->update($material, $request->validated());

        return ApiResponse::success(new MaterialResource($material), '更新成功');
    }

    /**
     * DELETE /materials/{id}：软删；被引用时 40900 拒绝（提示改用停用）。
     */
    #[OA\Delete(
        path: '/api/v1/materials/{id}',
        operationId: 'materialsDestroy',
        summary: '删除物料',
        tags: ['物料'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: '物料ID', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => null])),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
            new OA\Response(response: 409, ref: '#/components/responses/Error40900'),
        ]
    )]
    public function destroy(int $id): JsonResponse
    {
        $material = Material::query()->findOrFail($id);
        $this->materialService->delete($material);

        return ApiResponse::success(null, '删除成功');
    }

    /**
     * GET /materials/{id}/qrcode：单个二维码信息（short_code + url + 裸 base64 PNG）。
     */
    #[OA\Get(
        path: '/api/v1/materials/{id}/qrcode',
        operationId: 'materialsQrcodeShow',
        summary: '查询物料二维码信息（短码与落地页 URL）',
        tags: ['物料'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: '物料ID', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['material_id' => 1, 'short_code' => 'AB23CD45', 'url' => 'https://erp.example.com/s/AB23CD45']])),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
        ]
    )]
    public function qrcode(int $id): JsonResponse
    {
        $material = Material::query()->findOrFail($id);

        return ApiResponse::success($this->qrLabelService->single($material));
    }

    /**
     * POST /materials/qrcode/batch：40×30mm 标签 PDF 流（simple-qrcode + dompdf，6.2）。
     */
    #[OA\Post(
        path: '/api/v1/materials/qrcode/batch',
        operationId: 'materialsQrcodeBatch',
        summary: '批量生成物料二维码标签 PDF（40×30mm）',
        tags: ['物料'],
        security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(example: ['items' => [['material_id' => 1, 'copies' => 2]]])),
        responses: [
            new OA\Response(response: 200, description: '成功（PDF 文件流）', content: new OA\MediaType(mediaType: 'application/pdf', schema: new OA\Schema(type: 'string', format: 'binary'))),
            new OA\Response(response: 422, ref: '#/components/responses/Error40001'),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
        ]
    )]
    public function qrcodeBatch(QrcodeBatchRequest $request): Response
    {
        $result = $this->qrLabelService->batchPdf($request->items());
        $pdf = $result['pdf'];

        return new Response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$result['filename'].'"',
            'Content-Length' => (string) strlen($pdf),
        ]);
    }
}
