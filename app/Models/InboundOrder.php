<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\InboundStatus;
use App\Enums\InboundType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * 入库单（《开发要求》4.4，docs/CONVENTIONS.md 4.2）。
 *
 * 状态机：DRAFT → CONFIRMED | CANCELLED。
 * 确认时在**同一事务**内：inventory 增加 + inventory_txn 写 PURCHASE_IN/RETURN_IN/ADJUST_IN 对应流水
 * （见 App\Services\InventoryService::increase()），确认后不可修改，只能冲正。
 * 单据表禁止软删除。
 *
 * @property int $id
 * @property string $order_no
 * @property InboundType $type
 * @property int $warehouse_id
 * @property InboundStatus $status
 * @property int|null $supplier_id
 * @property int|null $project_id
 * @property int|null $purchase_order_id
 * @property int|null $operator_id
 * @property int|null $confirmed_by
 * @property Carbon|null $confirmed_at
 * @property string|null $remark
 */
class InboundOrder extends Model
{
    use HasFactory;

    protected $table = 'inbound_order';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'order_no',
        'type',
        'warehouse_id',
        'status',
        'supplier_id',
        'project_id',
        'purchase_order_id',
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
            'type' => InboundType::class,
            'status' => InboundStatus::class,
            'warehouse_id' => 'integer',
            'supplier_id' => 'integer',
            'project_id' => 'integer',
            'purchase_order_id' => 'integer',
            'operator_id' => 'integer',
            'confirmed_by' => 'integer',
            'confirmed_at' => 'datetime',
        ];
    }

    // ---------- 关系 ----------

    /**
     * @return HasMany<InboundOrderItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(InboundOrderItem::class, 'order_id')->orderBy('inbound_order_item.id');
    }

    /**
     * @return BelongsTo<Warehouse, $this>
     */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id');
    }

    /**
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'supplier_id');
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'project_id');
    }

    /**
     * 创建人 / 操作人。
     *
     * @return BelongsTo<User, $this>
     */
    public function operator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'operator_id');
    }

    /**
     * 确认人。
     *
     * @return BelongsTo<User, $this>
     */
    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    /**
     * 采购到货登记生成的入库单来源（迁移未加外键约束，仅逻辑关联）。
     *
     * @return BelongsTo<PurchaseOrder, $this>
     */
    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_id');
    }

    // ---------- scope ----------

    /**
     * 数据权限过滤（《开发要求》3.2）：空数组 = 无权限 = 查不到数据。
     *
     * @param  Builder<$this>  $query
     * @param  list<int|string>  $ids
     * @return Builder<$this>
     */
    public function scopeOfWarehouses(Builder $query, array $ids): Builder
    {
        return $query->whereIn('inbound_order.warehouse_id', array_values(array_unique(array_map('intval', $ids))));
    }

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeStatus(Builder $query, InboundStatus|string|null $status): Builder
    {
        $value = InboundStatus::tryFromOrNull($status);

        return $value === null ? $query : $query->where('inbound_order.status', $value->value);
    }

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeOfType(Builder $query, InboundType|string|null $type): Builder
    {
        $value = InboundType::tryFromOrNull($type);

        return $value === null ? $query : $query->where('inbound_order.type', $value->value);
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

        return $keyword === '' ? $query : $query->where('inbound_order.order_no', 'like', '%'.$keyword.'%');
    }

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeOfProject(Builder $query, ?int $projectId): Builder
    {
        return $projectId === null ? $query : $query->where('inbound_order.project_id', $projectId);
    }

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeOfSupplier(Builder $query, ?int $supplierId): Builder
    {
        return $supplierId === null ? $query : $query->where('inbound_order.supplier_id', $supplierId);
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
            $query->where('inbound_order.created_at', '>=', $from);
        }

        if ($to !== null && $to !== '') {
            $query->where('inbound_order.created_at', '<=', $to);
        }

        return $query;
    }

    // ---------- 状态辅助 ----------

    public function isDraft(): bool
    {
        return $this->status === InboundStatus::DRAFT;
    }

    public function isConfirmed(): bool
    {
        return $this->status === InboundStatus::CONFIRMED;
    }

    public function isCancelled(): bool
    {
        return $this->status === InboundStatus::CANCELLED;
    }

    /**
     * 可确认 / 可作废：仅草稿态。
     */
    public function canConfirm(): bool
    {
        return $this->isDraft();
    }

    public function canCancel(): bool
    {
        return $this->isDraft();
    }

    /**
     * 可编辑明细：仅草稿态（确认后不可修改）。
     */
    public function isEditable(): bool
    {
        return $this->isDraft();
    }

    /**
     * 是否采购入库（决定流水 biz_type 与是否回写采购单到货量）。
     */
    public function isPurchase(): bool
    {
        return $this->type === InboundType::PURCHASE;
    }
}
