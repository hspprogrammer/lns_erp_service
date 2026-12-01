<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\InboundOrderItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * 入库单明细出参（字段与 inbound_order_item 表列一致，snake_case）。
 *
 * 派生字段：amount（行金额 = qty × unit_price）。
 *
 * @mixin InboundOrderItem
 */
class InboundOrderItemResource extends JsonResource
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
            'unit_price' => $this->unit_price,
            'location_id' => $this->location_id,
            'remark' => $this->remark,
            'amount' => $this->resource->amount(),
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
