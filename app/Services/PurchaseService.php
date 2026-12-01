<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\BizType;
use App\Enums\BomItemSource;
use App\Enums\ErrorCode;
use App\Enums\PurchaseStatus;
use App\Exceptions\BusinessException;
use App\Jobs\UpdateProjectConsumption;
use App\Models\InboundOrder;
use App\Models\Project;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\OrderNoGenerator;
use App\Support\Qty;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * 采购服务（《开发要求》4.4 / 5.4，docs/CONVENTIONS.md 7.2 跨模块契约 + 7.3 直发规则）。
 *
 * 状态机：DRAFT → ORDERED → PARTIAL → RECEIVED，DRAFT/ORDERED 可 CANCELLED。
 * 到货登记：
 *  - mode=WAREHOUSE：调用 A 组契约 InboundOrderService::createFromPurchase() 生成已确认入库单并增库存；
 *  - mode=DIRECT   ：InventoryService::recordDirectOut()（不动 inventory）+ UpdateProjectConsumption(direct 增量)；
 *    必须有 project_id 且 config('wms.features.direct_delivery') 为真。
 * 两种模式都累计 purchase_order_item.received_qty，并按累计量刷新单据状态；超量到货 40900。
 */
class PurchaseService
{
    public function __construct(private readonly InventoryService $inventory) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<PurchaseOrder>
     */
    public function paginate(array $filters, int $page = 1, int $size = 20): LengthAwarePaginator
    {
        return PurchaseOrder::query()
            ->keyword($filters['keyword'] ?? null)
            ->status($filters['status'] ?? null)
            ->ofSupplier(isset($filters['supplier_id']) ? (int) $filters['supplier_id'] : null)
            ->ofProject(isset($filters['project_id']) ? (int) $filters['project_id'] : null)
            ->betweenDates($filters['start_date'] ?? null, $filters['end_date'] ?? null)
            ->with(['supplier:id,code,name', 'project:id,code,name', 'createdBy:id,name,username'])
            ->withCount('items')
            ->withSum('items as ordered_qty', 'qty')
            ->withSum('items as received_total_qty', 'received_qty')
            ->orderByDesc('purchase_order.id')
            ->paginate(perPage: $size, page: $page);
    }

    public function find(int|string $id): PurchaseOrder
    {
        $key = (int) $id;

        $order = $key > 0 ? PurchaseOrder::query()->with($this->relations())->find($key) : null;

        if ($order === null) {
            throw new BusinessException(sprintf('采购单[%s]不存在', (string) $id), ErrorCode::NOT_FOUND);
        }

        return $order;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, User $user): PurchaseOrder
    {
        $status = PurchaseStatus::tryFromOrNull($data['status'] ?? null) ?? PurchaseStatus::DRAFT;

        if (! in_array($status, [PurchaseStatus::DRAFT, PurchaseStatus::ORDERED], true)) {
            throw new BusinessException('新建采购单状态只能是 DRAFT 或 ORDERED', ErrorCode::BUSINESS_CONFLICT);
        }

        $items = $data['items'] ?? [];

        if (! is_array($items) || $items === []) {
            throw new BusinessException('采购单明细不能为空', ErrorCode::VALIDATION_FAILED);
        }

        return DB::transaction(function () use ($data, $items, $status, $user): PurchaseOrder {
            try {
                $order = PurchaseOrder::query()->create([
                    'order_no' => OrderNoGenerator::purchase(),
                    'supplier_id' => $data['supplier_id'] ?? null,
                    'project_id' => $data['project_id'] ?? null,
                    'status' => $status->value,
                    'ordered_at' => $data['ordered_at'] ?? ($status === PurchaseStatus::ORDERED ? now()->toDateString() : null),
                    'expected_at' => $data['expected_at'] ?? null,
                    'created_by' => $user->id,
                    'remark' => $data['remark'] ?? null,
                ]);
            } catch (QueryException $e) {
                if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                    throw new BusinessException('采购单号重复，请重试', ErrorCode::BUSINESS_CONFLICT);
                }

                throw $e;
            }

            $this->syncItems($order, $items);

            return $order->refresh()->load($this->relations());
        });
    }

    /**
     * 修改：仅 DRAFT 可改；可顺带把状态推进到 ORDERED。
     *
     * @param  array<string, mixed>  $data
     */
    public function update(PurchaseOrder $order, array $data): PurchaseOrder
    {
        if (! $order->isDraft()) {
            throw new BusinessException(
                sprintf('只有草稿状态的采购单可修改，当前状态[%s]', $order->status instanceof PurchaseStatus ? $order->status->label() : (string) $order->status),
                ErrorCode::BUSINESS_CONFLICT,
            );
        }

        $target = PurchaseStatus::tryFromOrNull($data['status'] ?? null) ?? PurchaseStatus::DRAFT;

        if (! in_array($target, [PurchaseStatus::DRAFT, PurchaseStatus::ORDERED], true)) {
            throw new BusinessException('采购单状态只能从 DRAFT 流转到 ORDERED（到货由 receive 接口推进）', ErrorCode::BUSINESS_CONFLICT);
        }

        return DB::transaction(function () use ($order, $data, $target): PurchaseOrder {
            foreach (['supplier_id', 'project_id', 'ordered_at', 'expected_at', 'remark'] as $field) {
                if (array_key_exists($field, $data)) {
                    $order->{$field} = $data[$field];
                }
            }

            if ($target === PurchaseStatus::ORDERED) {
                $order->status = PurchaseStatus::ORDERED->value;

                if (empty($order->ordered_at)) {
                    $order->ordered_at = now()->toDateString();
                }
            }

            $order->save();

            if (array_key_exists('items', $data)) {
                $items = $data['items'];

                if (! is_array($items) || $items === []) {
                    throw new BusinessException('采购单明细不能为空', ErrorCode::VALIDATION_FAILED);
                }

                $this->syncItems($order, $items);
            }

            return $order->refresh()->load($this->relations());
        });
    }

    /**
     * 取消：DRAFT / ORDERED 可取消；已发生到货（PARTIAL/RECEIVED）不可取消。
     */
    public function cancel(PurchaseOrder $order, ?string $remark = null): PurchaseOrder
    {
        if (! in_array($order->status, [PurchaseStatus::DRAFT, PurchaseStatus::ORDERED], true)) {
            throw new BusinessException(
                sprintf('当前状态[%s]的采购单不可取消（已发生到货后只能冲正）', $order->status instanceof PurchaseStatus ? $order->status->label() : (string) $order->status),
                ErrorCode::BUSINESS_CONFLICT,
            );
        }

        $order->status = PurchaseStatus::CANCELLED->value;

        if (trim((string) $remark) !== '') {
            $order->remark = trim((string) $remark);
        }

        $order->save();

        return $order->refresh()->load($this->relations());
    }

    /**
     * 到货登记（WAREHOUSE / DIRECT）。
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function receive(PurchaseOrder $order, array $data, User $user): array
    {
        if (! $order->canReceive()) {
            throw new BusinessException(
                sprintf('当前状态[%s]不允许登记到货（需先下单 ORDERED）', $order->status instanceof PurchaseStatus ? $order->status->label() : (string) $order->status),
                ErrorCode::BUSINESS_CONFLICT,
            );
        }

        $mode = strtoupper(trim((string) ($data['mode'] ?? '')));
        $lines = $this->resolveReceiveLines($order, $data['items'] ?? []);

        return match ($mode) {
            'DIRECT' => $this->receiveDirect($order, $lines, $data, $user),
            'WAREHOUSE' => $this->receiveWarehouse($order, $lines, $data, $user),
            default => throw new BusinessException('到货方式（mode）只能是 WAREHOUSE 或 DIRECT', ErrorCode::VALIDATION_FAILED),
        };
    }

    // ---------- 到货分支 ----------

    /**
     * @param  list<array<string, mixed>>  $lines
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function receiveWarehouse(PurchaseOrder $order, array $lines, array $data, User $user): array
    {
        // 入库模式忽略请求体里的 project_id：入库单的项目归属由采购单自身决定（A 组契约内取 $po->project_id）
        $warehouseId = (int) ($data['warehouse_id'] ?? 0);

        if ($warehouseId <= 0) {
            throw new BusinessException('入库模式（mode=WAREHOUSE）必须指定 warehouse_id', ErrorCode::VALIDATION_FAILED);
        }

        if (Warehouse::query()->whereKey($warehouseId)->where('warehouse.status', 1)->doesntExist()) {
            throw new BusinessException(sprintf('仓库[%d]不存在或已停用', $warehouseId), ErrorCode::NOT_FOUND);
        }

        // 数据权限：越权仓库 40301（路由未挂 warehouse.access，服务层兜底）
        $user->assertCanAccessWarehouse($warehouseId);

        $apiLines = array_map(static fn (array $line): array => [
            'material_id' => (int) $line['item']->material_id,
            'qty' => $line['qty'],
            'unit_price' => $line['unit_price'],
            'remark' => $line['remark'] ?? ($data['remark'] ?? null),
        ], $lines);

        /** @var array<string, mixed> $result */
        $result = DB::transaction(function () use ($order, $lines, $apiLines, $warehouseId, $user): array {
            // A 组契约（docs/CONVENTIONS.md 7.2）：内部一个事务完成入库单 + InventoryService::increase()
            $inbound = app(InboundOrderService::class)->createFromPurchase($order, $apiLines, $warehouseId, $user);

            $this->applyReceivedQty($order, $lines);

            return [
                'inbound_order_id' => $inbound instanceof InboundOrder ? (int) $inbound->id : null,
                'inbound_order_no' => $inbound instanceof InboundOrder ? (string) $inbound->order_no : null,
            ];
        });

        return [
            'mode' => 'WAREHOUSE',
            'warehouse_id' => $warehouseId,
            'project_id' => $order->project_id === null ? null : (int) $order->project_id,
            'purchase_order' => $order->refresh()->load($this->relations()),
            'received_items' => $this->receivedPayload($lines),
        ] + $result;
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function receiveDirect(PurchaseOrder $order, array $lines, array $data, User $user): array
    {
        if (! (bool) config('wms.features.direct_delivery')) {
            throw new BusinessException('采购直发功能未启用（config: wms.features.direct_delivery）', ErrorCode::BUSINESS_CONFLICT);
        }

        // 直发项目：优先取请求体，缺省回退采购单自身的 project_id；两者皆空 → 40001
        $projectId = (int) ($data['project_id'] ?? 0) > 0 ? (int) $data['project_id'] : (int) ($order->project_id ?? 0);

        if ($projectId <= 0) {
            throw new BusinessException('直发必须指定项目（project_id 或采购单关联的 project_id）', ErrorCode::VALIDATION_FAILED);
        }

        $project = Project::query()->find($projectId);

        if ($project === null) {
            throw new BusinessException(sprintf('直发项目[%d]不存在', $projectId), ErrorCode::NOT_FOUND);
        }

        if (! $project->allowsBusiness()) {
            throw new BusinessException(sprintf('项目[%s]已关闭，不可直发到货', $project->code), ErrorCode::BUSINESS_CONFLICT);
        }

        $deltas = [];

        DB::transaction(function () use ($order, $lines, $projectId, $user, &$deltas): void {
            foreach ($lines as $line) {
                $materialId = (int) $line['item']->material_id;

                // 直发不动 inventory，只写 DIRECT_OUT 流水（docs/CONVENTIONS.md 7.3）
                $this->inventory->recordDirectOut($materialId, $line['qty'], [
                    'biz_type' => BizType::DIRECT_OUT->value,
                    'biz_no' => $order->order_no,
                    'project_id' => $projectId,
                    'operator_id' => $user->id,
                    'remark' => $line['remark'] ?? '采购直发到货',
                ]);

                $deltas[$materialId]['direct'] = Qty::add($deltas[$materialId]['direct'] ?? Qty::ZERO, $line['qty']);
            }

            $this->applyReceivedQty($order, $lines);
        });

        // 事务提交后异步累计 direct_qty（Job 内部 afterCommit=true）
        UpdateProjectConsumption::dispatch($projectId, $deltas)->afterCommit();

        return [
            'mode' => 'DIRECT',
            'warehouse_id' => null,
            'project_id' => $projectId,
            'inbound_order_id' => null,
            'inbound_order_no' => null,
            'purchase_order' => $order->refresh()->load($this->relations()),
            'received_items' => $this->receivedPayload($lines),
        ];
    }

    // ---------- 内部 ----------

    /**
     * 解析并校验到货明细：定位采购行、校验数量、拦截超量到货（含同一请求内多行累计）。
     *
     * @return list<array{item: PurchaseOrderItem, qty: string, unit_price: string|null, remark: string|null}>
     */
    private function resolveReceiveLines(PurchaseOrder $order, mixed $items): array
    {
        if (! is_array($items) || $items === []) {
            throw new BusinessException('到货明细不能为空', ErrorCode::VALIDATION_FAILED);
        }

        $orderItems = $order->items()->get();
        $byId = $orderItems->keyBy(static fn (PurchaseOrderItem $item): int => (int) $item->id);
        $byMaterial = [];

        foreach ($orderItems as $item) {
            $byMaterial[(int) $item->material_id][] = $item;
        }

        $lines = [];
        $pending = [];

        foreach ($items as $row) {
            if (! is_array($row)) {
                throw new BusinessException('到货明细格式不正确', ErrorCode::VALIDATION_FAILED);
            }

            $itemId = (int) ($row['purchase_order_item_id'] ?? 0);
            $materialId = (int) ($row['material_id'] ?? 0);

            if ($itemId > 0) {
                $target = $byId->get($itemId);

                if ($target === null) {
                    throw new BusinessException(sprintf('采购单明细[%d]不属于采购单[%s]', $itemId, $order->order_no), ErrorCode::NOT_FOUND);
                }
            } elseif ($materialId > 0) {
                $matches = $byMaterial[$materialId] ?? [];

                if ($matches === []) {
                    throw new BusinessException(sprintf('采购单[%s]不包含物料[%d]', $order->order_no, $materialId), ErrorCode::NOT_FOUND);
                }

                if (count($matches) > 1) {
                    throw new BusinessException('同一物料存在多行采购明细，请改用 purchase_order_item_id 指定', ErrorCode::VALIDATION_FAILED);
                }

                $target = $matches[0];
            } else {
                throw new BusinessException('到货明细必须提供 purchase_order_item_id 或 material_id', ErrorCode::VALIDATION_FAILED);
            }

            $qty = Qty::normalize($row['qty'] ?? 0);

            if (Qty::lte($qty, '0')) {
                throw new BusinessException('到货数量必须大于 0', ErrorCode::VALIDATION_FAILED);
            }

            $batch = $pending[(int) $target->id] ?? Qty::ZERO;
            $received = Qty::add(Qty::add($target->received_qty, $batch), $qty);

            if (Qty::gt($received, $target->qty)) {
                throw new BusinessException(
                    sprintf(
                        '物料[%s]超量到货：采购 %s，已累计到货 %s（含本次其它行 %s），本次 %s，最多还可到货 %s',
                        $target->material?->code ?? ('#'.$target->material_id),
                        Qty::normalize($target->qty),
                        Qty::normalize($target->received_qty),
                        $batch,
                        $qty,
                        Qty::sub($target->qty, Qty::add($target->received_qty, $batch)),
                    ),
                    ErrorCode::BUSINESS_CONFLICT,
                    [
                        'purchase_order_item_id' => (int) $target->id,
                        'material_id' => (int) $target->material_id,
                        'qty' => Qty::normalize($target->qty),
                        'received_qty' => Qty::normalize($target->received_qty),
                        'request_qty' => $qty,
                    ],
                );
            }

            $pending[(int) $target->id] = Qty::add($batch, $qty);

            $lines[] = [
                'item' => $target,
                'qty' => $qty,
                'unit_price' => $this->moneyOrNull($row['unit_price'] ?? null),
                'remark' => isset($row['remark']) ? (string) $row['remark'] : null,
            ];
        }

        return $lines;
    }

    /**
     * 累计 received_qty + 按累计量刷新采购单状态（PARTIAL / RECEIVED）。
     *
     * @param  list<array<string, mixed>>  $lines
     */
    private function applyReceivedQty(PurchaseOrder $order, array $lines): void
    {
        foreach ($lines as $line) {
            /** @var PurchaseOrderItem $item */
            $item = $line['item'];
            $item->received_qty = Qty::add($item->received_qty, $line['qty']);

            if ($line['unit_price'] !== null) {
                $item->unit_price = $line['unit_price'];
            }

            $item->save();
        }

        $this->refreshStatus($order);
    }

    private function refreshStatus(PurchaseOrder $order): void
    {
        $items = $order->items()->get();
        $totalReceived = Qty::ZERO;
        $allReceived = true;

        foreach ($items as $item) {
            $totalReceived = Qty::add($totalReceived, $item->received_qty);

            if (! $item->isFullyReceived()) {
                $allReceived = false;
            }
        }

        $next = match (true) {
            $items->isEmpty() => $order->status,
            $allReceived => PurchaseStatus::RECEIVED,
            Qty::gt($totalReceived, '0') => PurchaseStatus::PARTIAL,
            default => PurchaseStatus::ORDERED,
        };

        if ($next !== $order->status) {
            $order->status = $next->value;
            $order->save();
        }
    }

    /**
     * 整单替换明细（仅草稿态调用）。
     *
     * @param  array<int, array<string, mixed>>  $items
     */
    private function syncItems(PurchaseOrder $order, array $items): void
    {
        PurchaseOrderItem::query()->where('order_id', $order->id)->delete();

        $now = now();
        $rows = [];

        foreach ($items as $item) {
            $rows[] = [
                'order_id' => $order->id,
                'material_id' => (int) $item['material_id'],
                'qty' => Qty::normalize($item['qty'] ?? 0),
                'received_qty' => Qty::ZERO,
                'unit_price' => $this->moneyOrNull($item['unit_price'] ?? null),
                'source' => (string) ($item['source'] ?? BomItemSource::WAREHOUSE->value),
                'remark' => $item['remark'] ?? null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($rows !== []) {
            PurchaseOrderItem::query()->insert($rows);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return list<array<string, mixed>>
     */
    private function receivedPayload(array $lines): array
    {
        $payload = [];

        foreach ($lines as $line) {
            /** @var PurchaseOrderItem $item */
            $item = $line['item'];

            $payload[] = [
                'purchase_order_item_id' => (int) $item->id,
                'material_id' => (int) $item->material_id,
                'material_code' => $item->material?->code,
                'material_name' => $item->material?->name,
                'unit' => $item->material?->unit,
                'received_qty' => $line['qty'],
                'order_qty' => Qty::normalize($item->qty),
                'total_received_qty' => Qty::normalize($item->received_qty),
                'unreceived_qty' => Qty::sub($item->qty, $item->received_qty),
                'outstanding_qty' => Qty::sub($item->qty, $item->received_qty),
                'unit_price' => $line['unit_price'],
            ];
        }

        return $payload;
    }

    /**
     * @return list<string>
     */
    private function relations(): array
    {
        return ['items.material', 'supplier:id,code,name', 'project:id,code,name', 'createdBy:id,name,username'];
    }

    private function moneyOrNull(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return Qty::mul($value, 1, 2);
    }
}
