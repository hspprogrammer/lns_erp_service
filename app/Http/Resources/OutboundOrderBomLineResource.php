<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * 领料页 BOM 行出参（GET /outbound-orders/bom-lines，数据源为 Service 组装的数组）。
 *
 * 字段全 snake_case：bom_qty（需求）、issued_qty（已领）、returned_qty（已退）、
 * remaining_qty（剩余可领 = 需求 − 已领 + 已退，可能为负，前端按需裁剪）。
 */
class OutboundOrderBomLineResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var array<string, mixed> $line */
        $line = is_array($this->resource) ? $this->resource : (array) $this->resource;

        return [
            'bom_item_id' => $line['bom_item_id'] ?? null,
            'bom_version_id' => $line['bom_version_id'] ?? null,
            'version_no' => $line['version_no'] ?? null,
            'discipline' => $line['discipline'] ?? null,
            'material_id' => $line['material_id'] ?? null,
            'material' => $line['material'] ?? null,
            'source' => $line['source'] ?? null,
            'bom_qty' => $line['bom_qty'] ?? null,
            'issued_qty' => $line['issued_qty'] ?? null,
            'returned_qty' => $line['returned_qty'] ?? null,
            'remaining_qty' => $line['remaining_qty'] ?? null,
        ];
    }
}
