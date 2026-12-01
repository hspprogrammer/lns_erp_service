<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Inventory;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * 库存汇总出参（字段与 inventory 表列一致，snake_case）。
 *
 * 派生字段：available_qty（可用 = qty - locked_qty）、low_stock（是否低于安全库存）；
 * 前端契约扁平字段：material_code / material_name / spec / unit / warehouse_code / warehouse_name。
 *
 * @mixin Inventory
 */
class InventoryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'material_id' => $this->material_id,
            'warehouse_id' => $this->warehouse_id,
            'location_id' => $this->location_id,
            'qty' => $this->qty,
            'locked_qty' => $this->locked_qty,
            'version' => $this->version,
            'available_qty' => $this->resource->available(),
            'low_stock' => $this->resource->isLowStock(),
            'material_code' => $this->material?->code,
            'material_name' => $this->material?->name,
            'spec' => $this->material?->spec,
            'unit' => $this->material?->unit,
            'safety_qty' => $this->material?->safety_qty,
            'warehouse_code' => $this->warehouse?->code,
            'warehouse_name' => $this->warehouse?->name,
            'material' => $this->whenLoaded('material', fn () => $this->material === null ? null : [
                'id' => $this->material->id,
                'code' => $this->material->code,
                'name' => $this->material->name,
                'spec' => $this->material->spec,
                'unit' => $this->material->unit,
                'safety_qty' => $this->material->safety_qty,
                'category_name' => $this->material->category?->name,
            ]),
            'warehouse' => $this->whenLoaded('warehouse', fn () => $this->warehouse === null ? null : [
                'id' => $this->warehouse->id,
                'code' => $this->warehouse->code,
                'name' => $this->warehouse->name,
            ]),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
