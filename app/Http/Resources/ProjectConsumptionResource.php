<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * 项目消耗统计出参（GET /projects/{id}/consumption）。
 *
 * group_by=material：list 为物料明细行；group_by=discipline|source：list 为聚合行
 * （此时物料字段为 null，material_count 为该组物料数）。summary 为合计行。
 */
class ProjectConsumptionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var array<string, mixed> $data */
        $data = $this->resource;

        $summary = (new ConsumptionResource($data['summary'] ?? []))->resolve($request);
        $summary['group_count'] = $data['summary']['group_count'] ?? null;

        return [
            'project' => $data['project'] ?? null,
            'group_by' => $data['group_by'] ?? 'material',
            'list' => array_map(
                static fn (array $row): array => (new ConsumptionResource($row))->resolve($request),
                $data['list'] ?? [],
            ),
            'summary' => $summary,
        ];
    }
}
