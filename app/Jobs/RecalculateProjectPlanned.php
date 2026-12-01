<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\BomStatus;
use App\Support\Qty;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * 重算项目计划用量 planned_qty（《开发要求》5.3）。
 *
 * BOM 发布后 dispatch(...)->afterCommit()，把当前所有 EFFECTIVE 版本（各专业合并）的
 * 有效 BOM 行需求汇总写入 project_material_summary.planned_qty（覆盖式，非增量）。
 */
class RecalculateProjectPlanned implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $projectId)
    {
        $this->afterCommit = true;
    }

    public function handle(): void
    {
        if ($this->projectId <= 0) {
            return;
        }

        $now = now();

        // 1) 当前 EFFECTIVE BOM 的需求（按物料合并所有专业）
        $rows = DB::table('bom_item')
            ->join('bom_version', 'bom_version.id', '=', 'bom_item.bom_version_id')
            ->where('bom_version.project_id', $this->projectId)
            ->where('bom_version.status', BomStatus::EFFECTIVE->value)
            ->where('bom_item.status', 1)
            ->groupBy('bom_item.material_id')
            ->select('bom_item.material_id', DB::raw('SUM(bom_item.qty) AS total_qty'))
            ->get();

        $planned = [];
        foreach ($rows as $row) {
            $planned[(int) $row->material_id] = Qty::normalize($row->total_qty);
        }

        $upserts = [];
        foreach ($planned as $materialId => $qty) {
            $upserts[] = [
                'project_id' => $this->projectId,
                'material_id' => $materialId,
                'planned_qty' => $qty,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($upserts !== []) {
            DB::table('project_material_summary')->upsert(
                $upserts,
                ['project_id', 'material_id'],
                [
                    'planned_qty' => DB::raw('values(planned_qty)'),
                    'updated_at' => DB::raw('values(updated_at)'),
                ],
            );
        }

        // 2) BOM 中已不存在的物料，计划量归零（保留历史消耗行）
        $materialIds = array_keys($planned);

        $staleQuery = DB::table('project_material_summary')
            ->where('project_id', $this->projectId)
            ->where('planned_qty', '!=', 0);

        if ($materialIds !== []) {
            $staleQuery->whereNotIn('material_id', $materialIds);
        }

        $staleQuery->update(['planned_qty' => 0, 'updated_at' => $now]);
    }
}
