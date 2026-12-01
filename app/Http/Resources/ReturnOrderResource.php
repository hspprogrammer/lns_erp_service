<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\ReturnOrder;
use App\Support\Qty;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * 退库单出参（字段与 return_order 表列一致，snake_case）。
 *
 * 派生字段：status_label、total_qty / total_good_qty / total_scrap_qty（明细合计）。
 *
 * @mixin ReturnOrder
 */
class ReturnOrderResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'order_no' => $this->order_no,
            'project_id' => $this->project_id,
            'outbound_order_id' => $this->outbound_order_id,
            'warehouse_id' => $this->warehouse_id,
            'status' => $this->status?->value,
            'status_label' => $this->status?->label(),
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
            'project' => $this->whenLoaded('project', fn () => $this->project === null ? null : [
                'id' => $this->project->id,
                'code' => $this->project->code,
                'name' => $this->project->name,
            ]),
            'outbound_order' => $this->whenLoaded('outboundOrder', fn () => $this->outboundOrder === null ? null : [
                'id' => $this->outboundOrder->id,
                'order_no' => $this->outboundOrder->order_no,
                'status' => $this->outboundOrder->status?->value,
            ]),
            'warehouse' => $this->whenLoaded('warehouse', fn () => $this->warehouse === null ? null : [
                'id' => $this->warehouse->id,
                'code' => $this->warehouse->code,
                'name' => $this->warehouse->name,
            ]),
            'operator' => $this->whenLoaded('operator', fn () => $this->operator === null ? null : [
                'id' => $this->operator->id,
                'name' => $this->operator->name,
            ]),
            'total_qty' => $this->whenLoaded('items', fn () => Qty::sum($this->items->map(fn ($item) => $item->qty))),
            'total_good_qty' => $this->whenLoaded('items', fn () => Qty::sum($this->items->map(fn ($item) => $item->good_qty))),
            'total_scrap_qty' => $this->whenLoaded('items', fn () => Qty::sum($this->items->map(fn ($item) => $item->scrap_qty))),
            'items' => ReturnOrderItemResource::collection($this->whenLoaded('items')),
        ];
    }
}
