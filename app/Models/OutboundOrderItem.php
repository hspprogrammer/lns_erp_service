<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Qty;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 领料出库单明细（《开发要求》4.4 / 5.1）。
 *
 * apply_qty 申请数量、actual_qty 实发数量（仓库确认时回填，未确认为 NULL）；
 * bom_item_id 记录来源 BOM 行，exceed=1 表示超出剩余可领（需审批放行）。
 *
 * @property int $id
 * @property int $order_id
 * @property int $material_id
 * @property int|null $bom_item_id
 * @property string $apply_qty
 * @property string|null $actual_qty
 * @property int $exceed
 * @property int $location_id
 * @property string|null $remark
 */
class OutboundOrderItem extends Model
{
    use HasFactory;

    protected $table = 'outbound_order_item';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'order_id',
        'material_id',
        'bom_item_id',
        'apply_qty',
        'actual_qty',
        'exceed',
        'location_id',
        'remark',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'order_id' => 'integer',
            'material_id' => 'integer',
            'bom_item_id' => 'integer',
            'apply_qty' => 'decimal:3',
            'actual_qty' => 'decimal:3',
            'exceed' => 'integer',
            'location_id' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<OutboundOrder, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(OutboundOrder::class, 'order_id');
    }

    /**
     * @return BelongsTo<Material, $this>
     */
    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class, 'material_id');
    }

    /**
     * 来源 BOM 行（迁移未加外键约束，仅逻辑关联）。
     *
     * @return BelongsTo<BomItem, $this>
     */
    public function bomItem(): BelongsTo
    {
        return $this->belongsTo(BomItem::class, 'bom_item_id');
    }

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeOfOrder(Builder $query, int $orderId): Builder
    {
        return $query->where('outbound_order_item.order_id', $orderId);
    }

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeOfMaterial(Builder $query, int $materialId): Builder
    {
        return $query->where('outbound_order_item.material_id', $materialId);
    }

    /**
     * 超出剩余可领的行（审批页高亮）。
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeExceeded(Builder $query): Builder
    {
        return $query->where('outbound_order_item.exceed', 1);
    }

    /**
     * 实际出库量：确认后取 actual_qty，未确认取 apply_qty（字符串，禁止浮点）。
     */
    public function effectiveQty(): string
    {
        if ($this->actual_qty === null || $this->actual_qty === '') {
            return Qty::normalize($this->apply_qty);
        }

        return Qty::normalize($this->actual_qty);
    }

    public function isExceeded(): bool
    {
        return (int) $this->exceed === 1;
    }
}
