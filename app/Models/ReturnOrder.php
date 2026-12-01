<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ReturnStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * 项目退库单（《开发要求》4.4 / 5.2，docs/CONVENTIONS.md 4.2）。
 *
 * 状态机：DRAFT → CONFIRMED | CANCELLED。
 * 约束：
 *  - 同物料累计退库 ≤ 累计出库（含历史），后端强校验；
 *  - outbound_order_id 可为空（遗留项 3：不强制关联原领料单）；关联时可精确回填
 *    inventory_txn.related_txn_id，未关联时按 project_id + material_id 找最近一条 OUT 流水；
 *  - 确认时良品 good_qty 入库（biz_type=RETURN），报废 scrap_qty 只写 SCRAP 流水不动库存；
 *  - 单据表禁止软删除。
 *
 * @property int $id
 * @property string $order_no
 * @property int $project_id
 * @property int|null $outbound_order_id
 * @property int $warehouse_id
 * @property ReturnStatus $status
 * @property int|null $operator_id
 * @property int|null $confirmed_by
 * @property Carbon|null $confirmed_at
 * @property string|null $remark
 */
class ReturnOrder extends Model
{
    use HasFactory;

    protected $table = 'return_order';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'order_no',
        'project_id',
        'outbound_order_id',
        'warehouse_id',
        'status',
        'operator_id',
        'confirmed_by',
        'confirmed_at',
        'remark',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ReturnStatus::class,
            'project_id' => 'integer',
            'outbound_order_id' => 'integer',
            'warehouse_id' => 'integer',
            'operator_id' => 'integer',
            'confirmed_by' => 'integer',
            'confirmed_at' => 'datetime',
        ];
    }

    // ---------- 关系 ----------

    /**
     * @return HasMany<ReturnOrderItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(ReturnOrderItem::class, 'order_id')->orderBy('return_order_item.id');
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'project_id');
    }

    /**
     * 原领料单（可空，遗留项 3）。
     *
     * @return BelongsTo<OutboundOrder, $this>
     */
    public function outboundOrder(): BelongsTo
    {
        return $this->belongsTo(OutboundOrder::class, 'outbound_order_id');
    }

    /**
     * @return BelongsTo<Warehouse, $this>
     */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id');
    }

    /**
     * 申请人 / 操作人。
     *
     * @return BelongsTo<User, $this>
     */
    public function operator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'operator_id');
    }

    /**
     * 仓库验收确认人。
     *
     * @return BelongsTo<User, $this>
     */
    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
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
        return $query->whereIn('return_order.warehouse_id', array_values(array_unique(array_map('intval', $ids))));
    }

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeStatus(Builder $query, ReturnStatus|string|null $status): Builder
    {
        $value = ReturnStatus::tryFromOrNull($status);

        return $value === null ? $query : $query->where('return_order.status', $value->value);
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

        return $keyword === '' ? $query : $query->where('return_order.order_no', 'like', '%'.$keyword.'%');
    }

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeOfProject(Builder $query, ?int $projectId): Builder
    {
        return $projectId === null ? $query : $query->where('return_order.project_id', $projectId);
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
            $query->where('return_order.created_at', '>=', $from);
        }

        if ($to !== null && $to !== '') {
            $query->where('return_order.created_at', '<=', $to);
        }

        return $query;
    }

    // ---------- 状态辅助 ----------

    public function isDraft(): bool
    {
        return $this->status === ReturnStatus::DRAFT;
    }

    public function isConfirmed(): bool
    {
        return $this->status === ReturnStatus::CONFIRMED;
    }

    public function isCancelled(): bool
    {
        return $this->status === ReturnStatus::CANCELLED;
    }

    public function canConfirm(): bool
    {
        return $this->isDraft();
    }

    public function canCancel(): bool
    {
        return $this->isDraft();
    }

    public function isEditable(): bool
    {
        return $this->isDraft();
    }

    /**
     * 是否关联了原领料单（关联时可精确回填 related_txn_id）。
     */
    public function hasSourceOutbound(): bool
    {
        return (int) ($this->outbound_order_id ?? 0) > 0;
    }
}
