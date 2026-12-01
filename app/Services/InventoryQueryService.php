<?php

declare(strict_types=1);

namespace App\Services;

use App\Http\Requests\BaseApiRequest;
use App\Http\Requests\Inventory\InventoryAdjustRequest;
use App\Http\Requests\Inventory\InventoryIndexRequest;
use App\Http\Requests\Inventory\InventoryLowStockRequest;
use App\Http\Requests\Inventory\InventoryTxnIndexRequest;
use App\Models\Inventory;
use App\Models\InventoryTxn;
use App\Models\Material;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\Qty;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * 库存查询 / 调整 / 对账服务（A 组，docs/CONVENTIONS.md §7.1 / §7.3）。
 *
 * - 列表一律先按 $user->accessibleWarehouseIds() 过滤（禁止 Controller 手写 whereIn）；
 * - 写入（调整）用 $user->assertCanAccessWarehouse()（40301）；
 * - 库存变动只调 InventoryService（§7.2 契约）；
 * - 对账口径：InventoryService::AFFECTING_BIZ_TYPES 的流水合计 vs inventory.qty。
 */
class InventoryQueryService
{
    public function __construct(private readonly InventoryService $inventoryService) {}

    /**
     * 库存列表：分页 + 关键字（物料编码/名称/规格）+ 仓库 + 物料 + 时间范围（updated_at）。
     */
    public function paginate(InventoryIndexRequest $request, User $user): LengthAwarePaginator
    {
        $warehouseIds = $this->resolveWarehouseScope($request, $user);
        [$start, $end] = $request->dateRange();
        $keyword = $request->keyword();

        $query = Inventory::query()
            ->ofWarehouses($warehouseIds)
            ->withMaterial();

        $materialId = $this->intOrNull($request, 'material_id');
        if ($materialId !== null && $materialId > 0) {
            $query->ofMaterial($materialId);
        }

        if ($keyword !== null) {
            $query->whereHas('material', fn ($q) => $q->keyword($keyword));
        }

        if ($request->boolean('has_stock')) {
            $query->inStock();
        }

        // 前端契约（lead 定死）：low_stock=1 → qty < material.safety_qty 且 safety_qty > 0
        if ($request->boolean('low_stock')) {
            $query->whereHas('material', fn ($q) => $q
                ->where('material.safety_qty', '>', 0)
                ->whereColumn('material.safety_qty', '>', 'inventory.qty'));
        }

        $this->applyDateRange($query, 'inventory.updated_at', $start, $end);

        ['page' => $page, 'size' => $size] = $request->pagination();

        return $query->orderByDesc('inventory.updated_at')->orderByDesc('inventory.id')
            ->paginate($size, ['*'], 'page', $page);
    }

    /**
     * 低库存预警：qty < material.safety_qty 且 safety_qty > 0。
     *
     * 口径与 Inventory::scopeLowStock() 一致（严格小于），
     * 与 /inventory?low_stock=1、首页待办三处保持统一。
     */
    public function paginateLowStock(InventoryLowStockRequest $request, User $user): LengthAwarePaginator
    {
        $warehouseIds = $this->resolveWarehouseScope($request, $user);
        $keyword = $request->keyword();

        $query = Inventory::query()
            ->ofWarehouses($warehouseIds)
            ->lowStock()
            ->withMaterial();

        $materialId = $this->intOrNull($request, 'material_id');
        if ($materialId !== null && $materialId > 0) {
            $query->ofMaterial($materialId);
        }

        if ($keyword !== null) {
            $query->where(fn ($q) => $q
                ->where('material.code', 'like', '%'.$keyword.'%')
                ->orWhere('material.name', 'like', '%'.$keyword.'%')
                ->orWhere('material.spec', 'like', '%'.$keyword.'%'));
        }

        ['page' => $page, 'size' => $size] = $request->pagination();

        return $query->orderBy('inventory.qty')->orderBy('inventory.id')
            ->paginate($size, ['*'], 'page', $page);
    }

    /**
     * 库存流水：分页 + 关键字（单号/物料）+ 仓库 + 物料 + 业务类型 + 项目 + 时间范围。
     *
     * 可见性口径：
     *  - admin：看全部（含 DIRECT_OUT 这类 warehouse_id 为 NULL 的流水）；
     *  - 其他用户：看可访问仓库的流水，外加 warehouse_id 为 NULL 的直发/报废流水
     *    （这类流水不与仓库绑定，锁定项目后仍可追溯，不泄露其他仓库数据）。
     */
    public function paginateTxns(InventoryTxnIndexRequest $request, User $user): LengthAwarePaginator
    {
        $warehouseIds = $this->resolveWarehouseScope($request, $user);
        [$start, $end] = $request->dateRange();
        $keyword = $request->keyword();

        $query = InventoryTxn::query()
            ->ofWarehouses($warehouseIds, includeWarehouseLess: true)
            ->ofBizType($request->input('biz_type'))
            ->ofMaterial($this->intOrNull($request, 'material_id'))
            ->ofProject($this->intOrNull($request, 'project_id'))
            ->betweenDates($start, $end)
            ->with(['material', 'warehouse', 'project', 'operator']);

        if ($keyword !== null) {
            $like = '%'.$keyword.'%';
            $query->where(function ($q) use ($like): void {
                $q->where('inventory_txn.biz_no', 'like', $like)
                    ->orWhereHas('material', fn ($m) => $m
                        ->where('material.code', 'like', $like)
                        ->orWhere('material.name', 'like', $like));
            });
        }

        ['page' => $page, 'size' => $size] = $request->pagination();

        return $query->latestFirst()
            ->paginate($size, ['*'], 'page', $page);
    }

    /**
     * 库存调整：biz_type=ADJUST，正负皆可，双写由 InventoryService 保证（§7.3）。
     */
    public function adjust(InventoryAdjustRequest $request, User $user): InventoryTxn
    {
        $warehouseId = (int) $request->input('warehouse_id');
        $user->assertCanAccessWarehouse($warehouseId);

        $remark = trim((string) $request->input('remark', ''));

        return $this->inventoryService->adjust(
            (int) $request->input('material_id'),
            $warehouseId,
            (string) $request->input('delta'),
            [
                'operator_id' => $user->id,
                'remark' => $remark !== '' ? $remark : '库存调整',
            ],
        );
    }

    /**
     * 对账：SUM(AFFECTING 流水) vs inventory.qty，按 material+warehouse 维度（一期 location_id=0）。
     *
     * @return array{diffs: list<array<string, mixed>>, fixed: int}
     */
    public function reconcile(?int $warehouseId = null, bool $fix = false): array
    {
        $txnQuery = DB::table('inventory_txn')
            ->select('material_id', 'warehouse_id', DB::raw('SUM(change_qty) AS txn_qty'))
            ->whereIn('biz_type', InventoryService::AFFECTING_BIZ_TYPES)
            ->whereNotNull('warehouse_id')
            ->groupBy('material_id', 'warehouse_id');

        $invQuery = DB::table('inventory')->select('id', 'material_id', 'warehouse_id', 'qty');

        if ($warehouseId !== null && $warehouseId > 0) {
            $txnQuery->where('warehouse_id', $warehouseId);
            $invQuery->where('warehouse_id', $warehouseId);
        }

        $invByKey = [];
        foreach ($invQuery->get() as $row) {
            $invByKey[$row->material_id.'-'.$row->warehouse_id] = $row;
        }

        $diffs = [];
        $seen = [];

        foreach ($txnQuery->get() as $sum) {
            $key = $sum->material_id.'-'.$sum->warehouse_id;
            $seen[$key] = true;

            $expected = Qty::normalize($sum->txn_qty);
            $actual = isset($invByKey[$key]) ? Qty::normalize($invByKey[$key]->qty) : Qty::zero();

            if (! Qty::eq($actual, $expected)) {
                $diffs[] = $this->makeDiff((int) $sum->material_id, (int) $sum->warehouse_id, $actual, $expected);
            }
        }

        // 有汇总行但无流水：qty 应为 0
        foreach ($invByKey as $key => $row) {
            if (isset($seen[$key])) {
                continue;
            }

            $actual = Qty::normalize($row->qty);
            if (! Qty::isZero($actual)) {
                $diffs[] = $this->makeDiff((int) $row->material_id, (int) $row->warehouse_id, $actual, Qty::zero());
            }
        }

        $fixed = 0;
        if ($fix && $diffs !== []) {
            $fixed = $this->fixDiffs($diffs);
        }

        return ['diffs' => $diffs, 'fixed' => $fixed];
    }

    /**
     * 以流水为准修复 inventory.qty（事务 + 行锁）。
     *
     * @param  list<array<string, mixed>>  $diffs
     */
    private function fixDiffs(array $diffs): int
    {
        return DB::transaction(function () use ($diffs): int {
            $count = 0;

            foreach ($diffs as $diff) {
                $inventory = Inventory::query()
                    ->where('material_id', $diff['material_id'])
                    ->where('warehouse_id', $diff['warehouse_id'])
                    ->where('location_id', 0)
                    ->lockForUpdate()
                    ->first();

                if ($inventory === null) {
                    Inventory::query()->create([
                        'material_id' => $diff['material_id'],
                        'warehouse_id' => $diff['warehouse_id'],
                        'location_id' => 0,
                        'qty' => $diff['txn_qty'],
                        'locked_qty' => '0.000',
                        'version' => 0,
                    ]);
                } else {
                    $inventory->qty = $diff['txn_qty'];
                    $inventory->version = (int) $inventory->version + 1;
                    $inventory->save();
                }

                $count++;
            }

            return $count;
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function makeDiff(int $materialId, int $warehouseId, string $inventoryQty, string $txnQty): array
    {
        $material = Material::query()->withTrashed()->find($materialId);
        $warehouse = Warehouse::query()->withTrashed()->find($warehouseId);

        return [
            'material_id' => $materialId,
            'material_code' => $material?->code,
            'material_name' => $material?->name,
            'warehouse_id' => $warehouseId,
            'warehouse_name' => $warehouse?->name,
            'inventory_qty' => $inventoryQty,
            'txn_qty' => $txnQty,
            'diff_qty' => Qty::sub($inventoryQty, $txnQty),
        ];
    }

    /**
     * 数据权限：请求带 warehouse_id 时先 assertCanAccessWarehouse（40301），否则取全部可访问仓库。
     *
     * @return list<int>
     */
    private function resolveWarehouseScope(BaseApiRequest $request, User $user): array
    {
        $warehouseId = $this->intOrNull($request, 'warehouse_id');

        if ($warehouseId !== null && $warehouseId > 0) {
            $user->assertCanAccessWarehouse($warehouseId);

            return [$warehouseId];
        }

        return $user->accessibleWarehouseIds();
    }

    /**
     * 可选整型入参：缺省 / 空串返回 null（Request::integer() 会把缺省当 0，误伤 scope 过滤）。
     */
    private function intOrNull(BaseApiRequest $request, string $key): ?int
    {
        $value = $request->input($key);

        if ($value === null || $value === '' || (is_array($value))) {
            return null;
        }

        return (int) $value;
    }

    private function applyDateRange($query, string $column, ?string $start, ?string $end): void
    {
        if ($start !== null) {
            $query->where($column, '>=', $start);
        }

        if ($end !== null) {
            $query->where($column, '<=', $end);
        }
    }
}
