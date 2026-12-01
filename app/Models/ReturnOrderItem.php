<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Qty;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 退库单明细（《开发要求》4.4 / 5.2）。
 *
 * qty = good_qty + scrap_qty：良品回库存，报废只写 SCRAP 流水。
 *
 * @property int $id
 * @property int $order_id
 * @property int $material_id
 * @property string $qty
 * @property string $good_qty
 * @property string $scrap_qty
 * @property int $location_id
 * @property string|null $remark
 */
class ReturnOrderItem extends Model
{
    use HasFactory;

    protected $table = 'return_order_item';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'order_id',
        'material_id',
        'qty',
        'good_qty',
        'scrap_qty',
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
            'qty' => 'decimal:3',
            'good_qty' => 'decimal:3',
            'scrap_qty' => 'decimal:3',
            'location_id' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<ReturnOrder, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(ReturnOrder::class, 'order_id');
    }

    /**
     * @return BelongsTo<Material, $this>
     */
    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class, 'material_id');
    }

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeOfOrder(Builder $query, int $orderId): Builder
    {
        return $query->where('return_order_item.order_id', $orderId);
    }

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeOfMaterial(Builder $query, int $materialId): Builder
    {
        return $query->where('return_order_item.material_id', $materialId);
    }

    /**
     * 拆分是否自洽：qty = good_qty + scrap_qty（字符串比较，禁止浮点）。
     */
    public function isSplitBalanced(): bool
    {
        return Qty::eq($this->qty, Qty::add($this->good_qty, $this->scrap_qty));
    }

    /**
     * 是否有报废量（需要额外写 SCRAP 流水）。
     */
    public function hasScrap(): bool
    {
        return Qty::gt($this->scrap_qty, '0');
    }
}
