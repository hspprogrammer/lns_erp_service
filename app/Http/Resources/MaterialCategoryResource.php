<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\MaterialCategory;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * 物料分类出参（B 组）。children 在关系已加载时递归输出（树形接口）。
 *
 * @mixin MaterialCategory
 */
class MaterialCategoryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->resource->id,
            'parent_id' => (int) $this->resource->parent_id,
            'name' => $this->resource->name,
            'sort' => (int) $this->resource->sort,
            'created_at' => $this->resource->created_at?->toIso8601String(),
            // 派生：子分类（仅树形接口加载）
            'children' => self::collection($this->whenLoaded('children')),
        ];
    }
}
