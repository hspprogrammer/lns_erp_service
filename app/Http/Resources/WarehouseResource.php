<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Warehouse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * 仓库出参（B 组）。字段名与 warehouse 列一致；type_label 为派生字段。
 *
 * @mixin Warehouse
 */
class WarehouseResource extends JsonResource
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
            'type' => $this->resource->type->value,
            'status' => (int) $this->resource->status,
            'remark' => $this->resource->remark,
            'created_at' => $this->resource->created_at?->toIso8601String(),
            'updated_at' => $this->resource->updated_at?->toIso8601String(),
            // 派生字段
            'type_label' => $this->resource->type->label(),
        ];
    }
}
