<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\ReturnOrderItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * 退库单明细出参（字段与 return_order_item 表列一致，snake_case）。
 *
 * @mixin ReturnOrderItem
 */
class ReturnOrderItemResource extends JsonResource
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
            'qty' => $this->qty,
            'good_qty' => $this->good_qty,
            'scrap_qty' => $this->scrap_qty,
            'location_id' => $this->location_id,
            'remark' => $this->remark,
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
