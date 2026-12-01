<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PurchaseStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * 采购单（《开发要求》4.4 / 5.4，一期仅做到货登记，1.3 非目标）。
 *
 * 状态机：DRAFT → ORDERED → PARTIAL → RECEIVED，非终态可 CANCELLED。
 * 到货登记两种方式：
 *  - WAREHOUSE：生成 inbound_order(type=PURCHASE) 并增加库存；
 *  - DIRECT   ：直发项目现场，不动 inventory，写 DIRECT_OUT 流水并计入 direct_qty（遗留项 5）。
 *
 * 注意：purchase_order **没有 warehouse_id 字段**（采购按项目/供应商组织，入库时才落仓库），
 * 因此本模型不提供 scopeOfWarehouses，数据权限按 project_id / supplier_id 维度控制。
 *
 * @property int $id
 * @property string $order_no
 * @property int|null $supplier_id
 * @property int|null $project_id
 * @property PurchaseStatus $status
 * @property Carbon|null $ordered_at
 * @property Carbon|null $expected_at
 * @property int|null $created_by
 * @property string|null $remark
 */
class PurchaseOrder extends Model
{
    use HasFactory;

    protected $table = 'purchase_order';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'order_no',
        'supplier_id',
        'project_id',
        'status',
        'ordered_at',
        'expected_at',
        'created_by',
        'remark',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => PurchaseStatus::class,
            'supplier_id' => 'integer',
            'project_id' => 'integer',
            'created_by' => 'integer',
            'ordered_at' => 'date',
            'expected_at' => 'date',
        ];
    }

    // ---------- 关系 ----------

    /**
     * @return HasMany<PurchaseOrderItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(PurchaseOrderItem::class, 'order_id')->orderBy('purchase_order_item.id');
    }

    /**
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'supplier_id');
    }

    /**
     * 直发项目（可空：入库式采购不指定项目）。
     *
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'project_id');
    }

    /**
     * 创建人（采购角色）。
     *
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * 到货登记生成的入库单。
     *
     * @return HasMany<InboundOrder, $this>
     */
    public function inboundOrders(): HasMany
    {
        return $this->hasMany(InboundOrder::class, 'purchase_order_id');
    }

    // ---------- scope ----------

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeStatus(Builder $query, PurchaseStatus|string|null $status): Builder
    {
        $value = PurchaseStatus::tryFromOrNull($status);

        return $value === null ? $query : $query->where('purchase_order.status', $value->value);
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

        return $keyword === '' ? $query : $query->where('purchase_order.order_no', 'like', '%'.$keyword.'%');
    }

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeOfSupplier(Builder $query, ?int $supplierId): Builder
    {
        return $supplierId === null ? $query : $query->where('purchase_order.supplier_id', $supplierId);
    }

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeOfProject(Builder $query, ?int $projectId): Builder
    {
        return $projectId === null ? $query : $query->where('purchase_order.project_id', $projectId);
    }

    /**
     * 待到货（首页待办 / 采购看板）。
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopePendingReceive(Builder $query): Builder
    {
        return $query->whereIn('purchase_order.status', [
            PurchaseStatus::ORDERED->value,
            PurchaseStatus::PARTIAL->value,
        ]);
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
            $query->where('purchase_order.created_at', '>=', $from);
        }

        if ($to !== null && $to !== '') {
            $query->where('purchase_order.created_at', '<=', $to);
        }

        return $query;
    }

    // ---------- 状态辅助 ----------

    public function isDraft(): bool
    {
        return $this->status === PurchaseStatus::DRAFT;
    }

    public function isOrdered(): bool
    {
        return $this->status === PurchaseStatus::ORDERED;
    }

    public function isPartial(): bool
    {
        return $this->status === PurchaseStatus::PARTIAL;
    }

    public function isReceived(): bool
    {
        return $this->status === PurchaseStatus::RECEIVED;
    }

    public function isCancelled(): bool
    {
        return $this->status === PurchaseStatus::CANCELLED;
    }

    public function canReceive(): bool
    {
        return $this->status instanceof PurchaseStatus && $this->status->canReceive();
    }

    public function canCancel(): bool
    {
        return ! ($this->status instanceof PurchaseStatus && $this->status->isFinal());
    }

    public function isEditable(): bool
    {
        return $this->isDraft();
    }
}
