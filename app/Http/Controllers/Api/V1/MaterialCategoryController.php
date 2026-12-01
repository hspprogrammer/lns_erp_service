<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Material\StoreCategoryRequest;
use App\Http\Requests\Material\UpdateCategoryRequest;
use App\Http\Resources\MaterialCategoryResource;
use App\Models\MaterialCategory;
use App\Services\MaterialService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use OpenApi\Attributes as OA;

/**
 * 物料分类接口（树形，《开发要求》4.1，B 组）。
 */
class MaterialCategoryController extends Controller
{
    public function __construct(private readonly MaterialService $materialService) {}

    /**
     * GET /material-categories：全量树（roots + 嵌套 children）。
     */
    #[OA\Get(
        path: '/api/v1/material-categories',
        operationId: 'materialCategoriesIndex',
        summary: '查询物料分类树',
        tags: ['物料'],
        security: [['bearerAuth' => []]],
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => [['id' => 1, 'name' => '电气材料', 'parent_id' => 0, 'sort' => 1, 'children' => [[]]]]])),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
        ]
    )]
    public function index(): JsonResponse
    {
        $categories = MaterialCategory::query()
            ->roots()
            ->with(['children' => fn ($q) => $q->ordered(), 'children.children' => fn ($q) => $q->ordered()])
            ->ordered()
            ->get();

        return ApiResponse::success(MaterialCategoryResource::collection($categories));
    }

    /**
     * POST /material-categories
     */
    #[OA\Post(
        path: '/api/v1/material-categories',
        operationId: 'materialCategoriesStore',
        summary: '新增物料分类',
        tags: ['物料'],
        security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(example: ['name' => '电气材料', 'parent_id' => 0, 'sort' => 1])),
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['id' => 2, 'name' => '电气材料', 'parent_id' => 0, 'sort' => 1]])),
            new OA\Response(response: 422, ref: '#/components/responses/Error40001'),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
        ]
    )]
    public function store(StoreCategoryRequest $request): JsonResponse
    {
        $category = $this->materialService->createCategory($request->validated());

        return ApiResponse::success(new MaterialCategoryResource($category), '创建成功');
    }

    /**
     * PUT /material-categories/{id}
     */
    #[OA\Put(
        path: '/api/v1/material-categories/{id}',
        operationId: 'materialCategoriesUpdate',
        summary: '编辑物料分类',
        tags: ['物料'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: '分类ID', schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(example: ['name' => '电气材料', 'parent_id' => 0, 'sort' => 1])),
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['id' => 1, 'name' => '电气材料', 'parent_id' => 0, 'sort' => 1]])),
            new OA\Response(response: 422, ref: '#/components/responses/Error40001'),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
        ]
    )]
    public function update(UpdateCategoryRequest $request, int $id): JsonResponse
    {
        $category = MaterialCategory::query()->findOrFail($id);
        $category = $this->materialService->updateCategory($category, $request->validated());

        return ApiResponse::success(new MaterialCategoryResource($category), '更新成功');
    }

    /**
     * DELETE /material-categories/{id}：软删；有子分类或挂有物料时 40900。
     */
    #[OA\Delete(
        path: '/api/v1/material-categories/{id}',
        operationId: 'materialCategoriesDestroy',
        summary: '删除物料分类',
        tags: ['物料'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: '分类ID', schema: new OA\Schema(type: 'integer')),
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
        $category = MaterialCategory::query()->findOrFail($id);
        $this->materialService->deleteCategory($category);

        return ApiResponse::success(null, '删除成功');
    }
}
