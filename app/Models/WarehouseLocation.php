<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 库位（《开发要求》4.1）。
 *
 * 一期不启用（遗留项 4）：表已建，inventory / 单据明细的 location_id 统一写 0（0=未启用库位）。
 * 库位不是主数据表里的软删除对象（迁移未加 deleted_at），停用以 status=0 表达。
 *
 * @property int $id
 * @property int $warehouse_id
 * @property string $code
 * @property string|null $name
 * @property int $status
 */
class WarehouseLocation extends Model
{
    use HasFactory;

    protected $table = 'warehouse_location';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'warehouse_id',
        'code',
        'name',
        'status',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'warehouse_id' => 'integer',
            'status' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Warehouse, $this>
     */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id');
    }

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeOfWarehouse(Builder $query, int $warehouseId): Builder
    {
        return $query->where('warehouse_location.warehouse_id', $warehouseId);
    }

    /**
     * 数据权限过滤。
     *
     * @param  Builder<$this>  $query
     * @param  list<int|string>  $ids
     * @return Builder<$this>
     */
    public function scopeOfWarehouses(Builder $query, array $ids): Builder
    {
        return $query->whereIn('warehouse_location.warehouse_id', array_values(array_unique(array_map('intval', $ids))));
    }

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeEnabled(Builder $query): Builder
    {
        return $query->where('warehouse_location.status', 1);
    }

    public function isEnabled(): bool
    {
        return (int) $this->status === 1;
    }
}
