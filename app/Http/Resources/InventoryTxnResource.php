<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\InventoryTxn;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * 库存流水出参（字段与 inventory_txn 表列一致，snake_case）。
 *
 * 派生字段：biz_type_label（业务类型中文名）；
 * 前端契约扁平字段：material_code / material_name / warehouse_name / operator_name。
 *
 * @mixin InventoryTxn
 */
class InventoryTxnResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'biz_type' => $this->biz_type?->value,
            'biz_type_label' => $this->biz_type?->label(),
            'biz_no' => $this->biz_no,
            'material_id' => $this->material_id,
            'warehouse_id' => $this->warehouse_id,
            'location_id' => $this->location_id,
            'change_qty' => $this->change_qty,
            'before_qty' => $this->before_qty,
            'after_qty' => $this->after_qty,
            'project_id' => $this->project_id,
            'bom_version_id' => $this->bom_version_id,
            'related_txn_id' => $this->related_txn_id,
            'operator_id' => $this->operator_id,
            'remark' => $this->remark,
            'material_code' => $this->material?->code,
            'material_name' => $this->material?->name,
            'warehouse_name' => $this->warehouse?->name,
            'operator_name' => $this->operator?->name,
            'material' => $this->whenLoaded('material', fn () => $this->material === null ? null : [
                'id' => $this->material->id,
                'code' => $this->material->code,
                'name' => $this->material->name,
                'spec' => $this->material->spec,
                'unit' => $this->material->unit,
            ]),
            'warehouse' => $this->whenLoaded('warehouse', fn () => $this->warehouse === null ? null : [
                'id' => $this->warehouse->id,
                'code' => $this->warehouse->code,
                'name' => $this->warehouse->name,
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
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
