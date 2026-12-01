<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\SupplierFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * 供应商（《开发要求》4.4 采购单 / 入库单引用 supplier_id；文档未给表结构，迁移已补齐）。
 *
 * 主数据，允许软删除；采购角色维护（3.1）。
 *
 * @property int $id
 * @property string $code
 * @property string $name
 * @property string|null $contact
 * @property string|null $phone
 * @property string|null $address
 * @property int $status
 * @property string|null $remark
 */
class Supplier extends Model
{
    /** @use HasFactory<SupplierFactory> */
    use HasFactory, SoftDeletes;

    protected $table = 'supplier';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'code',
        'name',
        'contact',
        'phone',
        'address',
        'status',
        'remark',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => 'integer',
            'deleted_at' => 'datetime',
        ];
    }

    // ---------- 关系 ----------

    /**
     * @return HasMany<PurchaseOrder, $this>
     */
    public function purchaseOrders(): HasMany
    {
        return $this->hasMany(PurchaseOrder::class, 'supplier_id');
    }

    /**
     * @return HasMany<InboundOrder, $this>
     */
    public function inboundOrders(): HasMany
    {
        return $this->hasMany(InboundOrder::class, 'supplier_id');
    }

    // ---------- scope ----------

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeEnabled(Builder $query): Builder
    {
        return $query->where('supplier.status', 1);
    }

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeDisabled(Builder $query): Builder
    {
        return $query->where('supplier.status', 0);
    }

    /**
     * 关键字：编码 / 名称 / 联系人。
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
            $q->where('supplier.code', 'like', $like)
                ->orWhere('supplier.name', 'like', $like)
                ->orWhere('supplier.contact', 'like', $like);
        });
    }

    // ---------- 辅助 ----------

    public function isEnabled(): bool
    {
        return (int) $this->status === 1;
    }
}
