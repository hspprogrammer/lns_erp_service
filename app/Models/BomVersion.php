<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\BomStatus;
use App\Enums\Discipline;
use Database\Factories\BomVersionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * BOM 版本（《开发要求》4.3 / 5.3，docs/CONVENTIONS.md 4.2）。
 *
 * 强制规则：
 *  1. 修改 BOM = 复制当前 EFFECTIVE 版本 → 生成 version_no+1 的 DRAFT → 编辑 → 发布；
 *  2. EFFECTIVE 版本**只读**（isEditable() 只认 DRAFT）；
 *  3. 发布时同项目同专业原 EFFECTIVE 置 OBSOLETE；
 *  4. 出库单必须冗余 bom_version_id 以便历史领料追溯到具体版本；
 *  5. 唯一键 (project_id, discipline, version_no)。
 *
 * BOM 版本不是主数据软删除对象（迁移未加 deleted_at）：历史版本靠 OBSOLETE 状态保留。
 *
 * @property int $id
 * @property int $project_id
 * @property Discipline $discipline
 * @property int $version_no
 * @property BomStatus $status
 * @property string|null $change_reason
 * @property int|null $created_by
 * @property Carbon|null $effective_at
 */
class BomVersion extends Model
{
    /** @use HasFactory<BomVersionFactory> */
    use HasFactory;

    protected $table = 'bom_version';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'project_id',
        'discipline',
        'version_no',
        'status',
        'change_reason',
        'created_by',
        'effective_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'project_id' => 'integer',
            'discipline' => Discipline::class,
            'version_no' => 'integer',
            'status' => BomStatus::class,
            'created_by' => 'integer',
            'effective_at' => 'datetime',
        ];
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
     * BOM 行（含物料，版本对比 / 领料选择都要用）。
     *
     * @return HasMany<BomItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(BomItem::class, 'bom_version_id')->orderBy('bom_item.id');
    }

    /**
     * 创建人。
     *
     * @return BelongsTo<User, $this>
     */
    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * 引用了本版本的出库单（追溯历史领料）。
     *
     * @return HasMany<OutboundOrder, $this>
     */
    public function outboundOrders(): HasMany
    {
        return $this->hasMany(OutboundOrder::class, 'bom_version_id');
    }

    // ---------- scope ----------

    /**
     * 生效版本（《开发要求》5.5 计划量口径）。
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeEffective(Builder $query): Builder
    {
        return $query->where('bom_version.status', BomStatus::EFFECTIVE->value);
    }

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeDraft(Builder $query): Builder
    {
        return $query->where('bom_version.status', BomStatus::DRAFT->value);
    }

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeObsolete(Builder $query): Builder
    {
        return $query->where('bom_version.status', BomStatus::OBSOLETE->value);
    }

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeOfProject(Builder $query, int $projectId): Builder
    {
        return $query->where('bom_version.project_id', $projectId);
    }

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeOfDiscipline(Builder $query, Discipline|string|null $discipline): Builder
    {
        $value = Discipline::tryFromOrNull($discipline);

        return $value === null ? $query : $query->where('bom_version.discipline', $value->value);
    }

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeStatus(Builder $query, BomStatus|string|null $status): Builder
    {
        $value = BomStatus::tryFromOrNull($status);

        return $value === null ? $query : $query->where('bom_version.status', $value->value);
    }

    // ---------- 辅助 ----------

    /**
     * 是否可编辑：只有 DRAFT 可改，EFFECTIVE / OBSOLETE 一律只读（十一.3）。
     */
    public function isEditable(): bool
    {
        return $this->status === BomStatus::DRAFT;
    }

    public function isDraft(): bool
    {
        return $this->status === BomStatus::DRAFT;
    }

    public function isEffective(): bool
    {
        return $this->status === BomStatus::EFFECTIVE;
    }

    public function isObsolete(): bool
    {
        return $this->status === BomStatus::OBSOLETE;
    }

    /**
     * 该 BOM 版本是否已被领料引用（被引用后 BOM 行不允许物理删除，只能改数量或标记取消）。
     */
    public function hasOutbound(): bool
    {
        return $this->outboundOrders()->exists();
    }

    /**
     * 计算下一个版本号（同项目同专业内自增，创建草稿时用）。
     */
    public static function nextVersionNo(int $projectId, Discipline|string $discipline): int
    {
        $value = Discipline::tryFromOrNull($discipline);

        if ($value === null) {
            return 1;
        }

        $max = (int) static::query()
            ->where('project_id', $projectId)
            ->where('discipline', $value->value)
            ->max('version_no');

        return $max + 1;
    }
}
