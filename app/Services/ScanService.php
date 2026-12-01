<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ErrorCode;
use App\Enums\ManageType;
use App\Enums\Permission;
use App\Exceptions\BusinessException;
use App\Models\Inventory;
use App\Models\InventoryTxn;
use App\Models\Material;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\Qty;
use Illuminate\Support\Facades\Auth;
use Throwable;

/**
 * 扫码落地页服务（《开发要求》6.3 / 6.4，docs/CONVENTIONS.md 7.1 C 组）。
 *
 * GET /api/v1/scan/{shortCode} 是**公开路由 + 可选登录**：一次返回落地页全部数据，
 * PC 扫码落地页与小程序完全复用，禁止任何 Web 专属逻辑（不返回视图/不写 session）。
 *
 * 出参契约（前端已按此实现，字段名固定）：
 *  { material:{id,code,name,spec,unit,category_name,manage_type,manage_type_label,status,qr_code,url},
 *    inventories:[{warehouse_id,warehouse_code,warehouse_name,qty,locked_qty,available_qty,can_operate}],
 *    txns:[{biz_type,biz_type_label,biz_no,change_qty,before_qty,after_qty,warehouse_name,operator_name,created_at}],
 *    actions:['outbound.create', ...],   // 权限码原样返回；未登录/无权 → []
 *    logged_in:bool }
 *
 * 数据权限：未登录返回全部启用仓库；已登录按 accessibleWarehouseIds 过滤，
 * 并保留"该物料有库存但当前用户无权操作"的仓库（can_operate=false），便于仓库间协作定位。
 */
class ScanService
{
    /**
     * 最近流水条数（《开发要求》6.3：最近 10 条）。
     */
    public const TXN_LIMIT = 10;

    /**
     * 需要"仓库数据权限"才可执行的动作（无任一可操作仓库时不下发）。
     *
     * @var array<string, bool>
     */
    private const ACTIONS = [
        Permission::INVENTORY_VIEW => false,
        Permission::OUTBOUND_CREATE => true,
        Permission::RETURN_CREATE => true,
        Permission::INBOUND_CREATE => true,
        Permission::INVENTORY_ADJUST => true,
        Permission::OUTBOUND_VIEW => false,
        Permission::RETURN_VIEW => false,
        Permission::INBOUND_VIEW => false,
        Permission::MATERIAL_VIEW => false,
        Permission::PURCHASE_RECEIVE => false,
        Permission::REPORT_CONSUMPTION_VIEW => false,
    ];

    /**
     * 解析短码并组装落地页数据。
     *
     * @return array<string, mixed>
     */
    public function landing(string $shortCode): array
    {
        $code = strtoupper(trim($shortCode));

        /** @var Material|null $material */
        $material = Material::query()->with('category')->where('material.qr_code', $code)->first();

        if ($material === null) {
            throw new BusinessException(
                sprintf('二维码[%s]不存在或对应物料已删除', $shortCode),
                ErrorCode::NOT_FOUND,
                ['short_code' => $shortCode],
            );
        }

        $user = $this->resolveUser();
        $accessible = $user?->accessibleWarehouseIds() ?? [];
        $inventories = $this->inventories((int) $material->id, $user, $accessible);

        return [
            'material' => $this->materialPayload($material),
            'inventories' => $inventories,
            // 派生：返回行的库存合计（与 inventories 同口径，不含未返回的仓库）
            'inventory_total' => $this->sumQty($inventories),
            'txns' => $this->txns((int) $material->id, $user, $accessible),
            'actions' => $this->actions($user, $accessible),
            'logged_in' => $user !== null,
            'auth' => [
                'user_id' => $user === null ? null : (int) $user->id,
                'user_name' => $user?->name,
                'accessible_warehouse_ids' => $accessible,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function materialPayload(Material $material): array
    {
        $manageType = $material->manage_type;

        return [
            'id' => (int) $material->id,
            'code' => (string) $material->code,
            'name' => (string) $material->name,
            'spec' => $material->spec,
            'unit' => (string) $material->unit,
            'category_id' => $material->category_id === null ? null : (int) $material->category_id,
            'category_name' => $material->category?->name,
            'manage_type' => $manageType instanceof ManageType ? $manageType->value : (string) $manageType,
            'manage_type_label' => $manageType instanceof ManageType ? $manageType->label() : null,
            'status' => (int) $material->status,
            'qr_code' => $material->qr_code,
            'url' => $material->qr_code_url,
            'safety_qty' => Qty::normalize($material->safety_qty),
            'remark' => $material->remark,
        ];
    }

    /**
     * 各仓库库存分布。
     *
     * @param  list<int>  $accessible
     * @return list<array<string, mixed>>
     */
    private function inventories(int $materialId, ?User $user, array $accessible): array
    {
        $stockMap = $this->stockMap($materialId);

        $query = Warehouse::query()->enabled()->orderBy('warehouse.code');

        if ($user !== null) {
            // 可操作仓库 + 该物料实际有库存的仓库（后者 can_operate=false）
            $query->where(function ($q) use ($accessible, $stockMap): void {
                $q->whereIn('warehouse.id', $accessible);

                $extra = array_values(array_diff(array_map('intval', array_keys($stockMap)), $accessible));

                if ($extra !== []) {
                    $q->orWhereIn('warehouse.id', $extra);
                }
            });
        }

        $rows = [];

        foreach ($query->get() as $warehouse) {
            $qty = $stockMap[(int) $warehouse->id]['qty'] ?? Qty::ZERO;
            $locked = $stockMap[(int) $warehouse->id]['locked_qty'] ?? Qty::ZERO;

            $rows[] = [
                'warehouse_id' => (int) $warehouse->id,
                'warehouse_code' => (string) $warehouse->code,
                'warehouse_name' => (string) $warehouse->name,
                'qty' => $qty,
                'locked_qty' => $locked,
                'available_qty' => Qty::sub($qty, $locked),
                'can_operate' => $user === null ? false : in_array((int) $warehouse->id, $accessible, true),
            ];
        }

        return $rows;
    }

    /**
     * @return array<int, array{qty: string, locked_qty: string}>
     */
    private function stockMap(int $materialId): array
    {
        $rows = Inventory::query()
            ->where('inventory.material_id', $materialId)
            ->selectRaw('inventory.warehouse_id AS warehouse_id, SUM(inventory.qty) AS qty, SUM(inventory.locked_qty) AS locked_qty')
            ->groupBy('inventory.warehouse_id')
            ->get();

        $map = [];

        foreach ($rows as $row) {
            $map[(int) $row->warehouse_id] = [
                'qty' => Qty::normalize($row->qty),
                'locked_qty' => Qty::normalize($row->locked_qty),
            ];
        }

        return $map;
    }

    /**
     * 返回行的库存合计。
     *
     * @param  list<array<string, mixed>>  $rows
     */
    private function sumQty(array $rows): string
    {
        $total = Qty::ZERO;

        foreach ($rows as $row) {
            $total = Qty::add($total, (string) ($row['qty'] ?? Qty::ZERO));
        }

        return $total;
    }

    /**
     * 最近 10 条流水。
     *
     * 已登录用户按仓库数据权限过滤，includeWarehouseLess=true 保证采购直发
     * （DIRECT_OUT，warehouse_id 为 NULL）不会被过滤掉；未登录不过滤（公开落地页）。
     *
     * @param  list<int>  $accessible
     * @return list<array<string, mixed>>
     */
    private function txns(int $materialId, ?User $user, array $accessible): array
    {
        $query = InventoryTxn::query()
            ->with(['operator:id,name,username', 'warehouse:id,code,name'])
            ->where('inventory_txn.material_id', $materialId);

        if ($user !== null) {
            $query->ofWarehouses($accessible, true);
        }

        $txns = $query->latestFirst(self::TXN_LIMIT)->get();

        $rows = [];

        foreach ($txns as $txn) {
            $rows[] = [
                'id' => (int) $txn->id,
                'biz_type' => $txn->biz_type?->value,
                'biz_type_label' => $txn->biz_type?->label(),
                'biz_no' => $txn->biz_no,
                'change_qty' => Qty::normalize($txn->change_qty),
                'before_qty' => Qty::normalize($txn->before_qty),
                'after_qty' => Qty::normalize($txn->after_qty),
                'warehouse_id' => $txn->warehouse_id === null ? null : (int) $txn->warehouse_id,
                'warehouse_name' => $txn->warehouse?->name,
                'project_id' => $txn->project_id === null ? null : (int) $txn->project_id,
                'operator_name' => $txn->operator?->name,
                'created_at' => $txn->created_at?->toIso8601String(),
                'remark' => $txn->remark,
            ];
        }

        return $rows;
    }

    /**
     * 可执行动作：功能权限码 + 仓库数据权限（无任一可操作仓库时不下发仓库类动作）。
     *
     * @param  list<int>  $accessible
     * @return list<string>
     */
    private function actions(?User $user, array $accessible): array
    {
        if ($user === null) {
            return [];
        }

        $owned = $user->getAllPermissions()->pluck('name')->all();
        $canOperateWarehouse = $accessible !== [];
        $actions = [];

        foreach (self::ACTIONS as $code => $needsWarehouse) {
            if (! in_array($code, $owned, true)) {
                continue;
            }

            if ($needsWarehouse && ! $canOperateWarehouse) {
                continue;
            }

            $actions[] = (string) $code;
        }

        return $actions;
    }

    /**
     * 可选登录：公开路由没有 auth 中间件，这里手动解析 Sanctum Token，失败即视为游客。
     */
    private function resolveUser(): ?User
    {
        try {
            $user = Auth::guard('sanctum')->user();
        } catch (Throwable) {
            return null;
        }

        return $user instanceof User ? $user : null;
    }
}
