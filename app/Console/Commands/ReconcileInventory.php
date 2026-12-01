<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\InventoryQueryService;
use Illuminate\Console\Command;

/**
 * 库存对账命令（A 组，《开发要求》十一.1，docs/CONVENTIONS.md §7.3）。
 *
 * 口径：InventoryService::AFFECTING_BIZ_TYPES（PURCHASE_IN/OUT/RETURN/TRANSFER/ADJUST）
 * 的流水合计 vs inventory.qty；DIRECT_OUT / SCRAP 不动库存，不参与对账。
 * 有差异时退出码非 0；--fix 以流水为准修复（事务 + 行锁）。
 */
class ReconcileInventory extends Command
{
    protected $signature = 'inventory:reconcile {--fix : 以流水为准修复 inventory.qty} {--warehouse= : 只对账指定仓库}';

    protected $description = '库存与流水对账：SUM(inventory_txn.change_qty) vs inventory.qty，差异清单 + 退出码';

    public function handle(InventoryQueryService $service): int
    {
        $warehouseId = null;
        $warehouseOption = $this->option('warehouse');

        if ($warehouseOption !== null && $warehouseOption !== '') {
            $warehouseId = (int) $warehouseOption;

            if ($warehouseId <= 0) {
                $this->error('--warehouse 必须是正整数仓库 ID');

                return self::FAILURE;
            }
        }

        $result = $service->reconcile($warehouseId, (bool) $this->option('fix'));

        /** @var list<array<string, mixed>> $diffs */
        $diffs = $result['diffs'];

        if ($diffs === []) {
            $this->info('对账完成：inventory 与 inventory_txn 一致，无差异。');

            return self::SUCCESS;
        }

        $rows = array_map(fn (array $diff): array => [
            $diff['material_id'],
            (string) ($diff['material_code'] ?? '-'),
            (string) ($diff['material_name'] ?? '-'),
            $diff['warehouse_id'],
            (string) ($diff['warehouse_name'] ?? '-'),
            (string) $diff['inventory_qty'],
            (string) $diff['txn_qty'],
            (string) $diff['diff_qty'],
        ], $diffs);

        $this->table(
            ['material_id', '物料编码', '物料名称', 'warehouse_id', '仓库', 'inventory.qty', '流水合计', '差异'],
            $rows,
        );

        if ($result['fixed'] > 0) {
            $this->warn(sprintf('发现 %d 处差异，已按流水修复 %d 行 inventory.qty。', count($diffs), $result['fixed']));
        } else {
            $this->error(sprintf('发现 %d 处差异（加 --fix 可以流水为准修复）。', count($diffs)));
        }

        return self::FAILURE;
    }
}
