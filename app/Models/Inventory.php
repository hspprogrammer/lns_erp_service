<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Qty;
use Database\Factories\InventoryFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * 库存汇总（《开发要求》4.2）。
 *
 * 铁律（十一.1 / docs/CONVENTIONS.md 4）：
 *  - inventory 只是**冗余汇总**，inventory_txn 才是唯一真相来源，任何变动必须在同一事务内双写；
 *  - 禁止软删除（流水表与汇总表都不允许 deleted_at）；
 *  - location_id 用 NOT NULL DEFAULT 0（0=未启用库位，遗留项 4），
 *    否则 MySQL 唯一索引对 NULL 不去重，UNIQUE(material_id, warehouse_id, location_id) 会失效；
 *  - version 为乐观锁备用字段，行锁（lockForUpdate）为主，扣减时 version+1。
 *
 * @property int $id
 * @property int $material_id
 * @property int $warehouse_id
 * @property int $location_id
 * @property string $qty
 * @property string $locked_qty
 * @property int $version
 */
class Inventory extends Model
{
    /** @use HasFactory<InventoryFactory> */
    use HasFactory;

    protected $table = 'inventory';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'material_id',
        'warehouse_id',
        'location_id',
        'qty',
        'locked_qty',
        'version',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'material_id' => 'integer',
            'warehouse_id' => 'integer',
            'location_id' => 'integer',
            'qty' => 'decimal:3',
            'locked_qty' => 'decimal:3',
            'version' => 'integer',
        ];
    }

    // ---------- 关系 ----------

    /**
     * @return BelongsTo<Material, $this>
     */
    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class, 'material_id');
    }

    /**
     * @return BelongsTo<Warehouse, $this>
     */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id');
    }

    /**
     * 库位（一期 location_id 恒为 0，关系返回 null）。
     *
     * @return BelongsTo<WarehouseLocation, $this>
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(WarehouseLocation::class, 'location_id');
    }

    /**
     * 同物料同仓库的流水（对账用）。
     *
     * @return HasMany<InventoryTxn, $this>
     */
    public function txns(): HasMany
    {
        return $this->hasMany(InventoryTxn::class, 'material_id', 'material_id')
            ->where('inventory_txn.warehouse_id', (int) $this->warehouse_id);
    }

    // ---------- scope ----------

    /**
     * 数据权限过滤（《开发要求》3.2）：只查可访问仓库。
     * 传入空数组 = 无仓库权限 = 查不到任何数据。
     *
     * @param  Builder<$this>  $query
     * @param  list<int|string>  $ids
     * @return Builder<$this>
     */
    public function scopeOfWarehouses(Builder $query, array $ids): Builder
    {
        return $query->whereIn('inventory.warehouse_id', array_values(array_unique(array_map('intval', $ids))));
    }

    /**
     * 预加载物料（含分类），列表页一次带出，避免 N+1。
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeWithMaterial(Builder $query): Builder
    {
        return $query->with(['material.category', 'warehouse']);
    }

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeOfMaterial(Builder $query, int $materialId): Builder
    {
        return $query->where('inventory.material_id', $materialId);
    }

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeOfWarehouse(Builder $query, int $warehouseId): Builder
    {
        return $query->where('inventory.warehouse_id', $warehouseId);
    }

    /**
     * 只保留有库存的行（库存查询页默认不展示 0 库存）。
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeInStock(Builder $query): Builder
    {
        return $query->where('inventory.qty', '>', 0);
    }

    /**
     * 低库存预警（《开发要求》8.1 首页待办）：qty < material.safety_qty 且 safety_qty > 0。
     *
     * 口径统一为**严格小于**：qty 恰好等于安全库存不算低库存
     * （/inventory?low_stock=1 与 /inventory/low-stock、首页待办三处必须一致）。
     * 开关见 config('wms.low_stock_enabled')，由 Service/Controller 决定是否调用。
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeLowStock(Builder $query): Builder
    {
        return $query
            ->select('inventory.*')
            ->join('material', 'material.id', '=', 'inventory.material_id')
            ->whereNull('material.deleted_at')
            ->where('material.safety_qty', '>', 0)
            ->whereColumn('inventory.qty', '<', 'material.safety_qty');
    }

    // ---------- 辅助 ----------

    /**
     * 按业务唯一键取库存行（不存在返回 null，创建请在事务内用 lockForUpdate + 唯一索引兜底）。
     */
    public static function findByKeys(int $materialId, int $warehouseId, int $locationId = 0): ?self
    {
        return static::query()
            ->where('material_id', $materialId)
            ->where('warehouse_id', $warehouseId)
            ->where('location_id', $locationId)
            ->first();
    }

    /**
     * 可用数量 = qty - locked_qty（字符串，禁止浮点比较）。
     */
    public function available(): string
    {
        return Qty::sub($this->qty, $this->locked_qty);
    }

    /**
     * 是否低于安全库存。
     */
    public function isLowStock(): bool
    {
        $safety = Qty::normalize($this->relationLoaded('material') ? $this->material?->safety_qty : null);

        return Qty::gt($safety, '0') && Qty::lte($this->qty, $safety);
    }
}
