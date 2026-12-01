<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Concerns\HasEnumMeta;

/**
 * 退库单状态（《开发要求》4.4 / 5.2）：DRAFT → CONFIRMED | CANCELLED。
 *
 * 确认时良品 good_qty 入库（biz_type=RETURN，related_txn_id 指向原出库流水），
 * 报废 scrap_qty 只写 SCRAP 流水、不动库存。
 */
enum ReturnStatus: string
{
    use HasEnumMeta;

    case DRAFT = 'DRAFT';
    case CONFIRMED = 'CONFIRMED';
    case CANCELLED = 'CANCELLED';

    public function label(): string
    {
        return match ($this) {
            self::DRAFT => '草稿',
            self::CONFIRMED => '已确认',
            self::CANCELLED => '已取消',
        };
    }

    /**
     * 终态：不可再流转。
     */
    public function isFinal(): bool
    {
        return $this !== self::DRAFT;
    }

    /**
     * 是否仍可编辑明细。
     */
    public function isEditable(): bool
    {
        return $this === self::DRAFT;
    }
}
