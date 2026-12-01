<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Concerns\HasEnumMeta;

/**
 * 领料出库单状态（《开发要求》4.4 / 5.1，docs/CONVENTIONS.md 4.2）。
 *
 * 状态机：DRAFT → SUBMITTED → APPROVED → CONFIRMED，前置状态均可 CANCELLED；
 * 审批驳回（reject）回到 DRAFT。一期单级审批（遗留项 2）。
 */
enum OutboundStatus: string
{
    use HasEnumMeta;

    case DRAFT = 'DRAFT';
    case SUBMITTED = 'SUBMITTED';
    case APPROVED = 'APPROVED';
    case CONFIRMED = 'CONFIRMED';
    case CANCELLED = 'CANCELLED';

    public function label(): string
    {
        return match ($this) {
            self::DRAFT => '草稿',
            self::SUBMITTED => '待审批',
            self::APPROVED => '已审批',
            self::CONFIRMED => '已出库',
            self::CANCELLED => '已取消',
        };
    }

    /**
     * 终态：确认后不可修改，只能通过退库冲正。
     */
    public function isFinal(): bool
    {
        return $this === self::CONFIRMED || $this === self::CANCELLED;
    }

    /**
     * 是否仍可编辑明细（草稿态）。
     */
    public function isEditable(): bool
    {
        return $this === self::DRAFT;
    }

    /**
     * 是否可取消（《开发要求》5.1：确认前均可取消）。
     */
    public function isCancellable(): bool
    {
        return match ($this) {
            self::DRAFT, self::SUBMITTED, self::APPROVED => true,
            self::CONFIRMED, self::CANCELLED => false,
        };
    }

    /**
     * 是否处于待审批队列（首页待办数据源）。
     */
    public function isPendingApproval(): bool
    {
        return $this === self::SUBMITTED;
    }
}
