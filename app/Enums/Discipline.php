<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Concerns\HasEnumMeta;

/**
 * BOM 专业维度（《开发要求》4.3 bom_version.discipline，遗留项 6：按专业拆分）。
 *
 * 一个项目按专业各维护一条 BOM 版本线，消耗统计时合并（见 5.5）。
 */
enum Discipline: string
{
    use HasEnumMeta;

    case ELEC = 'ELEC';
    case MECH = 'MECH';

    public function label(): string
    {
        return match ($this) {
            self::ELEC => '电气',
            self::MECH => '机械',
        };
    }
}
