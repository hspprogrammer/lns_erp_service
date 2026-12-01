<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ManageType;
use App\Support\ShortCode;
use Database\Factories\MaterialFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * 物料主数据（《开发要求》4.1 / 6.1）。
 *
 * - code：SKU 物料编码，全局唯一；
 * - qr_code：8 位 Base32 短码（去掉易混淆字符 0/O/1/I），二维码只编码
 *   https://{domain}/s/{shortCode}，禁止把业务信息编进码里（十一.4）；
 * - manage_type：一期只落地 QTY（遗留项 1）；
 * - safety_qty / purchase_price：文档外扩展字段，分别用于低库存预警与采购角色维护价格。
 *
 * @property int $id
 * @property string $code
 * @property string $name
 * @property string|null $spec
 * @property string $unit
 * @property int|null $category_id
 * @property ManageType $manage_type
 * @property string|null $qr_code
 * @property string $safety_qty
 * @property string|null $purchase_price
 * @property int $status
 * @property string|null $remark
 * @property-read string|null $qr_code_url
 */
class Material extends Model
{
    /** @use HasFactory<MaterialFactory> */
    use HasFactory, SoftDeletes;

    protected $table = 'material';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'code',
        'name',
        'spec',
        'unit',
        'category_id',
        'manage_type',
        'qr_code',
        'safety_qty',
        'purchase_price',
        'status',
        'remark',
    ];

    /**
     * 数量 decimal:3、金额 decimal:2（JSON 输出为字符串，见 docs/CONVENTIONS.md 2）。
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'category_id' => 'integer',
            'manage_type' => ManageType::class,
            'safety_qty' => 'decimal:3',
            'purchase_price' => 'decimal:2',
            'status' => 'integer',
            'deleted_at' => 'datetime',
        ];
    }

    // ---------- 关系 ----------

    /**
     * @return BelongsTo<MaterialCategory, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(MaterialCategory::class, 'category_id');
    }

    /**
     * 各仓库库存分布（扫码落地页 6.3 需要）。
     *
     * @return HasMany<Inventory, $this>
     */
    public function inventories(): HasMany
    {
        return $this->hasMany(Inventory::class, 'material_id');
    }

    /**
     * @return HasMany<InventoryTxn, $this>
     */
    public function txns(): HasMany
    {
        return $this->hasMany(InventoryTxn::class, 'material_id');
    }

    /**
     * @return HasMany<BomItem, $this>
     */
    public function bomItems(): HasMany
    {
        return $this->hasMany(BomItem::class, 'material_id');
    }

    // ---------- 访问器 ----------

    /**
     * 二维码内容 URL（《开发要求》6.1）：{qr_base_url}/s/{shortCode}。
     * 只拼短码，不含任何业务信息，物料改名无需重新打码。
     *
     * @return Attribute<string|null, never>
     */
    protected function qrCodeUrl(): Attribute
    {
        return Attribute::get(function (): ?string {
            $code = $this->qr_code;

            if (! is_string($code) || $code === '') {
                return null;
            }

            $base = rtrim((string) config('wms.qr_base_url', config('app.url')), '/');
            $prefix = (string) config('wms.qr_path_prefix', '/s/');

            return $base.'/'.trim($prefix, '/').'/'.$code;
        });
    }

    // ---------- scope ----------

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeEnabled(Builder $query): Builder
    {
        return $query->where('material.status', 1);
    }

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeDisabled(Builder $query): Builder
    {
        return $query->where('material.status', 0);
    }

    /**
     * 关键字：编码 / 名称 / 规格（《开发要求》7.2 物料列表）。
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
            $q->where('material.code', 'like', $like)
                ->orWhere('material.name', 'like', $like)
                ->orWhere('material.spec', 'like', $like);
        });
    }

    /**
     * 按分类过滤（支持传父分类：调用方先用 MaterialCategory::selfAndDescendantIds() 展开）。
     *
     * @param  Builder<$this>  $query
     * @param  list<int|string>  $categoryIds
     * @return Builder<$this>
     */
    public function scopeOfCategories(Builder $query, array $categoryIds): Builder
    {
        $ids = array_values(array_unique(array_map('intval', $categoryIds)));

        return $ids === [] ? $query : $query->whereIn('material.category_id', $ids);
    }

    /**
     * 已生成短码（批量打码时过滤掉无码物料）。
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeWithQrCode(Builder $query): Builder
    {
        return $query->whereNotNull('material.qr_code')->where('material.qr_code', '!=', '');
    }

    /**
     * 预加载分类（列表页常用）。
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeWithCategory(Builder $query): Builder
    {
        return $query->with('category');
    }

    // ---------- 辅助 ----------

    public function isEnabled(): bool
    {
        return (int) $this->status === 1;
    }

    public function hasQrCode(): bool
    {
        return is_string($this->qr_code) && $this->qr_code !== '';
    }

    /**
     * 生成并写入唯一短码（新建物料时调用，见《开发要求》6.1）。
     */
    public function assignQrCode(): string
    {
        $code = ShortCode::uniqueForMaterial();
        $this->qr_code = $code;

        return $code;
    }
}
