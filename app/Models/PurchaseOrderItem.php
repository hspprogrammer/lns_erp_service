<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\BomItemSource;
use App\Support\Qty;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 采购单明细（《开发要求》4.4 / 5.4）。
 *
 * received_qty 累计到货量（多次到货累加）；source 复用 BomItemSource 取值：
 * WAREHOUSE=入库、PURCHASE=直发项目现场（直发不动 inventory，只写 DIRECT_OUT 流水）。
 *
 * @property int $id
 * @property int $order_id
 * @property int $material_id
 * @property string $qty
 * @property string $received_qty
 * @property string|null $unit_price
 * @property BomItemSource $source
 * @property string|null $remark
 */
class PurchaseOrderItem extends Model
{
    use HasFactory;

    protected $table = 'purchase_order_item';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'order_id',
        'material_id',
        'qty',
        'received_qty',
        'unit_price',
        'source',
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
            'received_qty' => 'decimal:3',
            'unit_price' => 'decimal:2',
            'source' => BomItemSource::class,
        ];
    }

    /**
     * @return BelongsTo<PurchaseOrder, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'order_id');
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
        return $query->where('purchase_order_item.order_id', $orderId);
    }

    /**
     * 未到货完的行。
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeOutstanding(Builder $query): Builder
    {
        return $query->whereColumn('purchase_order_item.received_qty', '<', 'purchase_order_item.qty');
    }

    /**
     * 待到货数量 = qty - received_qty（字符串，禁止浮点）。
     */
    public function outstandingQty(): string
    {
        return Qty::sub($this->qty, $this->received_qty);
    }

    public function isFullyReceived(): bool
    {
        return Qty::gte($this->received_qty, $this->qty);
    }

    /**
     * 是否直发行（到货时走 DIRECT_OUT，不入仓库库存）。
     */
    public function isDirect(): bool
    {
        return $this->source === BomItemSource::PURCHASE;
    }

    /**
     * 行金额 = qty × unit_price。
     */
    public function amount(): string
    {
        if ($this->unit_price === null || $this->unit_price === '') {
            return '0.00';
        }

        return Qty::mul($this->qty, $this->unit_price, 2);
    }
}
