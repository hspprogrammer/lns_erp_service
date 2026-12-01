<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\BomVersion;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * BOM 版本出参（字段名与 bom_version 表列名一致）。
 *
 * items_count：有效明细行数（status=1）；total_items_count：全部行数（含取消行）。
 * 列表接口用 withCount 带出，详情接口按已加载关系计算。
 *
 * @mixin BomVersion
 */
class BomVersionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var BomVersion $version */
        $version = $this->resource;

        // items_count = 有效行数（status=1）；total_items_count = 全部行数（含取消行）
        $itemsCount = $version->getAttribute('active_items_count');
        $totalCount = $version->getAttribute('items_count');

        if ($version->relationLoaded('items')) {
            $itemsCount ??= $version->items->filter(static fn ($item): bool => (int) $item->status === 1)->count();
            $totalCount ??= count($version->items);
        }

        return [
            'id' => (int) $version->id,
            'project_id' => (int) $version->project_id,
            // 派生：项目冗余字段（直接 map 关系）
            'project_code' => $version->project?->code,
            'project_name' => $version->project?->name,
            'discipline' => $version->discipline?->value,
            // 派生：专业中文名（电气 / 机械）
            'discipline_label' => $version->discipline?->label(),
            'version_no' => (int) $version->version_no,
            'status' => $version->status?->value,
            // 派生：状态中文名（草稿 / 生效中 / 已作废）
            'status_label' => $version->status?->label(),
            // 派生：是否可编辑（只有 DRAFT 为 true）
            'is_editable' => $version->isEditable(),
            // 派生：是否可发布（只有 DRAFT 为 true）
            'can_publish' => $version->isDraft(),
            'change_reason' => $version->change_reason,
            'created_by' => $version->created_by === null ? null : (int) $version->created_by,
            'created_by_name' => $version->createdByUser?->name,
            'effective_at' => $version->effective_at?->toIso8601String(),
            // 派生：有效明细行数（status=1，前端契约字段）
            'items_count' => $itemsCount === null ? null : (int) $itemsCount,
            // 派生：全部明细行数（含 status=0 取消行）
            'total_items_count' => $totalCount === null ? null : (int) $totalCount,
            'items' => $version->relationLoaded('items')
                ? BomItemResource::collection($version->items)->resolve($request)
                : null,
            'created_at' => $version->created_at?->toIso8601String(),
            'updated_at' => $version->updated_at?->toIso8601String(),
        ];
    }
}
