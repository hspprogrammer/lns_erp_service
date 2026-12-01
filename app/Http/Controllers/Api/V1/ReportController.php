<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\ErrorCode;
use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Project\ConsumptionQueryRequest;
use App\Http\Resources\ConsumptionResource;
use App\Models\User;
use App\Services\ConsumptionService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use OpenApi\Attributes as OA;

/**
 * 消耗报表接口（《开发要求》5.5，docs/CONVENTIONS.md 7.3 消耗口径）。
 *
 * 数据源只有 project_material_summary（禁止实时 SUM(inventory_txn)）；
 * 合计行与明细行同一口径，数量/金额一律字符串。
 */
class ReportController extends Controller
{
    public function __construct(private readonly ConsumptionService $service) {}

    /**
     * GET /api/v1/reports/consumption
     *
     * 返回 {list,total,page,size,summary}：total 为行数，summary 为合计行。
     */
    #[OA\Get(
        path: '/api/v1/reports/consumption',
        operationId: 'reportsConsumption',
        summary: '物料消耗统计报表（跨项目）',
        tags: ['项目'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'project_id', in: 'query', description: '项目ID', schema: new OA\Schema(type: 'integer')),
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
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['list' => [['material_id' => 1, 'material_name' => '断路器', 'issued_qty' => '6.000', 'returned_qty' => '1.000', 'consumed_qty' => '5.000']], 'total' => 1, 'page' => 1, 'size' => 20]])),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
        ]
    )]
    public function consumption(ConsumptionQueryRequest $request): JsonResponse
    {
        ['page' => $page, 'size' => $size] = $request->pagination();

        $result = $this->service->report($request->filters(), $this->user($request), $page, $size);

        return ApiResponse::success([
            'list' => array_map(
                static fn (array $row): array => (new ConsumptionResource($row))->resolve($request),
                $result['list'],
            ),
            'total' => $result['total'],
            'page' => $result['page'],
            'size' => $result['size'],
            'summary' => (new ConsumptionResource($result['summary']))->resolve($request),
        ]);
    }

    /**
     * GET /api/v1/reports/consumption/export
     *
     * CSV（UTF-8 BOM，Excel 可直接打开），末行为合计。
     */
    #[OA\Get(
        path: '/api/v1/reports/consumption/export',
        operationId: 'reportsConsumptionExport',
        summary: '导出物料消耗统计 CSV',
        tags: ['项目'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'project_id', in: 'query', description: '项目ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'warehouse_id', in: 'query', description: '仓库ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'discipline', in: 'query', description: '专业（ELEC/MECH）', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'material_keyword', in: 'query', description: '物料关键字', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'group_by', in: 'query', description: '分组维度（material/discipline/source）', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'only_consumed', in: 'query', description: '仅显示有消耗（true/false）', schema: new OA\Schema(type: 'boolean')),
            new OA\Parameter(name: 'start_date', in: 'query', description: '开始日期（YYYY-MM-DD）', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'end_date', in: 'query', description: '结束日期（YYYY-MM-DD）', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: '成功（CSV 文件流）', content: new OA\MediaType(mediaType: 'text/csv', schema: new OA\Schema(type: 'string', format: 'binary'))),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
        ]
    )]
    public function exportConsumption(ConsumptionQueryRequest $request): Response
    {
        $csv = $this->service->exportCsv($request->filters(), $this->user($request));
        $filename = 'consumption-'.now()->format('Ymd-His').'.csv';

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'no-store, max-age=0',
        ]);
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
