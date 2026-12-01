<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\InboundOrder;
use App\Support\Qty;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * 入库单出参（字段与 inbound_order 表列一致，snake_case）。
 *
 * 派生字段：type_label、status_label、total_qty（明细数量合计）、total_amount（明细金额合计）。
 *
 * @mixin InboundOrder
 */
class InboundOrderResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'order_no' => $this->order_no,
            'type' => $this->type?->value,
            'type_label' => $this->type?->label(),
            'warehouse_id' => $this->warehouse_id,
            'status' => $this->status?->value,
            'status_label' => $this->status?->label(),
            'supplier_id' => $this->supplier_id,
            'project_id' => $this->project_id,
            'purchase_order_id' => $this->purchase_order_id,
            'operator_id' => $this->operator_id,
            'confirmed_by' => $this->confirmed_by,
            'confirmed_at' => $this->confirmed_at?->toIso8601String(),
            'remark' => $this->remark,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'project_name' => $this->project?->name,
            'warehouse_name' => $this->warehouse?->name,
            'confirmed_by_name' => $this->confirmedBy?->name,
            'created_by_name' => $this->operator?->name,
            'warehouse' => $this->whenLoaded('warehouse', fn () => $this->warehouse === null ? null : [
                'id' => $this->warehouse->id,
                'code' => $this->warehouse->code,
                'name' => $this->warehouse->name,
            ]),
            'supplier' => $this->whenLoaded('supplier', fn () => $this->supplier === null ? null : [
                'id' => $this->supplier->id,
                'code' => $this->supplier->code,
                'name' => $this->supplier->name,
            ]),
            'project' => $this->whenLoaded('project', fn () => $this->project === null ? null : [
                'id' => $this->project->id,
                'code' => $this->project->code,
                'name' => $this->project->name,
            ]),
            'operator' => $this->whenLoaded('operator', fn () => $this->operator === null ? null : [
                'id' => $this->operator->id,
                'name' => $this->operator->name,
            ]),
            'confirmed_by_user' => $this->whenLoaded('confirmedBy', fn () => $this->confirmedBy === null ? null : [
                'id' => $this->confirmedBy->id,
                'name' => $this->confirmedBy->name,
            ]),
            'total_qty' => $this->whenLoaded('items', fn () => Qty::sum($this->items->map(fn ($item) => $item->qty))),
            'total_amount' => $this->whenLoaded('items', fn () => Qty::sum($this->items->map(fn ($item) => $item->amount()))),
            'items' => InboundOrderItemResource::collection($this->whenLoaded('items')),
        ];
    }
}
