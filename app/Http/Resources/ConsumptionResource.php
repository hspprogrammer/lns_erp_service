<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Support\Qty;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * 消耗报表明细行 / 合计行出参（数据源：project_material_summary）。
 *
 * 数量一律字符串；派生字段：
 *  net_consumed = issued_qty - returned_qty；total_consumed = net_consumed + direct_qty；
 *  variance = total_consumed - planned_qty；variance_rate = variance / planned_qty（4 位小数，计划量为 0 时 null）。
 */
class ConsumptionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var array<string, mixed> $row */
        $row = $this->resource;

        return [
            'project_id' => $row['project_id'] ?? null,
            'project_code' => $row['project_code'] ?? null,
            'project_name' => $row['project_name'] ?? null,
            'material_id' => $row['material_id'] ?? null,
            'material_code' => $row['material_code'] ?? null,
            'material_name' => $row['material_name'] ?? null,
            'spec' => $row['spec'] ?? null,
            'unit' => $row['unit'] ?? null,
            'category_id' => $row['category_id'] ?? null,
            'category_name' => $row['category_name'] ?? null,
            'discipline' => $row['discipline'] ?? null,
            'discipline_label' => $row['discipline_label'] ?? null,
            'source' => $row['source'] ?? null,
            'source_label' => $row['source_label'] ?? null,
            'planned_qty' => $row['planned_qty'] ?? '0.000',
            'issued_qty' => $row['issued_qty'] ?? '0.000',
            'returned_qty' => $row['returned_qty'] ?? '0.000',
            'scrap_qty' => $row['scrap_qty'] ?? '0.000',
            'direct_qty' => $row['direct_qty'] ?? '0.000',
            'net_consumed' => $row['net_consumed'] ?? '0.000',
            'total_consumed' => $row['total_consumed'] ?? '0.000',
            'variance' => $row['variance'] ?? '0.000',
            'variance_rate' => $row['variance_rate'] ?? null,
            // 派生：是否超计划（前端标红；字符串比较，禁止 float）
            'is_over_planned' => Qty::gt((string) ($row['variance'] ?? '0'), '0'),
            'material_count' => $row['material_count'] ?? null,
        ];
    }
}
