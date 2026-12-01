<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\BizType;
use App\Enums\ErrorCode;
use App\Enums\InboundStatus;
use App\Enums\InboundType;
use App\Exceptions\BusinessException;
use App\Http\Requests\BaseApiRequest;
use App\Http\Requests\Inbound\InboundIndexRequest;
use App\Models\InboundOrder;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Support\OrderNoGenerator;
use App\Support\Qty;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * 入库单服务（A 组，《开发要求》4.4，docs/CONVENTIONS.md §7.2 / §7.3）。
 *
 * 状态机：DRAFT → CONFIRMED | CANCELLED；确认在同一事务内逐行调
 * InventoryService::increase()，biz_type 映射：PURCHASE→PURCHASE_IN、
 * RETURN_IN→RETURN、ADJUST_IN→ADJUST；重复确认 → 40900（幂等保护）。
 */
class InboundOrderService
{
    public function __construct(private readonly InventoryService $inventoryService) {}

    /**
     * 列表：分页 + 关键字 + 类型/状态/供应商/项目 + 时间范围，数据权限过滤。
     */
    public function paginate(InboundIndexRequest $request, User $user): LengthAwarePaginator
    {
        $warehouseIds = $this->resolveWarehouseScope($request, $user);
        [$start, $end] = $request->dateRange();

        ['page' => $page, 'size' => $size] = $request->pagination();

        return InboundOrder::query()
            ->ofWarehouses($warehouseIds)
            ->status($request->input('status'))
            ->ofType($request->input('type'))
            ->keyword($request->keyword())
            ->ofSupplier($this->intOrNull($request, 'supplier_id'))
            ->ofProject($this->intOrNull($request, 'project_id'))
            ->betweenDates($start, $end)
            ->with(['warehouse', 'supplier', 'project', 'operator', 'confirmedBy'])
            ->orderByDesc('inbound_order.id')
            ->paginate($size, ['*'], 'page', $page);
    }

    /**
     * 详情（含明细与物料），越权 40301，不存在 40400。
     */
    public function find(int $id, User $user): InboundOrder
    {
        /** @var InboundOrder $order */
        $order = InboundOrder::query()
            ->with(['warehouse', 'supplier', 'project', 'operator', 'confirmedBy', 'items.material'])
            ->findOrFail($id);

        $user->assertCanAccessWarehouse($order->warehouse_id);

        return $order;
    }

    /**
     * 创建草稿入库单。
     *
     * @param  array<string, mixed>  $data  InboundStoreRequest::validated()
     */
    public function store(array $data, User $user): InboundOrder
    {
        $user->assertCanAccessWarehouse($data['warehouse_id']);
        $type = InboundType::tryFromOrNull($data['type']) ?? throw new BusinessException('入库单类型不合法', ErrorCode::VALIDATION_FAILED);

        return DB::transaction(function () use ($data, $type, $user): InboundOrder {
            $order = InboundOrder::query()->create([
                'order_no' => $type === InboundType::RETURN_IN
                    ? OrderNoGenerator::returnInbound()
                    : OrderNoGenerator::inbound(),
                'type' => $type->value,
                'warehouse_id' => (int) $data['warehouse_id'],
                'status' => InboundStatus::DRAFT->value,
                'supplier_id' => $data['supplier_id'] ?? null,
                'project_id' => $data['project_id'] ?? null,
                'operator_id' => $user->id,
                'remark' => $data['remark'] ?? null,
            ]);

            $this->syncItems($order, $data['items'] ?? []);

            return $order->load(['warehouse', 'supplier', 'operator', 'items.material']);
        });
    }

    /**
     * 修改草稿（类型不可改，明细整体替换）。
     *
     * @param  array<string, mixed>  $data
     */
    public function update(int $id, array $data, User $user): InboundOrder
    {
        return DB::transaction(function () use ($id, $data, $user): InboundOrder {
            $order = $this->lock($id);

            if (! $order->isEditable()) {
                throw new BusinessException(
                    sprintf('入库单当前状态[%s]不可修改，仅草稿可编辑', $order->status->label()),
                    ErrorCode::BUSINESS_CONFLICT,
                );
            }

            $user->assertCanAccessWarehouse($data['warehouse_id']);

            $order->warehouse_id = (int) $data['warehouse_id'];
            $order->supplier_id = $data['supplier_id'] ?? null;
            $order->project_id = $data['project_id'] ?? null;
            $order->remark = $data['remark'] ?? null;
            $order->save();

            $this->syncItems($order, $data['items'] ?? []);

            return $order->load(['warehouse', 'supplier', 'operator', 'items.material']);
        });
    }

    /**
     * 确认：事务内状态流转 + 逐行 increase 双写；重复确认 / 非法状态 → 40900。
     */
    public function confirm(int $id, User $user): InboundOrder
    {
        DB::transaction(function () use ($id, $user): void {
            $order = $this->lock($id);
            $user->assertCanAccessWarehouse($order->warehouse_id);

            if ($order->isConfirmed()) {
                throw new BusinessException('入库单已确认，请勿重复确认', ErrorCode::BUSINESS_CONFLICT);
            }

            if (! $order->canConfirm()) {
                throw new BusinessException(
                    sprintf('入库单当前状态[%s]不可确认', $order->status->label()),
                    ErrorCode::BUSINESS_CONFLICT,
                );
            }

            $items = $order->items()->with('material')->get();
            if ($items->isEmpty()) {
                throw new BusinessException('入库单没有明细，无法确认', ErrorCode::BUSINESS_CONFLICT);
            }

            $bizType = match ($order->type) {
                InboundType::PURCHASE => BizType::PURCHASE_IN,
                InboundType::RETURN_IN => BizType::RETURN,
                InboundType::ADJUST_IN => BizType::ADJUST,
            };

            foreach ($items as $item) {
                $this->inventoryService->increase($item->material_id, $order->warehouse_id, $item->qty, [
                    'biz_type' => $bizType,
                    'biz_no' => $order->order_no,
                    'project_id' => $order->project_id,
                    'location_id' => $item->location_id,
                    'operator_id' => $user->id,
                    'remark' => $item->remark ?: $order->type->label(),
                ]);
            }

            $order->status = InboundStatus::CONFIRMED;
            $order->confirmed_by = $user->id;
            $order->confirmed_at = now();
            $order->save();
        });

        return $this->find($id, $user);
    }

    /**
     * 作废：仅草稿可作废，重复作废 → 40900。
     */
    public function cancel(int $id, User $user, ?string $remark = null): InboundOrder
    {
        DB::transaction(function () use ($id, $user, $remark): void {
            $order = $this->lock($id);
            $user->assertCanAccessWarehouse($order->warehouse_id);

            if ($order->isCancelled()) {
                throw new BusinessException('入库单已作废，请勿重复操作', ErrorCode::BUSINESS_CONFLICT);
            }

            if (! $order->canCancel()) {
                throw new BusinessException(
                    sprintf('入库单当前状态[%s]不可作废', $order->status->label()),
                    ErrorCode::BUSINESS_CONFLICT,
                );
            }

            $order->status = InboundStatus::CANCELLED;
            if ($remark !== null && trim($remark) !== '') {
                $order->remark = trim($remark);
            }
            $order->save();
        });

        return $this->find($id, $user);
    }

    /**
     * C 组契约（§7.2）：采购到货生成已确认入库单并写库存与流水。
     *
     * @param  list<array{material_id: int, qty: string|float|int, unit_price?: string|null, remark?: string|null}>  $lines
     */
    public function createFromPurchase(PurchaseOrder $po, array $lines, int $warehouseId, User $user): InboundOrder
    {
        if ($lines === []) {
            throw new BusinessException('到货明细不能为空', ErrorCode::VALIDATION_FAILED);
        }

        return DB::transaction(function () use ($po, $lines, $warehouseId, $user): InboundOrder {
            $order = InboundOrder::query()->create([
                'order_no' => OrderNoGenerator::inbound(),
                'type' => InboundType::PURCHASE->value,
                'warehouse_id' => $warehouseId,
                'status' => InboundStatus::CONFIRMED->value,
                'supplier_id' => $po->supplier_id,
                'project_id' => $po->project_id,
                'purchase_order_id' => $po->id,
                'operator_id' => $user->id,
                'confirmed_by' => $user->id,
                'confirmed_at' => now(),
                'remark' => '采购到货：'.$po->order_no,
            ]);

            foreach ($lines as $line) {
                $materialId = (int) $line['material_id'];
                $qty = Qty::normalize($line['qty']);

                if (Qty::lte($qty, '0')) {
                    throw new BusinessException('到货数量必须大于 0', ErrorCode::VALIDATION_FAILED);
                }

                $order->items()->create([
                    'material_id' => $materialId,
                    'qty' => $qty,
                    'unit_price' => $line['unit_price'] ?? null,
                    'remark' => $line['remark'] ?? null,
                ]);

                $this->inventoryService->increase($materialId, $warehouseId, $qty, [
                    'biz_type' => BizType::PURCHASE_IN,
                    'biz_no' => $order->order_no,
                    'project_id' => $po->project_id,
                    'operator_id' => $user->id,
                    'remark' => ($line['remark'] ?? null) ?: ('采购单 '.$po->order_no.' 到货入库'),
                ]);
            }

            return $order->load(['warehouse', 'supplier', 'operator', 'items.material']);
        });
    }

    /**
     * 明细整体替换（草稿态）。
     *
     * @param  list<array<string, mixed>>  $items
     */
    private function syncItems(InboundOrder $order, array $items): void
    {
        $order->items()->delete();

        foreach ($items as $item) {
            $order->items()->create([
                'material_id' => (int) $item['material_id'],
                'qty' => Qty::normalize($item['qty']),
                'unit_price' => ($item['unit_price'] ?? null) !== '' ? $item['unit_price'] ?? null : null,
                'location_id' => (int) ($item['location_id'] ?? 0),
                'remark' => $item['remark'] ?? null,
            ]);
        }
    }

    private function lock(int $id): InboundOrder
    {
        /** @var InboundOrder|null $order */
        $order = InboundOrder::query()->whereKey($id)->lockForUpdate()->first();

        return $order ?? throw new BusinessException('入库单不存在', ErrorCode::NOT_FOUND);
    }

    /**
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

    private function intOrNull(BaseApiRequest $request, string $key): ?int
    {
        $value = $request->input($key);

        if ($value === null || $value === '' || is_array($value)) {
            return null;
        }

        return (int) $value;
    }
}
