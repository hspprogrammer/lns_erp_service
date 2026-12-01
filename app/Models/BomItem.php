<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\BomItemSource;
use Database\Factories\BomItemFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * BOM 行（《开发要求》4.3）。
 *
 * - source=WAREHOUSE：从仓库领用，计入净消耗；source=PURCHASE：采购直发，计入 direct_qty（5.4）；
 * - status：1 正常 / 0 取消。**已发生领料的行不允许物理删除**，只能改数量或标记取消，
 *   且版本必须填写 change_reason；
 * - 唯一键 (bom_version_id, material_id)：同一版本内一个物料只能有一行。
 *
 * @property int $id
 * @property int $bom_version_id
 * @property int $material_id
 * @property string $qty
 * @property BomItemSource $source
 * @property int $status
 * @property string|null $remark
 */
class BomItem extends Model
{
    /** @use HasFactory<BomItemFactory> */
    use HasFactory;

    protected $table = 'bom_item';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'bom_version_id',
        'material_id',
        'qty',
        'source',
        'status',
        'remark',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'bom_version_id' => 'integer',
            'material_id' => 'integer',
            'qty' => 'decimal:3',
            'source' => BomItemSource::class,
            'status' => 'integer',
        ];
    }

    // ---------- 关系 ----------

    /**
     * @return BelongsTo<BomVersion, $this>
     */
    public function bomVersion(): BelongsTo
    {
        return $this->belongsTo(BomVersion::class, 'bom_version_id');
    }

    /**
     * @return BelongsTo<Material, $this>
     */
    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class, 'material_id');
    }

    // ---------- scope ----------

    /**
     * 有效行（status=1），计划量与领料可选行都只认这些。
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('bom_item.status', 1);
    }

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeCancelled(Builder $query): Builder
    {
        return $query->where('bom_item.status', 0);
    }

    /**
     * 采购直发行（《开发要求》5.4）。
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopePurchaseSource(Builder $query): Builder
    {
        return $query->where('bom_item.source', BomItemSource::PURCHASE->value);
    }

    /**
     * 仓库领用行。
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeWarehouseSource(Builder $query): Builder
    {
        return $query->where('bom_item.source', BomItemSource::WAREHOUSE->value);
    }

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeOfSource(Builder $query, BomItemSource|string|null $source): Builder
    {
        $value = BomItemSource::tryFromOrNull($source);

        return $value === null ? $query : $query->where('bom_item.source', $value->value);
    }

    // ---------- 辅助 ----------

    public function isEnabled(): bool
    {
        return (int) $this->status === 1;
    }

    /**
     * 是否采购直发（不走仓库库存）。
     */
    public function isDirect(): bool
    {
        return $this->source === BomItemSource::PURCHASE;
    }
}
