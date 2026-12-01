<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Material;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * 物料出参（B 组）。字段名与 material 列一致；派生字段见 *_label / category_name / qr_code_url。
 *
 * @mixin Material
 */
class MaterialResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->resource->id,
            'code' => $this->resource->code,
            'name' => $this->resource->name,
            'spec' => $this->resource->spec,
            'unit' => $this->resource->unit,
            'category_id' => $this->resource->category_id,
            'manage_type' => $this->resource->manage_type?->value,
            'qr_code' => $this->resource->qr_code,
            'safety_qty' => $this->resource->safety_qty,
            'purchase_price' => $this->resource->purchase_price,
            'status' => (int) $this->resource->status,
            'remark' => $this->resource->remark,
            'created_at' => $this->resource->created_at?->toIso8601String(),
            'updated_at' => $this->resource->updated_at?->toIso8601String(),
            // 派生字段
            'category_name' => $this->whenLoaded('category', fn (): ?string => $this->resource->category?->name),
            'manage_type_label' => $this->resource->manage_type?->label(),
            'qr_code_url' => $this->resource->qr_code_url,
            // short_code 为 qr_code 的别名（前端契约字段名）
            'short_code' => $this->resource->qr_code,
        ];
    }
}
