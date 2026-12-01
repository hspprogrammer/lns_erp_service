<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Support\Qty;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * 项目物料消耗汇总增量更新（《开发要求》4.5 / 9.1）。
 *
 * 出库确认、退库确认、直发到货之后 dispatch(...)->afterCommit() 调用，
 * 接口立即返回；报表只读 project_material_summary。
 *
 * deltas 结构：[ material_id => ['issued' => '1.000', 'returned' => '0.000', 'scrap' => '0.000', 'direct' => '0.000'] ]
 * 数值为**增量**（可正可负，冲正时传负数）。
 */
class UpdateProjectConsumption implements ShouldQueue
{
    use Queueable;

    /**
     * @param  array<int, array{issued?: string|float|int, returned?: string|float|int, scrap?: string|float|int, direct?: string|float|int}>  $deltas
     */
    public function __construct(
        public int $projectId,
        public array $deltas = [],
    ) {
        $this->afterCommit = true;
    }

    public function handle(): void
    {
        if ($this->projectId <= 0 || $this->deltas === []) {
            return;
        }

        $now = now();
        $rows = [];

        foreach ($this->deltas as $materialId => $delta) {
            $materialId = (int) $materialId;
            if ($materialId <= 0) {
                continue;
            }

            $rows[] = [
                'project_id' => $this->projectId,
                'material_id' => $materialId,
                'issued_qty' => Qty::normalize($delta['issued'] ?? 0),
                'returned_qty' => Qty::normalize($delta['returned'] ?? 0),
                'scrap_qty' => Qty::normalize($delta['scrap'] ?? 0),
                'direct_qty' => Qty::normalize($delta['direct'] ?? 0),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($rows === []) {
            return;
        }

        DB::table('project_material_summary')->upsert(
            $rows,
            ['project_id', 'material_id'],
            [
                'issued_qty' => DB::raw('issued_qty + values(issued_qty)'),
                'returned_qty' => DB::raw('returned_qty + values(returned_qty)'),
                'scrap_qty' => DB::raw('scrap_qty + values(scrap_qty)'),
                'direct_qty' => DB::raw('direct_qty + values(direct_qty)'),
                'updated_at' => DB::raw('values(updated_at)'),
            ],
        );
    }
}
