<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Concerns\HasEnumMeta;

/**
 * 库存流水业务类型（《开发要求》4.2 inventory_txn.biz_type）。
 *
 * 流水是唯一真相来源：正入负出（change_qty），只增不改。
 * DIRECT_OUT / SCRAP 不经过 inventory（before=after=0），对账口径需排除，
 * 与 App\Services\InventoryService::AFFECTING_BIZ_TYPES 保持一致。
 */
enum BizType: string
{
    use HasEnumMeta;

    case PURCHASE_IN = 'PURCHASE_IN';
    case OUT = 'OUT';
    case RETURN = 'RETURN';
    case TRANSFER = 'TRANSFER';
    case ADJUST = 'ADJUST';
    case SCRAP = 'SCRAP';
    case DIRECT_OUT = 'DIRECT_OUT';

    public function label(): string
    {
        return match ($this) {
            self::PURCHASE_IN => '采购入库',
            self::OUT => '领料出库',
            self::RETURN => '退库入库',
            self::TRANSFER => '仓库调拨',
            self::ADJUST => '库存调整',
            self::SCRAP => '报废',
            self::DIRECT_OUT => '采购直发',
        };
    }

    /**
     * 是否影响 inventory.qty（对账脚本 inventory:reconcile 的口径）。
     */
    public function affectsInventory(): bool
    {
        return match ($this) {
            self::PURCHASE_IN, self::OUT, self::RETURN, self::TRANSFER, self::ADJUST => true,
            self::SCRAP, self::DIRECT_OUT => false,
        };
    }

    /**
     * 是否必须关联项目（《开发要求》4.2：项目相关流水 project_id 必填）。
     */
    public function requiresProject(): bool
    {
        return match ($this) {
            self::OUT, self::RETURN, self::DIRECT_OUT => true,
            default => false,
        };
    }
}
