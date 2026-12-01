<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Concerns\HasEnumMeta;

/**
 * 仓库类型（《开发要求》4.1 warehouse.type）。
 *
 * 取值必须与 database/migrations/2026_01_01_000001_create_warehouse_tables.php 的
 * ENUM('RAW','SEMI','FINISHED') 完全一致。
 */
enum WarehouseType: string
{
    use HasEnumMeta;

    case RAW = 'RAW';
    case SEMI = 'SEMI';
    case FINISHED = 'FINISHED';

    public function label(): string
    {
        return match ($this) {
            self::RAW => '原料仓',
            self::SEMI => '半成品仓',
            self::FINISHED => '成品仓',
        };
    }
}
