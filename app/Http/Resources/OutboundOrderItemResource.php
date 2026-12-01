<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\OutboundOrderItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * 领料出库单明细出参（字段与 outbound_order_item 表列一致，snake_case）。
 *
 * 派生字段（前端契约）：material_code / material_name / spec / unit（扁平物料字段）、
 * returned_qty（该物料项目累计已退 = 良品 + 报废）、
 * returnable_qty（可退上限 = actual_qty − returned_qty，未确认按 apply_qty，负数归 0）。
 *
 * @mixin OutboundOrderItem
 */
class OutboundOrderItemResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'order_id' => $this->order_id,
            'material_id' => $this->material_id,
            'bom_item_id' => $this->bom_item_id,
            'apply_qty' => $this->apply_qty,
            'actual_qty' => $this->actual_qty,
            'exceed' => $this->exceed,
            'location_id' => $this->location_id,
            'remark' => $this->remark,
            'returned_qty' => $this->returned_qty ?? '0.000',
            'returnable_qty' => $this->returnable_qty,
            'material_code' => $this->material?->code,
            'material_name' => $this->material?->name,
            'spec' => $this->material?->spec,
            'unit' => $this->material?->unit,
            'material' => $this->whenLoaded('material', fn () => $this->material === null ? null : [
                'id' => $this->material->id,
                'code' => $this->material->code,
                'name' => $this->material->name,
                'spec' => $this->material->spec,
                'unit' => $this->material->unit,
            ]),
        ];
    }
}
