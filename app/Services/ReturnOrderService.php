<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\BizType;
use App\Enums\ErrorCode;
use App\Enums\OutboundStatus;
use App\Enums\ReturnStatus;
use App\Exceptions\BusinessException;
use App\Http\Requests\BaseApiRequest;
use App\Http\Requests\ReturnOrder\ReturnOrderIndexRequest;
use App\Jobs\UpdateProjectConsumption;
use App\Models\InventoryTxn;
use App\Models\OutboundOrder;
use App\Models\Project;
use App\Models\ReturnOrder;
use App\Models\User;
use App\Support\OrderNoGenerator;
use App\Support\Qty;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * 项目退库单服务（A 组，《开发要求》5.2，docs/CONVENTIONS.md §7.3）。
 *
 * 状态机：DRAFT → CONFIRMED | CANCELLED。
 * 确认强校验：项目累计退库（良品+报废，含历史）≤ 项目累计出库；
 * 良品 increase(RETURN, related_txn_id=原 OUT 流水)，报废 recordScrap(SCRAP) 不动库存；
 * 确认后 dispatch UpdateProjectConsumption(afterCommit)；重复确认 → 40900。
 */
class ReturnOrderService
{
    public function __construct(
        private readonly InventoryService $inventoryService,
        private readonly OutboundOrderService $outboundOrderService,
    ) {}

    /**
     * 列表：分页 + 关键字 + 状态/项目/仓库 + 时间范围，数据权限过滤。
     */
    public function paginate(ReturnOrderIndexRequest $request, User $user): LengthAwarePaginator
    {
        $warehouseIds = $this->resolveWarehouseScope($request, $user);
        [$start, $end] = $request->dateRange();

        ['page' => $page, 'size' => $size] = $request->pagination();

        $outboundOrderId = $this->intOrNull($request, 'outbound_order_id');

        return ReturnOrder::query()
            ->ofWarehouses($warehouseIds)
            ->status($request->input('status'))
            ->keyword($request->keyword())
            ->ofProject($this->intOrNull($request, 'project_id'))
            ->when($outboundOrderId !== null && $outboundOrderId > 0, fn ($q) => $q->where('return_order.outbound_order_id', $outboundOrderId))
            ->betweenDates($start, $end)
            ->with(['project', 'warehouse', 'operator', 'confirmedBy', 'outboundOrder'])
            ->orderByDesc('return_order.id')
            ->paginate($size, ['*'], 'page', $page);
    }

    /**
     * 详情（含明细），越权 40301。
     */
    public function find(int $id, User $user): ReturnOrder
    {
        /** @var ReturnOrder $order */
        $order = ReturnOrder::query()
            ->with(['project', 'warehouse', 'outboundOrder', 'operator', 'confirmedBy', 'items.material'])
            ->findOrFail($id);

        $user->assertCanAccessWarehouse($order->warehouse_id);

        return $order;
    }

    /**
     * 创建草稿退库单（outbound_order_id 可空，遗留项 3）。
     *
     * @param  array<string, mixed>  $data  ReturnOrderStoreRequest::validated()
     */
    public function store(array $data, User $user): ReturnOrder
    {
        $user->assertCanAccessWarehouse($data['warehouse_id']);

        $project = Project::query()->findOrFail((int) $data['project_id']);
        $this->assertSourceOutbound($project, $data['outbound_order_id'] ?? null);

        return DB::transaction(function () use ($data, $project, $user): ReturnOrder {
            $order = ReturnOrder::query()->create([
                'order_no' => OrderNoGenerator::returnOrder(),
                'project_id' => $project->id,
                'outbound_order_id' => $data['outbound_order_id'] ?? null,
                'warehouse_id' => (int) $data['warehouse_id'],
                'status' => ReturnStatus::DRAFT->value,
                'operator_id' => $user->id,
                'remark' => $data['remark'] ?? null,
            ]);

            $this->syncItems($order, $data['items'] ?? []);

            return $order->load(['project', 'warehouse', 'outboundOrder', 'operator', 'items.material']);
        });
    }

    /**
     * 修改草稿（项目不可改，明细整体替换）。
     *
     * @param  array<string, mixed>  $data
     */
    public function update(int $id, array $data, User $user): ReturnOrder
    {
        return DB::transaction(function () use ($id, $data, $user): ReturnOrder {
            $order = $this->lock($id);

            if (! $order->isEditable()) {
                throw new BusinessException(
                    sprintf('退库单当前状态[%s]不可修改，仅草稿可编辑', $order->status->label()),
                    ErrorCode::BUSINESS_CONFLICT,
                );
            }

            $user->assertCanAccessWarehouse($data['warehouse_id']);

            $project = Project::query()->findOrFail($order->project_id);
            $this->assertSourceOutbound($project, $data['outbound_order_id'] ?? null);

            $order->warehouse_id = (int) $data['warehouse_id'];
            $order->outbound_order_id = $data['outbound_order_id'] ?? null;
            $order->remark = $data['remark'] ?? null;
            $order->save();

            $this->syncItems($order, $data['items'] ?? []);

            return $order->load(['project', 'warehouse', 'outboundOrder', 'operator', 'items.material']);
        });
    }

    /**
     * 确认退库：累计校验 + 良品入库(RETURN) + 报废流水(SCRAP) + 消耗汇总 Job。
     */
    public function confirm(int $id, User $user): ReturnOrder
    {
        DB::transaction(function () use ($id, $user): void {
            $order = $this->lock($id);
            $user->assertCanAccessWarehouse($order->warehouse_id);

            if ($order->isConfirmed()) {
                throw new BusinessException('退库单已确认，请勿重复确认', ErrorCode::BUSINESS_CONFLICT);
            }

            if (! $order->canConfirm()) {
                throw new BusinessException(
                    sprintf('退库单当前状态[%s]不可确认', $order->status->label()),
                    ErrorCode::BUSINESS_CONFLICT,
                );
            }

            $items = $order->items()->with('material')->get();
            if ($items->isEmpty()) {
                throw new BusinessException('退库单没有明细，无法确认', ErrorCode::BUSINESS_CONFLICT);
            }

            $projectId = (int) $order->project_id;
            $issued = $this->outboundOrderService->issuedByMaterial($projectId);
            $returned = $this->outboundOrderService->returnedByMaterial($projectId);
            $deltas = [];

            foreach ($items as $item) {
                $materialId = (int) $item->material_id;
                $goodQty = Qty::normalize($item->good_qty);
                $scrapQty = Qty::normalize($item->scrap_qty);
                $total = Qty::add($goodQty, $scrapQty);

                if (Qty::lte($total, '0')) {
                    throw new BusinessException(
                        sprintf('物料[%s]退库数量必须大于 0', $item->material?->code ?? $materialId),
                        ErrorCode::VALIDATION_FAILED,
                    );
                }

                // 强校验：项目累计退库（良品+报废，含历史）≤ 项目累计出库（§7.3）
                $alreadyReturned = Qty::add(
                    $returned[$materialId]['good'] ?? Qty::zero(),
                    $returned[$materialId]['scrap'] ?? Qty::zero(),
                );
                $outQty = $issued[$materialId] ?? Qty::zero();

                if (Qty::gt(Qty::add($alreadyReturned, $total), $outQty)) {
                    throw new BusinessException(
                        sprintf(
                            '物料[%s]退库超量：项目累计出库 %s，已退 %s，本次 %s',
                            $item->material?->code ?? $materialId,
                            $outQty,
                            $alreadyReturned,
                            $total,
                        ),
                        ErrorCode::BUSINESS_CONFLICT,
                    );
                }

                $relatedTxnId = $this->findRelatedOutTxnId($order, $materialId);

                if (Qty::isPositive($goodQty)) {
                    $this->inventoryService->increase($materialId, $order->warehouse_id, $goodQty, [
                        'biz_type' => BizType::RETURN,
                        'biz_no' => $order->order_no,
                        'project_id' => $projectId,
                        'related_txn_id' => $relatedTxnId,
                        'location_id' => $item->location_id,
                        'operator_id' => $user->id,
                        'remark' => '退库良品入库',
                    ]);
                }

                if (Qty::isPositive($scrapQty)) {
                    $this->inventoryService->recordScrap($materialId, $order->warehouse_id, $scrapQty, [
                        'biz_no' => $order->order_no,
                        'project_id' => $projectId,
                        'related_txn_id' => $relatedTxnId,
                        'location_id' => $item->location_id,
                        'operator_id' => $user->id,
                        'remark' => '退库报废',
                    ]);
                }

                $deltas[$materialId]['returned'] = Qty::add($deltas[$materialId]['returned'] ?? Qty::zero(), $goodQty);
                $deltas[$materialId]['scrap'] = Qty::add($deltas[$materialId]['scrap'] ?? Qty::zero(), $scrapQty);

                // 同单多行同物料时累计口径同步推进
                $returned[$materialId]['good'] = Qty::add($returned[$materialId]['good'] ?? Qty::zero(), $goodQty);
                $returned[$materialId]['scrap'] = Qty::add($returned[$materialId]['scrap'] ?? Qty::zero(), $scrapQty);
            }

            $order->status = ReturnStatus::CONFIRMED;
            $order->confirmed_by = $user->id;
            $order->confirmed_at = now();
            $order->save();

            // 异步消耗统计（事务提交后执行，§7.2）
            UpdateProjectConsumption::dispatch($projectId, $deltas)->afterCommit();
        });

        return $this->find($id, $user);
    }

    /**
     * 取消：仅草稿可取消。
     */
    public function cancel(int $id, User $user, ?string $remark = null): ReturnOrder
    {
        DB::transaction(function () use ($id, $user, $remark): void {
            $order = $this->lock($id);
            $user->assertCanAccessWarehouse($order->warehouse_id);

            if ($order->isCancelled()) {
                throw new BusinessException('退库单已取消，请勿重复操作', ErrorCode::BUSINESS_CONFLICT);
            }

            if (! $order->canCancel()) {
                throw new BusinessException(
                    sprintf('退库单当前状态[%s]不可取消', $order->status->label()),
                    ErrorCode::BUSINESS_CONFLICT,
                );
            }

            $order->status = ReturnStatus::CANCELLED;
            if ($remark !== null && trim($remark) !== '') {
                $order->remark = trim($remark);
            }
            $order->save();
        });

        return $this->find($id, $user);
    }

    // ---------- 内部 ----------

    /**
     * related_txn_id：关联领料单时取该单该物料的 OUT 流水；否则取项目该物料最近一条 OUT（遗留项 3）。
     */
    private function findRelatedOutTxnId(ReturnOrder $order, int $materialId): ?int
    {
        if ($order->hasSourceOutbound()) {
            $source = $order->outboundOrder ?? OutboundOrder::query()->find($order->outbound_order_id);

            if ($source !== null) {
                $txnId = InventoryTxn::query()
                    ->where('biz_type', BizType::OUT->value)
                    ->where('biz_no', $source->order_no)
                    ->where('material_id', $materialId)
                    ->orderByDesc('id')
                    ->value('id');

                if ($txnId !== null) {
                    return (int) $txnId;
                }
            }
        }

        $txnId = InventoryTxn::query()
            ->where('biz_type', BizType::OUT->value)
            ->where('project_id', $order->project_id)
            ->where('material_id', $materialId)
            ->orderByDesc('id')
            ->value('id');

        return $txnId !== null ? (int) $txnId : null;
    }

    /**
     * 关联领料单校验：必须同项目且已确认出库。
     */
    private function assertSourceOutbound(Project $project, mixed $outboundOrderId): void
    {
        if ($outboundOrderId === null || $outboundOrderId === '') {
            return;
        }

        $source = OutboundOrder::query()->find((int) $outboundOrderId);

        if ($source === null) {
            throw new BusinessException('关联的领料单不存在', ErrorCode::VALIDATION_FAILED);
        }

        if ((int) $source->project_id !== (int) $project->id) {
            throw new BusinessException('关联领料单与退库项目不一致', ErrorCode::VALIDATION_FAILED);
        }

        if ($source->status !== OutboundStatus::CONFIRMED) {
            throw new BusinessException('仅已确认出库的领料单可关联退库', ErrorCode::BUSINESS_CONFLICT);
        }
    }

    /**
     * 明细整体替换：qty = good_qty + scrap_qty（服务端计算）。
     *
     * @param  list<array<string, mixed>>  $items
     */
    private function syncItems(ReturnOrder $order, array $items): void
    {
        if ($items === []) {
            throw new BusinessException('退库明细不能为空', ErrorCode::VALIDATION_FAILED);
        }

        $order->items()->delete();

        foreach ($items as $item) {
            $goodQty = Qty::normalize($item['good_qty'] ?? 0);
            $scrapQty = Qty::normalize($item['scrap_qty'] ?? 0);
            $total = Qty::add($goodQty, $scrapQty);

            if (Qty::lte($total, '0')) {
                throw new BusinessException('每行退库数量（良品+报废）必须大于 0', ErrorCode::VALIDATION_FAILED);
            }

            $order->items()->create([
                'material_id' => (int) $item['material_id'],
                'qty' => $total,
                'good_qty' => $goodQty,
                'scrap_qty' => $scrapQty,
                'location_id' => (int) ($item['location_id'] ?? 0),
                'remark' => $item['remark'] ?? null,
            ]);
        }
    }

    private function lock(int $id): ReturnOrder
    {
        /** @var ReturnOrder|null $order */
        $order = ReturnOrder::query()->whereKey($id)->lockForUpdate()->first();

        return $order ?? throw new BusinessException('退库单不存在', ErrorCode::NOT_FOUND);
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
