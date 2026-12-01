<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Concerns\HasEnumMeta;

/**
 * 入库单类型（《开发要求》4.4 inbound_order.type）。
 */
enum InboundType: string
{
    use HasEnumMeta;

    case PURCHASE = 'PURCHASE';
    case RETURN_IN = 'RETURN_IN';
    case ADJUST_IN = 'ADJUST_IN';

    public function label(): string
    {
        return match ($this) {
            self::PURCHASE => '采购入库',
            self::RETURN_IN => '退库入库',
            self::ADJUST_IN => '调整入库',
        };
    }
}
