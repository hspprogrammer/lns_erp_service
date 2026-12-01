<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ErrorCode;
use App\Enums\ProjectStatus;
use App\Exceptions\BusinessException;
use App\Models\InventoryTxn;
use App\Models\Project;
use App\Models\ProjectMaterialSummary;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * 项目服务（《开发要求》4.3，docs/CONVENTIONS.md 7.1 C 组）。
 *
 * 规则：
 *  - code 全局唯一（FormRequest 校验 + DB 唯一索引兜底 40900）；
 *  - 状态只能单向前进一步：PLANNING→RUNNING→CLOSING→CLOSED，非法流转 40900；
 *  - CLOSED 项目只读，不可修改；
 *  - **已发生消耗的项目不可删除**（汇总表有消耗 或 存在项目相关流水）；
 *  - 消耗统计只读 project_material_summary，逻辑委托 ConsumptionService。
 */
class ProjectService
{
    /**
     * 允许的状态流转（单向，一步）。
     *
     * @var array<string, list<string>>
     */
    private const TRANSITIONS = [
        'PLANNING' => ['RUNNING'],
        'RUNNING' => ['CLOSING'],
        'CLOSING' => ['CLOSED'],
        'CLOSED' => [],
    ];

    public function __construct(private readonly ConsumptionService $consumption) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<Project>
     */
    public function paginate(array $filters, int $page = 1, int $size = 20): LengthAwarePaginator
    {
        $ownerId = (int) ($filters['owner_id'] ?? 0);

        return Project::query()
            ->keyword($filters['keyword'] ?? null)
            ->status($filters['status'] ?? null)
            ->when($ownerId > 0, fn ($query) => $query->ofOwner($ownerId))
            ->with('owner:id,name,username')
            ->orderByDesc('project.id')
            ->paginate(perPage: $size, page: $page);
    }

    public function find(int|string $id): Project
    {
        $key = (int) $id;

        $project = $key > 0 ? Project::query()->with('owner:id,name,username')->find($key) : null;

        if ($project === null) {
            throw new BusinessException(sprintf('项目[%s]不存在', (string) $id), ErrorCode::NOT_FOUND);
        }

        return $project;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): Project
    {
        $status = ProjectStatus::tryFromOrNull($data['status'] ?? null) ?? ProjectStatus::PLANNING;

        if (! in_array($status, [ProjectStatus::PLANNING, ProjectStatus::RUNNING], true)) {
            throw new BusinessException('新建项目状态只能是 PLANNING 或 RUNNING', ErrorCode::BUSINESS_CONFLICT);
        }

        try {
            return Project::query()->create([
                'code' => (string) $data['code'],
                'name' => (string) $data['name'],
                'owner_id' => $data['owner_id'] ?? null,
                'status' => $status->value,
                'start_at' => $data['start_at'] ?? null,
                'end_at' => $data['end_at'] ?? null,
                'remark' => $data['remark'] ?? null,
            ]);
        } catch (QueryException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                throw new BusinessException(sprintf('项目编码[%s]已存在', (string) $data['code']), ErrorCode::BUSINESS_CONFLICT);
            }

            throw $e;
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Project $project, array $data): Project
    {
        if ($project->status === ProjectStatus::CLOSED) {
            throw new BusinessException('项目已关闭，不可修改', ErrorCode::BUSINESS_CONFLICT);
        }

        $target = ProjectStatus::tryFromOrNull($data['status'] ?? null);

        if ($target !== null && $target !== $project->status) {
            $this->assertTransition($project->status, $target);
        }

        return DB::transaction(function () use ($project, $data, $target): Project {
            foreach (['code', 'name', 'owner_id', 'start_at', 'end_at', 'remark'] as $field) {
                if (array_key_exists($field, $data)) {
                    $project->{$field} = $data[$field];
                }
            }

            if ($target !== null) {
                $project->status = $target->value;
            }

            try {
                $project->save();
            } catch (QueryException $e) {
                if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                    throw new BusinessException(sprintf('项目编码[%s]已存在', (string) $project->code), ErrorCode::BUSINESS_CONFLICT);
                }

                throw $e;
            }

            return $project->refresh()->load('owner:id,name,username');
        });
    }

    /**
     * 删除（软删除）：已发生消耗的项目禁止删除。
     */
    public function delete(Project $project): void
    {
        if ($this->hasConsumption($project)) {
            throw new BusinessException(
                sprintf('项目[%s]已发生消耗，不可删除；如需停用请把状态流转到 CLOSED', $project->code),
                ErrorCode::BUSINESS_CONFLICT,
                ['project_id' => (int) $project->id],
            );
        }

        $project->delete();
    }

    /**
     * 项目消耗统计（只读 project_material_summary）。
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function consumption(Project $project, string $groupBy = 'material', array $filters = []): array
    {
        $result = $this->consumption->projectConsumption($project, $groupBy, $filters);

        return [
            'project' => [
                'id' => (int) $project->id,
                'code' => $project->code,
                'name' => $project->name,
                'status' => $project->status?->value,
                'status_label' => $project->status?->label(),
            ],
            'group_by' => $result['group_by'],
            'list' => $result['list'],
            'summary' => $result['summary'],
        ];
    }

    /**
     * 是否已发生消耗：汇总表有非零消耗 或 存在项目相关流水。
     */
    public function hasConsumption(Project $project): bool
    {
        if (ProjectMaterialSummary::query()->ofProject($project->id)->consumed()->exists()) {
            return true;
        }

        return InventoryTxn::query()->where('inventory_txn.project_id', $project->id)->exists();
    }

    private function assertTransition(ProjectStatus $from, ProjectStatus $to): void
    {
        $allowed = self::TRANSITIONS[$from->value] ?? [];

        if (! in_array($to->value, $allowed, true)) {
            throw new BusinessException(
                sprintf('项目状态不允许从[%s]流转到[%s]', $from->label(), $to->label()),
                ErrorCode::BUSINESS_CONFLICT,
                ['from' => $from->value, 'to' => $to->value, 'allowed' => $allowed],
            );
        }
    }
}
