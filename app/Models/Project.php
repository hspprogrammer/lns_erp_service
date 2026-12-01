<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\BomStatus;
use App\Enums\Discipline;
use App\Enums\ProjectStatus;
use Database\Factories\ProjectFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * 项目主数据（《开发要求》4.3）。
 *
 * 主数据允许软删除。项目是 BOM、领料、退库、消耗统计的组织单位；
 * 一个项目按专业（discipline）拆分 BOM，统计消耗时合并（5.5 / 遗留项 6）。
 * start_at / end_at 在迁移中是 DATE 列，cast 用 'date'（Carbon 日期，JSON 由 Resource 决定格式）。
 *
 * @property int $id
 * @property string $code
 * @property string $name
 * @property int|null $owner_id
 * @property ProjectStatus $status
 * @property Carbon|null $start_at
 * @property Carbon|null $end_at
 * @property string|null $remark
 */
class Project extends Model
{
    /** @use HasFactory<ProjectFactory> */
    use HasFactory, SoftDeletes;

    protected $table = 'project';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'code',
        'name',
        'owner_id',
        'status',
        'start_at',
        'end_at',
        'remark',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'owner_id' => 'integer',
            'status' => ProjectStatus::class,
            'start_at' => 'date',
            'end_at' => 'date',
            'deleted_at' => 'datetime',
        ];
    }

    // ---------- 关系 ----------

    /**
     * 项目负责人。
     *
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /**
     * 全部 BOM 版本（含 DRAFT / OBSOLETE，用于版本列表与 diff）。
     *
     * @return HasMany<BomVersion, $this>
     */
    public function bomVersions(): HasMany
    {
        return $this->hasMany(BomVersion::class, 'project_id')
            ->orderBy('discipline')
            ->orderByDesc('version_no');
    }

    /**
     * 当前生效的 BOM 版本（各专业最多一条）。
     *
     * @return HasMany<BomVersion, $this>
     */
    public function effectiveBomVersions(): HasMany
    {
        return $this->hasMany(BomVersion::class, 'project_id')
            ->where('bom_version.status', BomStatus::EFFECTIVE->value);
    }

    /**
     * @return HasMany<OutboundOrder, $this>
     */
    public function outboundOrders(): HasMany
    {
        return $this->hasMany(OutboundOrder::class, 'project_id');
    }

    /**
     * @return HasMany<ReturnOrder, $this>
     */
    public function returnOrders(): HasMany
    {
        return $this->hasMany(ReturnOrder::class, 'project_id');
    }

    /**
     * @return HasMany<InboundOrder, $this>
     */
    public function inboundOrders(): HasMany
    {
        return $this->hasMany(InboundOrder::class, 'project_id');
    }

    /**
     * @return HasMany<PurchaseOrder, $this>
     */
    public function purchaseOrders(): HasMany
    {
        return $this->hasMany(PurchaseOrder::class, 'project_id');
    }

    /**
     * 项目物料消耗汇总（报表数据源，《开发要求》4.5 / 5.5）。
     *
     * @return HasMany<ProjectMaterialSummary, $this>
     */
    public function summaries(): HasMany
    {
        return $this->hasMany(ProjectMaterialSummary::class, 'project_id');
    }

    /**
     * @return HasMany<InventoryTxn, $this>
     */
    public function txns(): HasMany
    {
        return $this->hasMany(InventoryTxn::class, 'project_id');
    }

    // ---------- scope ----------

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeStatus(Builder $query, ProjectStatus|string|null $status): Builder
    {
        $value = ProjectStatus::tryFromOrNull($status);

        return $value === null ? $query : $query->where('project.status', $value->value);
    }

    /**
     * 进行中（领料 / BOM 编辑的默认筛选）。
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeRunning(Builder $query): Builder
    {
        return $query->where('project.status', ProjectStatus::RUNNING->value);
    }

    /**
     * 未关闭（仍可发生业务）。
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeNotClosed(Builder $query): Builder
    {
        return $query->where('project.status', '!=', ProjectStatus::CLOSED->value);
    }

    /**
     * 关键字：项目编码 / 名称。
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
            $q->where('project.code', 'like', $like)
                ->orWhere('project.name', 'like', $like);
        });
    }

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeOfOwner(Builder $query, int $ownerId): Builder
    {
        return $query->where('project.owner_id', $ownerId);
    }

    // ---------- 辅助 ----------

    public function isRunning(): bool
    {
        return $this->status === ProjectStatus::RUNNING;
    }

    public function isClosed(): bool
    {
        return $this->status === ProjectStatus::CLOSED;
    }

    /**
     * 是否允许发生业务（领料 / 退库 / BOM 发布）。
     */
    public function allowsBusiness(): bool
    {
        return $this->status instanceof ProjectStatus && $this->status->allowsBusiness();
    }

    /**
     * 取指定专业的当前生效 BOM 版本（没有返回 null）。
     */
    public function effectiveBomVersion(Discipline|string $discipline): ?BomVersion
    {
        $value = Discipline::tryFromOrNull($discipline);

        if ($value === null) {
            return null;
        }

        return $this->bomVersions()
            ->where('bom_version.discipline', $value->value)
            ->where('bom_version.status', BomStatus::EFFECTIVE->value)
            ->first();
    }
}
