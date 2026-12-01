<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Concerns\HasEnumMeta;

/**
 * 采购单状态（《开发要求》4.4，docs/CONVENTIONS.md 4.2）：
 * DRAFT → ORDERED → PARTIAL → RECEIVED，任意非终态可 CANCELLED。
 *
 * 一期只做到货登记（1.3 非目标）：WAREHOUSE 到货生成入库单，DIRECT 到货写 DIRECT_OUT 流水。
 */
enum PurchaseStatus: string
{
    use HasEnumMeta;

    case DRAFT = 'DRAFT';
    case ORDERED = 'ORDERED';
    case PARTIAL = 'PARTIAL';
    case RECEIVED = 'RECEIVED';
    case CANCELLED = 'CANCELLED';

    public function label(): string
    {
        return match ($this) {
            self::DRAFT => '草稿',
            self::ORDERED => '已下单',
            self::PARTIAL => '部分到货',
            self::RECEIVED => '全部到货',
            self::CANCELLED => '已取消',
        };
    }

    /**
     * 终态：不可再流转。
     */
    public function isFinal(): bool
    {
        return $this === self::RECEIVED || $this === self::CANCELLED;
    }

    /**
     * 是否允许登记到货。
     */
    public function canReceive(): bool
    {
        return match ($this) {
            self::ORDERED, self::PARTIAL => true,
            self::DRAFT, self::RECEIVED, self::CANCELLED => false,
        };
    }

    /**
     * 是否仍可编辑明细（草稿态）。
     */
    public function isEditable(): bool
    {
        return $this === self::DRAFT;
    }
}
