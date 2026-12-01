<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Concerns\HasEnumMeta;

/**
 * 入库单状态（docs/CONVENTIONS.md 4.2）：DRAFT → CONFIRMED | CANCELLED。
 *
 * 确认后不可修改，只能通过库存调整冲正。
 */
enum InboundStatus: string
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
            self::CANCELLED => '已作废',
        };
    }

    /**
     * 终态：不可再流转。
     */
    public function isFinal(): bool
    {
        return $this !== self::DRAFT;
    }
}
