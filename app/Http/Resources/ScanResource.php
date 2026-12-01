<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * 扫码落地页出参（《开发要求》6.3 / 6.4；前端契约字段名固定）。
 *
 * 一次返回落地页全部数据：物料基本信息 + 二维码 URL + 各仓库库存分布 +
 * 最近 10 条流水 + actions（权限码原样返回）。PC 落地页与小程序复用同一结构，
 * 不含任何 Web 专属字段（无视图 / 无 session / 无 Cookie 依赖）。
 *
 * 未登录：inventories 返回全部启用仓库、can_operate=false、actions=[]、logged_in=false。
 */
class ScanResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var array<string, mixed> $payload */
        $payload = $this->resource;

        return [
            'material' => $payload['material'] ?? null,
            'inventories' => $payload['inventories'] ?? [],
            // 派生：全仓库合计库存（前端可直接展示"总库存"）
            'inventory_total' => $payload['inventory_total'] ?? '0.000',
            'txns' => $payload['txns'] ?? [],
            'actions' => $payload['actions'] ?? [],
            'logged_in' => (bool) ($payload['logged_in'] ?? false),
            // 派生：登录态摘要（小程序据此决定是否展示操作入口）
            'auth' => $payload['auth'] ?? null,
        ];
    }
}
