<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Concerns\HasEnumMeta;

/**
 * BOM 版本状态（《开发要求》4.3 / docs/CONVENTIONS.md 4.2）。
 *
 * 状态机：DRAFT → EFFECTIVE，同项目同专业原 EFFECTIVE → OBSOLETE；EFFECTIVE 只读。
 */
enum BomStatus: string
{
    use HasEnumMeta;

    case DRAFT = 'DRAFT';
    case EFFECTIVE = 'EFFECTIVE';
    case OBSOLETE = 'OBSOLETE';

    public function label(): string
    {
        return match ($this) {
            self::DRAFT => '草稿',
            self::EFFECTIVE => '生效中',
            self::OBSOLETE => '已作废',
        };
    }
}
