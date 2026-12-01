<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\BizType;
use App\Enums\ErrorCode;
use App\Exceptions\BusinessException;
use App\Models\Inventory;
use App\Models\InventoryTxn;
use App\Models\User;
use App\Support\Qty;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * 库存核心服务（《开发要求》7.3 / 十一）。
 *
 * 铁律：
 *  1. inventory（冗余汇总）与 inventory_txn（唯一真相）必须在同一事务内双写，禁止只改 inventory；
 *  2. lockForUpdate() 必须在事务内；
 *  3. 事务内禁止慢操作（文件、HTTP、消息）——统计更新一律通过队列 Job 在事务提交后执行；
 *  4. 退库 change_qty 为正，related_txn_id 指向原出库流水；
 *  5. DIRECT_OUT / SCRAP 不经过 inventory（before=after=0），对账时排除这两类。
 */
class InventoryService
{
    /**
     * 会影响 inventory.qty 的流水类型（对账口径）。
     */
    public const AFFECTING_BIZ_TYPES = [
        'PURCHASE_IN', 'OUT', 'RETURN', 'TRANSFER', 'ADJUST',
    ];

    /**
     * 不影响库存、只记录业务消耗的类型。
     */
    public const NON_AFFECTING_BIZ_TYPES = ['DIRECT_OUT', 'SCRAP'];

    /**
     * 入库（增加库存）。
     *
     * @param  array{biz_type?: BizType|string, biz_no?: string|null, project_id?: int|null, bom_version_id?: int|null, related_txn_id?: int|null, location_id?: int, remark?: string|null, operator_id?: int|null}  $meta
     */
    public function increase(int $materialId, int $warehouseId, string|float|int $qty, array $meta = []): InventoryTxn
    {
        $qty = Qty::normalize($qty);

        if (Qty::lte($qty, '0')) {
            throw new BusinessException('入库数量必须大于 0', ErrorCode::VALIDATION_FAILED);
        }

        return $this->write($materialId, $warehouseId, $qty, $meta + ['biz_type' => BizType::PURCHASE_IN->value], true);
    }

    /**
     * 出库（扣减库存）。库存不足抛 40900。
     */
    public function decrease(int $materialId, int $warehouseId, string|float|int $qty, array $meta = []): InventoryTxn
    {
        $qty = Qty::normalize($qty);

        if (Qty::lte($qty, '0')) {
            throw new BusinessException('出库数量必须大于 0', ErrorCode::VALIDATION_FAILED);
        }

        return $this->write($materialId, $warehouseId, Qty::neg($qty), $meta + ['biz_type' => BizType::OUT->value], true);
    }

    /**
     * 库存调整（正负皆可），biz_type = ADJUST。
     */
    public function adjust(int $materialId, int $warehouseId, string|float|int $delta, array $meta = []): InventoryTxn
    {
        $delta = Qty::normalize($delta);

        if (Qty::eq($delta, '0')) {
            throw new BusinessException('调整数量不能为 0', ErrorCode::VALIDATION_FAILED);
        }

        return $this->write($materialId, $warehouseId, $delta, $meta + ['biz_type' => BizType::ADJUST->value], true);
    }

    /**
     * 报废：不动 inventory，只写 SCRAP 流水（数量已随出库离库）。
     */
    public function recordScrap(int $materialId, int $warehouseId, string|float|int $qty, array $meta = []): InventoryTxn
    {
        $qty = Qty::normalize($qty);

        if (Qty::lte($qty, '0')) {
            throw new BusinessException('报废数量必须大于 0', ErrorCode::VALIDATION_FAILED);
        }

        return $this->write($materialId, $warehouseId, Qty::neg($qty), $meta + ['biz_type' => BizType::SCRAP->value], false);
    }

    /**
     * 采购直发：不经过 inventory，写 DIRECT_OUT 流水，计入项目 direct_qty。
     */
    public function recordDirectOut(int $materialId, string|float|int $qty, array $meta = []): InventoryTxn
    {
        $qty = Qty::normalize($qty);

        if (Qty::lte($qty, '0')) {
            throw new BusinessException('直发数量必须大于 0', ErrorCode::VALIDATION_FAILED);
        }

        if (empty($meta['project_id'])) {
            throw new BusinessException('直发流水必须关联项目', ErrorCode::VALIDATION_FAILED);
        }

        // 直发不落仓库库存：warehouse_id 允许为空（inventory_txn.warehouse_id 可空）
        return $this->write(
            $materialId,
            isset($meta['warehouse_id']) ? (int) $meta['warehouse_id'] : null,
            Qty::neg($qty),
            $meta + ['biz_type' => BizType::DIRECT_OUT->value],
            false,
        );
    }

    /**
     * 当前可用库存（qty - locked_qty）。
     */
    public function availableQty(int $materialId, int $warehouseId, int $locationId = 0): string
    {
        $inventory = $this->findRow($materialId, $warehouseId, $locationId);

        if ($inventory === null) {
            return '0.000';
        }

        return Qty::sub($inventory->qty, $inventory->locked_qty);
    }

    public function onHandQty(int $materialId, int $warehouseId, int $locationId = 0): string
    {
        return Qty::normalize($this->findRow($materialId, $warehouseId, $locationId)?->qty ?? '0');
    }

    /**
     * 断言库存充足，不足抛业务异常（供确认出库前置校验，最终仍以事务内行锁结果为准）。
     */
    public function assertSufficient(int $materialId, int $warehouseId, string|float|int $qty, string $materialCode = ''): void
    {
        if (Qty::lt($this->onHandQty($materialId, $warehouseId), Qty::normalize($qty))) {
            throw new BusinessException(
                sprintf('库存不足：%s 需要 %s，当前 %s', $materialCode !== '' ? $materialCode : "物料#{$materialId}", Qty::normalize($qty), $this->onHandQty($materialId, $warehouseId)),
                ErrorCode::BUSINESS_CONFLICT,
            );
        }
    }

    public function findRow(int $materialId, int $warehouseId, int $locationId = 0): ?Inventory
    {
        return Inventory::query()
            ->where('material_id', $materialId)
            ->where('warehouse_id', $warehouseId)
            ->where('location_id', $locationId)
            ->first();
    }

    /**
     * 核心写入：事务 + 行锁 + 双写。$touchInventory=false 时只写流水（DIRECT_OUT / SCRAP）。
     *
     * @param  string  $signedQty  带符号变动量（正入负出）
     * @param  array<string, mixed>  $meta
     */
    protected function write(int $materialId, ?int $warehouseId, string $signedQty, array $meta, bool $touchInventory): InventoryTxn
    {
        $bizType = $meta['biz_type'] instanceof BizType ? $meta['biz_type']->value : (string) $meta['biz_type'];
        $locationId = (int) ($meta['location_id'] ?? 0);

        if ($touchInventory && ($warehouseId === null || $warehouseId <= 0)) {
            throw new BusinessException('库存变动必须指定有效仓库', ErrorCode::VALIDATION_FAILED);
        }

        return DB::transaction(function () use ($materialId, $warehouseId, $signedQty, $meta, $touchInventory, $bizType, $locationId) {
            $before = '0.000';
            $after = '0.000';

            if ($touchInventory) {
                $inventory = $this->lockOrCreate($materialId, $warehouseId, $locationId);
                $before = Qty::normalize($inventory->qty);
                $after = Qty::add($before, $signedQty);

                if (Qty::lt($after, '0')) {
                    throw new BusinessException(
                        sprintf('库存不足：物料#%d 于仓库#%d 现有 %s，本次需要 %s', $materialId, $warehouseId, $before, Qty::abs($signedQty)),
                        ErrorCode::BUSINESS_CONFLICT,
                    );
                }

                $inventory->qty = $after;
                $inventory->version = (int) $inventory->version + 1;
                $inventory->save();
            }

            return InventoryTxn::query()->create([
                'biz_type' => $bizType,
                'biz_no' => $meta['biz_no'] ?? null,
                'material_id' => $materialId,
                'warehouse_id' => $warehouseId,
                'location_id' => $locationId,
                'change_qty' => $signedQty,
                'before_qty' => $before,
                'after_qty' => $after,
                'project_id' => $meta['project_id'] ?? null,
                'bom_version_id' => $meta['bom_version_id'] ?? null,
                'related_txn_id' => $meta['related_txn_id'] ?? null,
                'operator_id' => $meta['operator_id'] ?? (auth()->user() instanceof User ? auth()->id() : null),
                'remark' => $meta['remark'] ?? null,
            ]);
        });
    }

    /**
     * 取行锁；行不存在则创建后再取锁（并发下靠唯一索引兜底重试）。
     */
    protected function lockOrCreate(int $materialId, int $warehouseId, int $locationId): Inventory
    {
        $attempt = 0;

        while (true) {
            $inventory = Inventory::query()
                ->where('material_id', $materialId)
                ->where('warehouse_id', $warehouseId)
                ->where('location_id', $locationId)
                ->lockForUpdate()
                ->first();

            if ($inventory !== null) {
                return $inventory;
            }

            try {
                Inventory::query()->create([
                    'material_id' => $materialId,
                    'warehouse_id' => $warehouseId,
                    'location_id' => $locationId,
                    'qty' => '0.000',
                    'locked_qty' => '0.000',
                    'version' => 0,
                ]);
            } catch (QueryException $e) {
                // 唯一索引冲突：说明并发下别人已经建好，继续循环取锁
                if (++$attempt > 3) {
                    throw $e;
                }
            }
        }
    }
}
