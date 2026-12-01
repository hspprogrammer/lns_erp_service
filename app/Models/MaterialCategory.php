<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\MaterialCategoryFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * 物料分类（《开发要求》4.1）。
 *
 * 主数据，允许软删除；parent_id = 0 表示顶级分类（迁移用 NOT NULL DEFAULT 0，不用 NULL，
 * 便于前端一次性拉平后自行组树）。
 *
 * @property int $id
 * @property int $parent_id
 * @property string $name
 * @property int $sort
 */
class MaterialCategory extends Model
{
    /** @use HasFactory<MaterialCategoryFactory> */
    use HasFactory, SoftDeletes;

    protected $table = 'material_category';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'parent_id',
        'name',
        'sort',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'parent_id' => 'integer',
            'sort' => 'integer',
            'deleted_at' => 'datetime',
        ];
    }

    // ---------- 关系 ----------

    /**
     * @return BelongsTo<MaterialCategory, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /**
     * @return HasMany<MaterialCategory, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('sort');
    }

    /**
     * @return HasMany<Material, $this>
     */
    public function materials(): HasMany
    {
        return $this->hasMany(Material::class, 'category_id');
    }

    // ---------- scope ----------

    /**
     * 顶级分类。
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeRoots(Builder $query): Builder
    {
        return $query->where('material_category.parent_id', 0);
    }

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeOfParent(Builder $query, int $parentId): Builder
    {
        return $query->where('material_category.parent_id', $parentId);
    }

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeKeyword(Builder $query, ?string $keyword): Builder
    {
        $keyword = trim((string) $keyword);

        return $keyword === '' ? $query : $query->where('material_category.name', 'like', '%'.$keyword.'%');
    }

    /**
     * 默认排序：sort 升序、id 升序（前端树稳定）。
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('material_category.sort')->orderBy('material_category.id');
    }

    // ---------- 辅助 ----------

    public function isRoot(): bool
    {
        return (int) $this->parent_id === 0;
    }

    /**
     * 自身 + 所有子孙分类 ID（物料列表按分类过滤时，选父分类要带出子分类物料）。
     * 分类层级有限（一期两级），用递归查询即可；数据量上来后可改 closure table。
     *
     * @return list<int>
     */
    public function selfAndDescendantIds(): array
    {
        $ids = [(int) $this->id];
        $queue = [(int) $this->id];

        while ($queue !== []) {
            $children = self::query()
                ->whereIn('parent_id', $queue)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();

            $children = array_values(array_diff($children, $ids));

            if ($children === []) {
                break;
            }

            $ids = array_merge($ids, $children);
            $queue = $children;
        }

        return $ids;
    }
}
