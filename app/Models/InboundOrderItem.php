<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Qty;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 入库单明细（《开发要求》4.4）。
 *
 * unit_price 可空（其他入库无价格）；location_id 一期恒为 0（遗留项 4）。
 *
 * @property int $id
 * @property int $order_id
 * @property int $material_id
 * @property string $qty
 * @property string|null $unit_price
 * @property int $location_id
 * @property string|null $remark
 */
class InboundOrderItem extends Model
{
    use HasFactory;

    protected $table = 'inbound_order_item';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'order_id',
        'material_id',
        'qty',
        'unit_price',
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
            'unit_price' => 'decimal:2',
            'location_id' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<InboundOrder, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(InboundOrder::class, 'order_id');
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
        return $query->where('inbound_order_item.order_id', $orderId);
    }

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeOfMaterial(Builder $query, int $materialId): Builder
    {
        return $query->where('inbound_order_item.material_id', $materialId);
    }

    /**
     * 行金额 = qty × unit_price（字符串运算，禁止浮点）。
     */
    public function amount(): string
    {
        if ($this->unit_price === null || $this->unit_price === '') {
            return '0.00';
        }

        return Qty::mul($this->qty, $this->unit_price, 2);
    }
}
