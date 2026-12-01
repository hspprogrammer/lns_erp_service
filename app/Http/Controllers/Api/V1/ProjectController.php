<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Project\ConsumptionQueryRequest;
use App\Http\Requests\Project\IndexProjectRequest;
use App\Http\Requests\Project\StoreProjectRequest;
use App\Http\Requests\Project\UpdateProjectRequest;
use App\Http\Resources\ProjectConsumptionResource;
use App\Http\Resources\ProjectResource;
use App\Services\ProjectService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use OpenApi\Attributes as OA;

/**
 * 项目接口（《开发要求》4.3 / 5.5，docs/CONVENTIONS.md 7.1 C 组）。
 *
 * 薄控制器：只做参数校验（FormRequest）+ 调 Service + 返回 Resource。
 */
class ProjectController extends Controller
{
    public function __construct(private readonly ProjectService $service) {}

    /**
     * GET /api/v1/projects
     */
    #[OA\Get(
        path: '/api/v1/projects',
        operationId: 'projectsIndex',
        summary: '分页查询项目列表',
        tags: ['项目'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'keyword', in: 'query', description: '关键字（编码/名称/单号）', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'status', in: 'query', description: '状态（PLANNING/RUNNING/CLOSING/CLOSED）', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'owner_id', in: 'query', description: '负责人ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'page', in: 'query', description: '页码', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'size', in: 'query', description: '每页条数（≤200）', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['list' => [['id' => 1, 'code' => 'P001', 'name' => '改造项目', 'status' => 'RUNNING', 'owner_id' => 1]], 'total' => 1, 'page' => 1, 'size' => 20]])),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
        ]
    )]
    public function index(IndexProjectRequest $request): JsonResponse
    {
        ['page' => $page, 'size' => $size] = $request->pagination();

        $paginator = $this->service->paginate($request->filters(), $page, $size);
        $paginator->setCollection(collect(ProjectResource::collection($paginator->getCollection())->resolve($request)));

        return ApiResponse::paginated($paginator);
    }

    /**
     * POST /api/v1/projects
     */
    #[OA\Post(
        path: '/api/v1/projects',
        operationId: 'projectsStore',
        summary: '新建项目',
        tags: ['项目'],
        security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(example: ['code' => 'P001', 'name' => '改造项目', 'owner_id' => 1, 'status' => 'PLANNING', 'start_at' => '2026-12-01', 'end_at' => '2026-12-31', 'remark' => ''])),
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['id' => 1, 'code' => 'P001', 'name' => '改造项目', 'status' => 'PLANNING']])),
            new OA\Response(response: 422, ref: '#/components/responses/Error40001'),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
        ]
    )]
    public function store(StoreProjectRequest $request): JsonResponse
    {
        $project = $this->service->create($request->validated());

        return ApiResponse::success(ProjectResource::make($project), '创建成功');
    }

    /**
     * GET /api/v1/projects/{id}
     */
    #[OA\Get(
        path: '/api/v1/projects/{id}',
        operationId: 'projectsShow',
        summary: '查询项目详情',
        tags: ['项目'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: '项目ID', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['id' => 1, 'code' => 'P001', 'name' => '改造项目', 'status' => 'RUNNING', 'owner_id' => 1, 'start_at' => '2026-12-01', 'end_at' => '2026-12-31']])),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
        ]
    )]
    public function show(string $id): JsonResponse
    {
        return ApiResponse::success(ProjectResource::make($this->service->find($id)));
    }

    /**
     * PUT /api/v1/projects/{id}
     */
    #[OA\Put(
        path: '/api/v1/projects/{id}',
        operationId: 'projectsUpdate',
        summary: '编辑项目',
        tags: ['项目'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: '项目ID', schema: new OA\Schema(type: 'integer')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(example: ['code' => 'P001', 'name' => '改造项目', 'owner_id' => 1, 'status' => 'RUNNING', 'start_at' => '2026-12-01', 'end_at' => '2026-12-31', 'remark' => ''])),
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['id' => 1, 'code' => 'P001', 'name' => '改造项目', 'status' => 'RUNNING']])),
            new OA\Response(response: 422, ref: '#/components/responses/Error40001'),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
        ]
    )]
    public function update(UpdateProjectRequest $request, string $id): JsonResponse
    {
        $project = $this->service->update($this->service->find($id), $request->validated());

        return ApiResponse::success(ProjectResource::make($project), '更新成功');
    }

    /**
     * DELETE /api/v1/projects/{id}
     */
    #[OA\Delete(
        path: '/api/v1/projects/{id}',
        operationId: 'projectsDestroy',
        summary: '删除项目',
        tags: ['项目'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: '项目ID', schema: new OA\Schema(type: 'integer')),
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
        $project = $this->service->find($id);
        $this->service->delete($project);

        return ApiResponse::success(['id' => (int) $project->id], '删除成功');
    }

    /**
     * GET /api/v1/projects/{id}/consumption?group_by=material|discipline|source
     *
     * 只读 project_material_summary（禁止实时 SUM 流水）。
     */
    #[OA\Get(
        path: '/api/v1/projects/{id}/consumption',
        operationId: 'projectsConsumption',
        summary: '查询单个项目物料消耗统计',
        tags: ['项目'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: '项目ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'warehouse_id', in: 'query', description: '仓库ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'discipline', in: 'query', description: '专业（ELEC/MECH）', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'material_keyword', in: 'query', description: '物料关键字', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'group_by', in: 'query', description: '分组维度（material/discipline/source）', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'only_consumed', in: 'query', description: '仅显示有消耗（true/false）', schema: new OA\Schema(type: 'boolean')),
            new OA\Parameter(name: 'start_date', in: 'query', description: '开始日期（YYYY-MM-DD）', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'end_date', in: 'query', description: '结束日期（YYYY-MM-DD）', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'page', in: 'query', description: '页码', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'size', in: 'query', description: '每页条数（≤200）', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['list' => [['material_id' => 1, 'material_name' => '断路器', 'bom_qty' => '10.000', 'issued_qty' => '6.000', 'returned_qty' => '1.000']], 'total' => 1, 'page' => 1, 'size' => 20]])),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
        ]
    )]
    public function consumption(ConsumptionQueryRequest $request, string $id): JsonResponse
    {
        $project = $this->service->find($id);
        $filters = $request->filters((int) $project->id);

        $data = $this->service->consumption($project, (string) $filters['group_by'], $filters);

        return ApiResponse::success(new ProjectConsumptionResource($data));
    }
}
