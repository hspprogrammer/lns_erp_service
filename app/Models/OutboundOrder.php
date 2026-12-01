<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\OutboundStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * 领料出库单（《开发要求》4.4 / 5.1，docs/CONVENTIONS.md 4.2）。
 *
 * 状态机：DRAFT → SUBMITTED → APPROVED → CONFIRMED，确认前均可 CANCELLED，驳回回到 DRAFT。
 * 约束：
 *  - apply_qty 不得超过"剩余可领"（BOM 需求 − 已领 + 已退），超出需审批人放行（allow_exceed=1，遗留项 2）；
 *  - 必须冗余 bom_version_id，历史领料可定位到具体 BOM 版本（十一.3）；
 *  - 确认时物料必须属于当前仓库且库存充足，确认后不可修改，只能退库冲正；
 *  - 单据表禁止软删除。
 *
 * @property int $id
 * @property string $order_no
 * @property int $project_id
 * @property int|null $bom_version_id
 * @property int $warehouse_id
 * @property OutboundStatus $status
 * @property int|null $applicant_id
 * @property int|null $approver_id
 * @property int $allow_exceed
 * @property int|null $confirmed_by
 * @property Carbon|null $submitted_at
 * @property Carbon|null $approved_at
 * @property Carbon|null $confirmed_at
 * @property string|null $remark
 */
class OutboundOrder extends Model
{
    use HasFactory;

    protected $table = 'outbound_order';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'order_no',
        'project_id',
        'bom_version_id',
        'warehouse_id',
        'status',
        'applicant_id',
        'approver_id',
        'allow_exceed',
        'confirmed_by',
        'submitted_at',
        'approved_at',
        'confirmed_at',
        'remark',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => OutboundStatus::class,
            'project_id' => 'integer',
            'bom_version_id' => 'integer',
            'warehouse_id' => 'integer',
            'applicant_id' => 'integer',
            'approver_id' => 'integer',
            'allow_exceed' => 'integer',
            'confirmed_by' => 'integer',
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
            'confirmed_at' => 'datetime',
        ];
    }

    // ---------- 关系 ----------

    /**
     * @return HasMany<OutboundOrderItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(OutboundOrderItem::class, 'order_id')->orderBy('outbound_order_item.id');
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'project_id');
    }

    /**
     * @return BelongsTo<BomVersion, $this>
     */
    public function bomVersion(): BelongsTo
    {
        return $this->belongsTo(BomVersion::class, 'bom_version_id');
    }

    /**
     * @return BelongsTo<Warehouse, $this>
     */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id');
    }

    /**
     * 申请人（设计角色）。
     *
     * @return BelongsTo<User, $this>
     */
    public function applicant(): BelongsTo
    {
        return $this->belongsTo(User::class, 'applicant_id');
    }

    /**
     * 审批人。
     *
     * @return BelongsTo<User, $this>
     */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approver_id');
    }

    /**
     * 出库确认人（仓库角色）。
     *
     * @return BelongsTo<User, $this>
     */
    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    /**
     * 关联的退库单（冲正）。
     *
     * @return HasMany<ReturnOrder, $this>
     */
    public function returnOrders(): HasMany
    {
        return $this->hasMany(ReturnOrder::class, 'outbound_order_id');
    }

    // ---------- scope ----------

    /**
     * 数据权限过滤（《开发要求》3.2）。
     *
     * @param  Builder<$this>  $query
     * @param  list<int|string>  $ids
     * @return Builder<$this>
     */
    public function scopeOfWarehouses(Builder $query, array $ids): Builder
    {
        return $query->whereIn('outbound_order.warehouse_id', array_values(array_unique(array_map('intval', $ids))));
    }

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeStatus(Builder $query, OutboundStatus|string|null $status): Builder
    {
        $value = OutboundStatus::tryFromOrNull($status);

        return $value === null ? $query : $query->where('outbound_order.status', $value->value);
    }

    /**
     * 关键字：单号（模糊）。
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeKeyword(Builder $query, ?string $keyword): Builder
    {
        $keyword = trim((string) $keyword);

        return $keyword === '' ? $query : $query->where('outbound_order.order_no', 'like', '%'.$keyword.'%');
    }

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeOfProject(Builder $query, ?int $projectId): Builder
    {
        return $projectId === null ? $query : $query->where('outbound_order.project_id', $projectId);
    }

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeOfApplicant(Builder $query, ?int $applicantId): Builder
    {
        return $applicantId === null ? $query : $query->where('outbound_order.applicant_id', $applicantId);
    }

    /**
     * 待审批（首页待办，《开发要求》8.1）。
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopePendingApproval(Builder $query): Builder
    {
        return $query->where('outbound_order.status', OutboundStatus::SUBMITTED->value);
    }

    /**
     * 待出库确认（已审批未确认）。
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopePendingConfirm(Builder $query): Builder
    {
        return $query->where('outbound_order.status', OutboundStatus::APPROVED->value);
    }

    /**
     * 创建时间范围。
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeBetweenDates(Builder $query, mixed $from = null, mixed $to = null): Builder
    {
        if ($from !== null && $from !== '') {
            $query->where('outbound_order.created_at', '>=', $from);
        }

        if ($to !== null && $to !== '') {
            $query->where('outbound_order.created_at', '<=', $to);
        }

        return $query;
    }

    // ---------- 状态辅助 ----------

    public function isDraft(): bool
    {
        return $this->status === OutboundStatus::DRAFT;
    }

    public function isSubmitted(): bool
    {
        return $this->status === OutboundStatus::SUBMITTED;
    }

    public function isApproved(): bool
    {
        return $this->status === OutboundStatus::APPROVED;
    }

    public function isConfirmed(): bool
    {
        return $this->status === OutboundStatus::CONFIRMED;
    }

    public function isCancelled(): bool
    {
        return $this->status === OutboundStatus::CANCELLED;
    }

    public function canSubmit(): bool
    {
        return $this->isDraft();
    }

    public function canApprove(): bool
    {
        return $this->isSubmitted();
    }

    /**
     * 驳回：SUBMITTED → DRAFT。
     */
    public function canReject(): bool
    {
        return $this->isSubmitted();
    }

    public function canConfirm(): bool
    {
        return $this->isApproved();
    }

    public function canCancel(): bool
    {
        return $this->status instanceof OutboundStatus && $this->status->isCancellable();
    }

    public function isEditable(): bool
    {
        return $this->isDraft();
    }

    /**
     * 审批人是否已放行"超 BOM 领用"（遗留项 2 / 《开发要求》5.1）。
     */
    public function allowsExceed(): bool
    {
        return (int) $this->allow_exceed === 1;
    }
}
