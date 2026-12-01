<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\WarehouseType;
use Database\Factories\WarehouseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * 仓库主数据（《开发要求》4.1）。
 *
 * 主数据允许软删除；type 为 WarehouseType 枚举；status 1 启用 / 0 停用。
 * 数据权限：用户能操作哪些仓库由 warehouse_user 决定（《开发要求》3.2），
 * 查询统一走 User::accessibleWarehouseIds() + scopeOfIds()，禁止在 Controller 手写 whereIn。
 *
 * @property int $id
 * @property string $code
 * @property string $name
 * @property WarehouseType $type
 * @property int $status
 * @property string|null $remark
 */
class Warehouse extends Model
{
    /** @use HasFactory<WarehouseFactory> */
    use HasFactory, SoftDeletes;

    protected $table = 'warehouse';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'code',
        'name',
        'type',
        'status',
        'remark',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => WarehouseType::class,
            'status' => 'integer',
            'deleted_at' => 'datetime',
        ];
    }

    // ---------- 关系 ----------

    /**
     * 库位（一期建表不启用，遗留项 4）。
     *
     * @return HasMany<WarehouseLocation, $this>
     */
    public function locations(): HasMany
    {
        return $this->hasMany(WarehouseLocation::class, 'warehouse_id');
    }

    /**
     * 库存汇总行。
     *
     * @return HasMany<Inventory, $this>
     */
    public function inventories(): HasMany
    {
        return $this->hasMany(Inventory::class, 'warehouse_id');
    }

    /**
     * 授权用户（数据权限反向查询）。
     *
     * @return BelongsToMany<User, $this>
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'warehouse_user', 'warehouse_id', 'user_id')
            ->withTimestamps();
    }

    /**
     * @return HasMany<InboundOrder, $this>
     */
    public function inboundOrders(): HasMany
    {
        return $this->hasMany(InboundOrder::class, 'warehouse_id');
    }

    /**
     * @return HasMany<OutboundOrder, $this>
     */
    public function outboundOrders(): HasMany
    {
        return $this->hasMany(OutboundOrder::class, 'warehouse_id');
    }

    /**
     * @return HasMany<ReturnOrder, $this>
     */
    public function returnOrders(): HasMany
    {
        return $this->hasMany(ReturnOrder::class, 'warehouse_id');
    }

    // ---------- scope ----------

    /**
     * 数据权限过滤：只保留当前用户可访问的仓库。
     * 传入空数组 = 无任何仓库权限 = 不返回数据。
     *
     * @param  Builder<$this>  $query
     * @param  list<int|string>  $ids
     * @return Builder<$this>
     */
    public function scopeOfIds(Builder $query, array $ids): Builder
    {
        return $query->whereIn('warehouse.id', array_values(array_unique(array_map('intval', $ids))));
    }

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeEnabled(Builder $query): Builder
    {
        return $query->where('warehouse.status', 1);
    }

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeDisabled(Builder $query): Builder
    {
        return $query->where('warehouse.status', 0);
    }

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeOfType(Builder $query, WarehouseType|string|null $type): Builder
    {
        $value = WarehouseType::tryFromOrNull($type);

        return $value === null ? $query : $query->where('warehouse.type', $value->value);
    }

    /**
     * 关键字：编码 / 名称。
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeKeyword(Builder $query, ?string $keyword): Builder
    {
        $keyword = trim((string) $keyword);

        if ($keyword === '') {
            return $query;
        }

        $like = '%'.$keyword.'%';

        return $query->where(function (Builder $q) use ($like): void {
            $q->where('warehouse.code', 'like', $like)
                ->orWhere('warehouse.name', 'like', $like);
        });
    }

    // ---------- 辅助 ----------

    public function isEnabled(): bool
    {
        return (int) $this->status === 1;
    }
}
