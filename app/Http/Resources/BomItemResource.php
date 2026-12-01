<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\BomItem;
use App\Models\Material;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * BOM 行出参（字段名与 bom_item 表列名一致；数量为字符串）。
 *
 * @mixin BomItem
 */
class BomItemResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var BomItem $item */
        $item = $this->resource;
        $material = $item->material instanceof Material ? $item->material : null;

        return [
            'id' => (int) $item->id,
            'bom_version_id' => (int) $item->bom_version_id,
            'material_id' => (int) $item->material_id,
            // 派生：物料冗余字段（直接 map 关系，不引用其它组的 Resource）
            'material_code' => $material?->code,
            'material_name' => $material?->name,
            'spec' => $material?->spec,
            'unit' => $material?->unit,
            'category_name' => $material?->category?->name,
            'qty' => (string) $item->qty,
            'source' => $item->source?->value,
            // 派生：来源中文名（仓库领用 / 采购直发）
            'source_label' => $item->source?->label(),
            'status' => (int) $item->status,
            // 派生：是否已发生领料（true 时该行不可物理删除，只能改 qty 或 status=0）
            'locked_by_outbound' => (bool) ($item->getAttribute('locked_by_outbound') ?? false),
            'remark' => $item->remark,
            'created_at' => $item->created_at?->toIso8601String(),
            'updated_at' => $item->updated_at?->toIso8601String(),
        ];
    }
}
