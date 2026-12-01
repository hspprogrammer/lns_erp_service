<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Qty;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 项目物料消耗汇总（《开发要求》4.5 / 5.5）。
 *
 * 报表**只读本表**，禁止实时 SUM(inventory_txn)（十一.5 / 9.1 性能要求）。
 * 增量维护由队列 Job 负责：
 *  - App\Jobs\UpdateProjectConsumption：出库 / 退库 / 直发确认后增量累加 issued/returned/scrap/direct；
 *  - App\Jobs\RecalculateProjectPlanned：BOM 发布后覆盖式重算 planned_qty。
 *
 * ⚠️ net_consumed 是 MySQL **STORED 生成列**（issued_qty - returned_qty）：
 *   - 绝对不能出现在 $fillable / $attributes / 任何 create()/update() 数组里，
 *     否则 MySQL 报 3105 "The value specified for generated column ... is not allowed"；
 *   - 本模型额外在 saving 事件里兜底剔除该字段，防止上层误赋值；
 *   - 只读展示走 cast（decimal:3）与 totalConsumed() / variance() 访问器。
 *
 * @property int $id
 * @property int $project_id
 * @property int $material_id
 * @property string $planned_qty
 * @property string $issued_qty
 * @property string $returned_qty
 * @property string $scrap_qty
 * @property string $direct_qty
 * @property-read string $net_consumed
 */
class ProjectMaterialSummary extends Model
{
    use HasFactory;

    protected $table = 'project_material_summary';

    /**
     * MySQL 生成列名（只读，不可写）。
     */
    public const GENERATED_COLUMN = 'net_consumed';

    /**
     * 可写字段：不含 net_consumed（生成列）。
     *
     * @var list<string>
     */
    protected $fillable = [
        'project_id',
        'material_id',
        'planned_qty',
        'issued_qty',
        'returned_qty',
        'scrap_qty',
        'direct_qty',
    ];

    /**
     * 模型默认值同样**不含 net_consumed**：生成列由 MySQL 自行计算。
     *
     * @var array<string, string>
     */
    protected $attributes = [
        'planned_qty' => '0.000',
        'issued_qty' => '0.000',
        'returned_qty' => '0.000',
        'scrap_qty' => '0.000',
        'direct_qty' => '0.000',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'project_id' => 'integer',
            'material_id' => 'integer',
            'planned_qty' => 'decimal:3',
            'issued_qty' => 'decimal:3',
            'returned_qty' => 'decimal:3',
            'scrap_qty' => 'decimal:3',
            'direct_qty' => 'decimal:3',
            // 生成列只读：读出来是字符串，写回去会被 saving 钩子剔除
            self::GENERATED_COLUMN => 'decimal:3',
        ];
    }

    /**
     * 生成列写保护：任何显式赋值都在落库前剔除。
     */
    protected static function booted(): void
    {
        static::saving(function (self $summary): void {
            if (array_key_exists(self::GENERATED_COLUMN, $summary->getAttributes())) {
                unset($summary[self::GENERATED_COLUMN]);
            }
        });
    }

    // ---------- 关系 ----------

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'project_id');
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
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeOfProject(Builder $query, int $projectId): Builder
    {
        return $query->where('project_material_summary.project_id', $projectId);
    }

    /**
     * @param  Builder<$this>  $query
     * @param  list<int|string>  $ids
     * @return Builder<$this>
     */
    public function scopeOfProjects(Builder $query, array $ids): Builder
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));

        return $ids === [] ? $query : $query->whereIn('project_material_summary.project_id', $ids);
    }

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeOfMaterial(Builder $query, int $materialId): Builder
    {
        return $query->where('project_material_summary.material_id', $materialId);
    }

    /**
     * 只看有消耗的汇总行（报表默认隐藏全 0 行）。
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeConsumed(Builder $query): Builder
    {
        return $query->where(function (Builder $q): void {
            $q->where('project_material_summary.issued_qty', '!=', 0)
                ->orWhere('project_material_summary.returned_qty', '!=', 0)
                ->orWhere('project_material_summary.scrap_qty', '!=', 0)
                ->orWhere('project_material_summary.direct_qty', '!=', 0);
        });
    }

    /**
     * 预加载物料（报表行展示编码 / 名称 / 规格 / 单位）。
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeWithMaterial(Builder $query): Builder
    {
        return $query->with(['material.category']);
    }

    // ---------- 只读派生量（《开发要求》5.5 统计口径） ----------

    /**
     * 净消耗 = issued_qty - returned_qty。
     * 优先用 MySQL 生成列的值（数据库真相），缺失时本地计算兜底。
     */
    public function netConsumed(): string
    {
        $stored = $this->getAttributes()[self::GENERATED_COLUMN] ?? null;

        if ($stored !== null && $stored !== '') {
            return Qty::normalize($stored);
        }

        return Qty::sub($this->issued_qty, $this->returned_qty);
    }

    /**
     * 项目总消耗 = 净消耗 + 采购直发（5.5：直发必须计入统计口径）。
     */
    public function totalConsumed(): string
    {
        return Qty::add($this->netConsumed(), $this->direct_qty);
    }

    /**
     * 差异 = 实际总消耗 − 计划消耗（正数表示超领）。
     */
    public function variance(): string
    {
        return Qty::sub($this->totalConsumed(), $this->planned_qty);
    }

    /**
     * 是否超计划（用于报表标红）。
     */
    public function isOverPlanned(): bool
    {
        return Qty::gt($this->totalConsumed(), $this->planned_qty);
    }
}
