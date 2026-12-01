<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\ErrorCode;
use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Bom\IndexBomVersionRequest;
use App\Http\Requests\Bom\PublishBomVersionRequest;
use App\Http\Requests\Bom\StoreBomVersionRequest;
use App\Http\Requests\Bom\UpdateBomVersionRequest;
use App\Http\Resources\BomVersionDiffResource;
use App\Http\Resources\BomVersionResource;
use App\Models\User;
use App\Services\BomService;
use App\Services\ProjectService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

/**
 * BOM 版本接口（《开发要求》4.3 / 5.3，docs/CONVENTIONS.md 7.3）。
 */
class BomVersionController extends Controller
{
    public function __construct(
        private readonly BomService $service,
        private readonly ProjectService $projects,
    ) {}

    /**
     * GET /api/v1/projects/{id}/bom/versions（按 discipline 分组）
     */
    #[OA\Get(
        path: '/api/v1/projects/{id}/bom/versions',
        operationId: 'bomVersionsIndex',
        summary: '查询项目 BOM 版本列表',
        tags: ['BOM'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: '项目ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'discipline', in: 'query', description: '专业（ELEC/MECH）', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'status', in: 'query', description: '状态（DRAFT/EFFECTIVE/OBSOLETE）', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => [['id' => 1, 'version_no' => 'V1', 'discipline' => 'ELEC', 'status' => 'EFFECTIVE']]])),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
        ]
    )]
    public function index(IndexBomVersionRequest $request, string $id): JsonResponse
    {
        $project = $this->projects->find($id);
        $filters = $request->filters();

        $result = $this->service->versions($project, $filters['discipline'], $filters['status']);

        $list = array_map(function (array $group) use ($request): array {
            $group['versions'] = BomVersionResource::collection($group['versions'])->resolve($request);

            return $group;
        }, $result['list']);

        return ApiResponse::success(['list' => $list]);
    }

    /**
     * POST /api/v1/projects/{id}/bom/versions
     *
     * 基于当前 EFFECTIVE（或 based_on_version_id）复制成 version_no+1 的 DRAFT；
     * 同项目同专业已存在 DRAFT → 40900 + data.id。
     */
    #[OA\Post(
        path: '/api/v1/projects/{id}/bom/versions',
        operationId: 'bomVersionsStore',
        summary: '创建 BOM 草稿版本',
        tags: ['BOM'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: '项目ID', schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(example: ['discipline' => 'ELEC', 'based_on_version_id' => 1, 'change_reason' => '初版草稿'])),
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['id' => 2, 'version_no' => 'V2', 'discipline' => 'ELEC', 'status' => 'DRAFT']])),
            new OA\Response(response: 422, ref: '#/components/responses/Error40001'),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
            new OA\Response(response: 409, ref: '#/components/responses/Error40900'),
        ]
    )]
    public function store(StoreBomVersionRequest $request, string $id): JsonResponse
    {
        $project = $this->projects->find($id);
        $version = $this->service->createDraft($project, $request->validated(), $this->user($request));

        return ApiResponse::success(BomVersionResource::make($version), '草稿已创建');
    }

    /**
     * GET /api/v1/bom/versions/{id}
     */
    #[OA\Get(
        path: '/api/v1/bom/versions/{id}',
        operationId: 'bomVersionsShow',
        summary: '查询 BOM 版本详情（含明细）',
        tags: ['BOM'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'BOM版本ID', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['id' => 1, 'version_no' => 'V1', 'discipline' => 'ELEC', 'status' => 'DRAFT', 'items' => [['material_id' => 1, 'qty' => '2.000', 'source' => 'WAREHOUSE']]]])),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
        ]
    )]
    public function show(string $id): JsonResponse
    {
        return ApiResponse::success(BomVersionResource::make($this->service->find($id)));
    }

    /**
     * PUT /api/v1/bom/versions/{id}（整体提交 items；仅 DRAFT 可编辑）
     */
    #[OA\Put(
        path: '/api/v1/bom/versions/{id}',
        operationId: 'bomVersionsUpdate',
        summary: '整体编辑草稿 BOM 明细（EFFECTIVE 只读）',
        tags: ['BOM'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'BOM版本ID', schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(example: ['change_reason' => '调整用量', 'items' => [['id' => 1, 'material_id' => 1, 'qty' => '2.000', 'source' => 'WAREHOUSE', 'status' => 1, 'remark' => '']]])),
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['id' => 1, 'version_no' => 'V1', 'status' => 'DRAFT']])),
            new OA\Response(response: 422, ref: '#/components/responses/Error40001'),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
            new OA\Response(response: 409, ref: '#/components/responses/Error40900'),
        ]
    )]
    public function update(UpdateBomVersionRequest $request, string $id): JsonResponse
    {
        $version = $this->service->updateItems(
            $this->service->find($id),
            $request->validated(),
            $this->user($request),
        );

        return ApiResponse::success(BomVersionResource::make($version), '保存成功');
    }

    /**
     * POST /api/v1/bom/versions/{id}/publish（DRAFT→EFFECTIVE，原 EFFECTIVE→OBSOLETE）
     */
    #[OA\Post(
        path: '/api/v1/bom/versions/{id}/publish',
        operationId: 'bomVersionsPublish',
        summary: '发布 BOM 版本（同项目同专业原生效版本作废）',
        tags: ['BOM'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'BOM版本ID', schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(required: false, content: new OA\JsonContent(example: ['change_reason' => '发布'])),
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['id' => 1, 'status' => 'EFFECTIVE']])),
            new OA\Response(response: 422, ref: '#/components/responses/Error40001'),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
            new OA\Response(response: 409, ref: '#/components/responses/Error40900'),
        ]
    )]
    public function publish(PublishBomVersionRequest $request, string $id): JsonResponse
    {
        $version = $this->service->publish(
            $this->service->find($id),
            $request->validated()['change_reason'] ?? null,
            $this->user($request),
        );

        return ApiResponse::success(BomVersionResource::make($version), '发布成功');
    }

    /**
     * DELETE /api/v1/bom/versions/{id}（仅 DRAFT）
     */
    #[OA\Delete(
        path: '/api/v1/bom/versions/{id}',
        operationId: 'bomVersionsDestroy',
        summary: '删除草稿 BOM 版本',
        tags: ['BOM'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'BOM版本ID', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => null])),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
            new OA\Response(response: 409, ref: '#/components/responses/Error40900'),
        ]
    )]
    public function destroy(string $id): JsonResponse
    {
        $version = $this->service->find($id);
        $this->service->delete($version);

        return ApiResponse::success(['id' => (int) $version->id], '删除成功');
    }

    /**
     * GET /api/v1/bom/versions/{a}/diff/{b}
     */
    #[OA\Get(
        path: '/api/v1/bom/versions/{a}/diff/{b}',
        operationId: 'bomVersionsDiff',
        summary: '对比两个 BOM 版本差异',
        tags: ['BOM'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'a', in: 'path', required: true, description: '版本A ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'b', in: 'path', required: true, description: '版本B ID', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['added' => [[]], 'removed' => [[]], 'changed' => [[]]]])),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
        ]
    )]
    public function diff(string $a, string $b): JsonResponse
    {
        $diff = $this->service->diff($this->service->find($a), $this->service->find($b));

        return ApiResponse::success(new BomVersionDiffResource($diff));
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
