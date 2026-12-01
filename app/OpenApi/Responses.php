<?php

declare(strict_types=1);

namespace App\OpenApi;

use OpenApi\Attributes as OA;

/**
 * 统一错误响应片段（components/responses），控制器注解用 ref 引用，避免逐方法重复。
 */
#[OA\Response(
    response: 'Error40001',
    description: '40001 参数校验失败（HTTP 422）',
    content: new OA\JsonContent(example: ['code' => 40001, 'msg' => '参数校验失败', 'data' => ['warehouse_id' => ['仓库必须选择']]])
)]
#[OA\Response(
    response: 'Error40100',
    description: '40100 未登录或 Token 失效（HTTP 401）',
    content: new OA\JsonContent(example: ['code' => 40100, 'msg' => '未登录或 Token 已失效', 'data' => null])
)]
#[OA\Response(
    response: 'Error40300',
    description: '40300 无功能权限（HTTP 403）',
    content: new OA\JsonContent(example: ['code' => 40300, 'msg' => '无权限执行此操作', 'data' => null])
)]
#[OA\Response(
    response: 'Error40301',
    description: '40301 数据权限不足（仓库越权，HTTP 403）',
    content: new OA\JsonContent(example: ['code' => 40301, 'msg' => '无权操作该仓库', 'data' => null])
)]
#[OA\Response(
    response: 'Error40900',
    description: '40900 业务冲突（库存不足 / 状态非法 / 存在引用等，HTTP 409）',
    content: new OA\JsonContent(example: ['code' => 40900, 'msg' => '库存不足', 'data' => null])
)]
class Responses
{
    //
}
