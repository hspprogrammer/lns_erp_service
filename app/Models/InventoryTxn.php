<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\BizType;
use App\Support\Qty;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * 库存流水（《开发要求》4.2 / 十一.1）。
 *
 * 唯一真相来源：**只增不改**，禁止软删除、禁止 UPDATE（冲正用反向流水）。
 * change_qty 正入负出；before_qty / after_qty 记录变动前后快照，
 * inventory:reconcile 用 SUM(change_qty) 与 inventory.qty 对账
 * （DIRECT_OUT / SCRAP 不动库存，对账时排除，见 BizType::affectsInventory()）。
 *
 * @property int $id
 * @property BizType $biz_type
 * @property string|null $biz_no
 * @property int $material_id
 * @property int $warehouse_id
 * @property int $location_id
 * @property string $change_qty
 * @property string $before_qty
 * @property string $after_qty
 * @property int|null $project_id
 * @property int|null $bom_version_id
 * @property int|null $related_txn_id
 * @property int|null $operator_id
 * @property string|null $remark
 * @property Carbon $created_at
 */
class InventoryTxn extends Model
{
    use HasFactory;

    protected $table = 'inventory_txn';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'biz_type',
        'biz_no',
        'material_id',
        'warehouse_id',
        'location_id',
        'change_qty',
        'before_qty',
        'after_qty',
        'project_id',
        'bom_version_id',
        'related_txn_id',
        'operator_id',
        'remark',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'biz_type' => BizType::class,
            'material_id' => 'integer',
            'warehouse_id' => 'integer',
            'location_id' => 'integer',
            'change_qty' => 'decimal:3',
            'before_qty' => 'decimal:3',
            'after_qty' => 'decimal:3',
            'project_id' => 'integer',
            'bom_version_id' => 'integer',
            'related_txn_id' => 'integer',
            'operator_id' => 'integer',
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
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'project_id');
    }

    /**
     * 操作人。
     *
     * @return BelongsTo<User, $this>
     */
    public function operator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'operator_id');
    }

    /**
     * 退库指向的原出库流水（《开发要求》5.2）。
     *
     * @return BelongsTo<InventoryTxn, $this>
     */
    public function relatedTxn(): BelongsTo
    {
        return $this->belongsTo(self::class, 'related_txn_id');
    }

    /**
     * @return BelongsTo<BomVersion, $this>
     */
    public function bomVersion(): BelongsTo
    {
        return $this->belongsTo(BomVersion::class, 'bom_version_id');
    }

    // ---------- scope ----------

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeOfProject(Builder $query, ?int $projectId): Builder
    {
        return $projectId === null ? $query : $query->where('inventory_txn.project_id', $projectId);
    }

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeOfMaterial(Builder $query, ?int $materialId): Builder
    {
        return $materialId === null ? $query : $query->where('inventory_txn.material_id', $materialId);
    }

    /**
     * 数据权限过滤（《开发要求》3.2）。
     *
     * @param  Builder<$this>  $query
     * @param  list<int|string>  $ids
     * @param  bool  $includeWarehouseLess  是否同时包含 warehouse_id 为 NULL 的流水
     *                                      （DIRECT_OUT 采购直发等不绑定仓库的类型）
     * @return Builder<$this>
     */
    public function scopeOfWarehouses(Builder $query, array $ids, bool $includeWarehouseLess = false): Builder
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));

        if (! $includeWarehouseLess) {
            return $query->whereIn('inventory_txn.warehouse_id', $ids);
        }

        return $query->where(function ($q) use ($ids): void {
            $q->whereIn('inventory_txn.warehouse_id', $ids)
                ->orWhereNull('inventory_txn.warehouse_id');
        });
    }

    /**
     * 时间范围（《开发要求》8.2：所有列表支持时间范围），按 created_at 过滤，含边界。
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeBetweenDates(Builder $query, mixed $from = null, mixed $to = null): Builder
    {
        if ($from !== null && $from !== '') {
            $query->where('inventory_txn.created_at', '>=', $from);
        }

        if ($to !== null && $to !== '') {
            $query->where('inventory_txn.created_at', '<=', $to);
        }

        return $query;
    }

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeOfBizType(Builder $query, BizType|string|null $bizType): Builder
    {
        $value = BizType::tryFromOrNull($bizType);

        return $value === null ? $query : $query->where('inventory_txn.biz_type', $value->value);
    }

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeOfBizNo(Builder $query, ?string $bizNo): Builder
    {
        $bizNo = trim((string) $bizNo);

        return $bizNo === '' ? $query : $query->where('inventory_txn.biz_no', $bizNo);
    }

    /**
     * 扫码落地页：最近 N 条流水（《开发要求》6.3 最近 10 条）。
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeLatestFirst(Builder $query, int $limit = 0): Builder
    {
        $query->orderByDesc('inventory_txn.created_at')->orderByDesc('inventory_txn.id');

        return $limit > 0 ? $query->limit($limit) : $query;
    }

    // ---------- 辅助 ----------

    /**
     * 是否入库方向（change_qty > 0）。
     */
    public function isInbound(): bool
    {
        return Qty::gt($this->change_qty, '0');
    }

    /**
     * 是否影响 inventory.qty（对账口径）。
     */
    public function affectsInventory(): bool
    {
        return $this->biz_type instanceof BizType && $this->biz_type->affectsInventory();
    }
}
