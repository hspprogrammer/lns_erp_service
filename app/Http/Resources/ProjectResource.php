<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Project;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * 项目出参（字段名与 project 表列名一致；派生字段见 *_label / owner_name）。
 *
 * @mixin Project
 */
class ProjectResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Project $project */
        $project = $this->resource;

        return [
            'id' => (int) $project->id,
            'code' => (string) $project->code,
            'name' => (string) $project->name,
            'owner_id' => $project->owner_id === null ? null : (int) $project->owner_id,
            'owner_name' => $project->owner?->name,
            'status' => $project->status?->value,
            // 派生：状态中文名（App\Enums\ProjectStatus::label()）
            'status_label' => $project->status?->label(),
            // 派生：是否仍可发生业务（CLOSED 为 false）
            'allows_business' => $project->allowsBusiness(),
            'start_at' => $project->start_at?->toDateString(),
            'end_at' => $project->end_at?->toDateString(),
            'remark' => $project->remark,
            'created_at' => $project->created_at?->toIso8601String(),
            'updated_at' => $project->updated_at?->toIso8601String(),
        ];
    }
}
