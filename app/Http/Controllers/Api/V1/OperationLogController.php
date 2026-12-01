<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\System\ListOperationLogRequest;
use App\Http\Resources\OperationLogResource;
use App\Models\OperationLog;
use App\Support\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use OpenApi\Attributes as OA;

/**
 * 操作日志接口（GET /operation-logs，《开发要求》9.3，B 组）。只读。
 *
 * 筛选：biz_type / status / method / path / ip / operator_id / 时间范围 /
 * keyword（匹配 operator_name、path、biz_type）。
 */
class OperationLogController extends Controller
{
    /**
     * GET /operation-logs
     */
    #[OA\Get(
        path: '/api/v1/operation-logs',
        operationId: 'operationLogsIndex',
        summary: '分页查询操作日志',
        tags: ['系统'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'page', in: 'query', description: '页码', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'size', in: 'query', description: '每页条数（≤200）', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'keyword', in: 'query', description: '关键字（编码/名称/单号）', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'biz_type', in: 'query', description: '业务类型（如 material.create）', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'status', in: 'query', description: '结果（0失败/1成功）', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'method', in: 'query', description: '请求方法（GET/POST/PUT/PATCH/DELETE）', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'path', in: 'query', description: '请求路径', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'ip', in: 'query', description: '来源IP', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'operator_id', in: 'query', description: '操作人ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'start_date', in: 'query', description: '开始日期（YYYY-MM-DD）', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'end_date', in: 'query', description: '结束日期（YYYY-MM-DD）', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['list' => [['id' => 1, 'operator_id' => 1, 'operator_name' => '管理员', 'biz_type' => 'material.create', 'method' => 'POST', 'path' => '/api/v1/materials', 'ip' => '127.0.0.1', 'created_at' => '2026-11-30T10:00:00+08:00']], 'total' => 1, 'page' => 1, 'size' => 20]])),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
            new OA\Response(response: 403, ref: '#/components/responses/Error40300'),
        ]
    )]
    public function index(ListOperationLogRequest $request): JsonResponse
    {
        $filters = $request->filters();

        $query = OperationLog::query()
            ->ofBizType($filters['biz_type'])
            ->ofOperator($filters['operator_id'])
            ->betweenDates($filters['start'], $filters['end']);

        if ($filters['status'] !== null) {
            $query->where('operation_log.status', $filters['status']);
        }

        if ($filters['method'] !== null) {
            $query->where('operation_log.method', $filters['method']);
        }

        if ($filters['path'] !== null) {
            $query->where('operation_log.path', 'like', '%'.$filters['path'].'%');
        }

        if ($filters['ip'] !== null) {
            $query->where('operation_log.ip', 'like', '%'.$filters['ip'].'%');
        }

        // keyword：operator_name / path / biz_type（模型 scopeKeyword 口径含 biz_no，这里按契约扩展）
        $keyword = $filters['keyword'];
        if ($keyword !== null) {
            $like = '%'.$keyword.'%';
            $query->where(function (Builder $q) use ($like): void {
                $q->where('operation_log.operator_name', 'like', $like)
                    ->orWhere('operation_log.path', 'like', $like)
                    ->orWhere('operation_log.biz_type', 'like', $like);
            });
        }

        $paginator = $query
            ->orderByDesc('operation_log.id')
            ->paginate($filters['size'], ['*'], 'page', $filters['page']);

        $paginator->through(fn (OperationLog $log): array => (new OperationLogResource($log))->toArray($request));

        return ApiResponse::paginated($paginator);
    }
}
