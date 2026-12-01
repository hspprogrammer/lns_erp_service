<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\ScanResource;
use App\Services\ScanService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use OpenApi\Attributes as OA;

/**
 * 扫码落地页接口（《开发要求》6.3 / 6.4）。
 *
 * 公开路由 + 可选登录：未登录也能看物料信息 / 库存分布 / 最近 10 条流水；
 * 登录后 actions 与 can_operate 按功能权限码 + 仓库数据权限下发。
 * PC 落地页与小程序复用同一 JSON 结构，**禁止 Web 专属逻辑**。
 */
class ScanController extends Controller
{
    public function __construct(private readonly ScanService $service) {}

    /**
     * GET /api/v1/scan/{shortCode}
     */
    #[OA\Get(
        path: '/api/v1/scan/{shortCode}',
        operationId: 'scanShow',
        summary: '扫码解析（PC 落地页与小程序共用，未登录可访问）',
        tags: ['扫码'],
        security: [],
        parameters: [
            new OA\Parameter(name: 'shortCode', in: 'path', required: true, description: '二维码短码（A-Z2-9，6-12位）', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => []])),
            new OA\Response(response: 409, ref: '#/components/responses/Error40900'),
        ]
    )]
    public function show(string $shortCode): JsonResponse
    {
        return ApiResponse::success(new ScanResource($this->service->landing($shortCode)));
    }
}
