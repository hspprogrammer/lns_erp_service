<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\OutboundOrder;
use App\Support\Qty;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * 领料出库单出参（字段与 outbound_order 表列一致，snake_case）。
 *
 * 派生字段：status_label、has_exceed（是否存在超领行）、total_apply_qty（申请合计）；
 * 前端契约冗余名称：project_name / warehouse_name / confirmed_by_name / created_by_name（=申请人）/
 * bom_version_no / discipline。
 *
 * @mixin OutboundOrder
 */
class OutboundOrderResource extends JsonResource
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
            'bom_version_id' => $this->bom_version_id,
            'warehouse_id' => $this->warehouse_id,
            'status' => $this->status?->value,
            'status_label' => $this->status?->label(),
            'applicant_id' => $this->applicant_id,
            'approver_id' => $this->approver_id,
            'allow_exceed' => $this->allow_exceed,
            'confirmed_by' => $this->confirmed_by,
            'submitted_at' => $this->submitted_at?->toIso8601String(),
            'approved_at' => $this->approved_at?->toIso8601String(),
            'confirmed_at' => $this->confirmed_at?->toIso8601String(),
            'remark' => $this->remark,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'project_name' => $this->project?->name,
            'warehouse_name' => $this->warehouse?->name,
            'confirmed_by_name' => $this->confirmedBy?->name,
            'created_by_name' => $this->applicant?->name,
            'bom_version_no' => $this->bomVersion?->version_no,
            'discipline' => $this->bomVersion?->discipline?->value,
            'project' => $this->whenLoaded('project', fn () => $this->project === null ? null : [
                'id' => $this->project->id,
                'code' => $this->project->code,
                'name' => $this->project->name,
            ]),
            'bom_version' => $this->whenLoaded('bomVersion', fn () => $this->bomVersion === null ? null : [
                'id' => $this->bomVersion->id,
                'discipline' => $this->bomVersion->discipline?->value,
                'version_no' => $this->bomVersion->version_no,
                'status' => $this->bomVersion->status?->value,
            ]),
            'warehouse' => $this->whenLoaded('warehouse', fn () => $this->warehouse === null ? null : [
                'id' => $this->warehouse->id,
                'code' => $this->warehouse->code,
                'name' => $this->warehouse->name,
            ]),
            'applicant' => $this->whenLoaded('applicant', fn () => $this->applicant === null ? null : [
                'id' => $this->applicant->id,
                'name' => $this->applicant->name,
            ]),
            'approver' => $this->whenLoaded('approver', fn () => $this->approver === null ? null : [
                'id' => $this->approver->id,
                'name' => $this->approver->name,
            ]),
            'has_exceed' => $this->whenLoaded('items', fn () => $this->items->contains(fn ($item) => $item->isExceeded())),
            'total_apply_qty' => $this->whenLoaded('items', fn () => Qty::sum($this->items->map(fn ($item) => $item->apply_qty))),
            'items' => OutboundOrderItemResource::collection($this->whenLoaded('items')),
        ];
    }
}
