<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Concerns\HasEnumMeta;

/**
 * 物料来源（《开发要求》4.3 bom_item.source / 5.4 采购直发）。
 *
 * WAREHOUSE：从仓库领用，走 inventory 扣减，计入 net_consumed；
 * PURCHASE ：采购直发项目现场，不动 inventory，计入 direct_qty。
 *
 * purchase_order_item.source 复用同一组取值（语义为"入库 / 直发"）。
 */
enum BomItemSource: string
{
    use HasEnumMeta;

    case WAREHOUSE = 'WAREHOUSE';
    case PURCHASE = 'PURCHASE';

    public function label(): string
    {
        return match ($this) {
            self::WAREHOUSE => '仓库领用',
            self::PURCHASE => '采购直发',
        };
    }

    /**
     * 是否直发（不经过仓库库存）。
     */
    public function isDirect(): bool
    {
        return $this === self::PURCHASE;
    }
}
