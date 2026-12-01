<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Concerns\HasEnumMeta;

/**
 * 物料管理方式（《开发要求》4.1 material.manage_type）。
 *
 * 一期只落地 QTY（遗留项 1，见 docs/CONVENTIONS.md 3.1）；BATCH / SERIAL 仅预留枚举值，
 * 不建批次台账，前端下拉可先隐藏这两项。
 */
enum ManageType: string
{
    use HasEnumMeta;

    case QTY = 'QTY';
    case BATCH = 'BATCH';
    case SERIAL = 'SERIAL';

    public function label(): string
    {
        return match ($this) {
            self::QTY => '按数量',
            self::BATCH => '按批次',
            self::SERIAL => '按序列号',
        };
    }

    /**
     * 一期是否已启用该管理方式（仅 QTY）。
     */
    public function isEnabled(): bool
    {
        return $this === self::QTY;
    }
}
