<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Concerns\HasEnumMeta;

/**
 * 项目状态（《开发要求》4.3 project.status）。
 */
enum ProjectStatus: string
{
    use HasEnumMeta;

    case PLANNING = 'PLANNING';
    case RUNNING = 'RUNNING';
    case CLOSING = 'CLOSING';
    case CLOSED = 'CLOSED';

    public function label(): string
    {
        return match ($this) {
            self::PLANNING => '规划中',
            self::RUNNING => '进行中',
            self::CLOSING => '收尾中',
            self::CLOSED => '已关闭',
        };
    }

    /**
     * 是否允许发生业务（领料 / 退库 / BOM 发布）。
     * CLOSED 项目一律只读，避免历史消耗被继续修改。
     */
    public function allowsBusiness(): bool
    {
        return $this !== self::CLOSED;
    }
}
