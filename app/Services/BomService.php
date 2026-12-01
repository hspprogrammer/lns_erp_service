<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\BizType;
use App\Enums\BomItemSource;
use App\Enums\BomStatus;
use App\Enums\Discipline;
use App\Enums\ErrorCode;
use App\Enums\OutboundStatus;
use App\Exceptions\BusinessException;
use App\Jobs\RecalculateProjectPlanned;
use App\Models\BomItem;
use App\Models\BomVersion;
use App\Models\InventoryTxn;
use App\Models\OutboundOrderItem;
use App\Models\Project;
use App\Models\User;
use App\Support\Qty;
use Illuminate\Support\Facades\DB;

/**
 * BOM 版本服务（《开发要求》4.3 / 5.3，docs/CONVENTIONS.md 7.3 BOM 规则）。
 *
 * 规则：
 *  - EFFECTIVE / OBSOLETE **只读**，编辑一律 40900；改 BOM = 复制成 version_no+1 的 DRAFT；
 *  - 同项目同专业只允许一个 DRAFT（已存在 → 40900 并在 data.id 返回其主键）；
 *  - 已发生领料的 BOM 行禁止物理删除（只能改 qty 或 status=0），按
 *    outbound_order_item.bom_item_id / outbound_order_item+outbound_order / inventory_txn(OUT) 三处校验；
 *  - 发布：DRAFT→EFFECTIVE，同项目同专业原 EFFECTIVE→OBSOLETE，写 effective_at，
 *    事务提交后 dispatch RecalculateProjectPlanned 重算 planned_qty；
 *  - 仅 DRAFT 可删除。
 */
class BomService
{
    /**
     * 项目的 BOM 版本列表，按 discipline 分组。
     *
     * @return array{list: list<array<string, mixed>>}
     */
    public function versions(Project $project, ?string $discipline = null, ?string $status = null): array
    {
        $versions = BomVersion::query()
            ->ofProject($project->id)
            ->ofDiscipline($discipline)
            ->status($status)
            ->with('createdByUser:id,name,username')
            ->withCount('items')
            ->withCount(['items as active_items_count' => function ($query): void {
                $query->where('bom_item.status', 1);
            }])
            ->orderBy('bom_version.discipline')
            ->orderByDesc('bom_version.version_no')
            ->get();

        $wanted = Discipline::tryFromOrNull($discipline);
        $groups = [];

        foreach (Discipline::cases() as $case) {
            if ($wanted !== null && $wanted !== $case) {
                continue;
            }

            $groups[$case->value] = [
                'discipline' => $case->value,
                'discipline_label' => $case->label(),
                'versions' => [],
            ];
        }

        foreach ($versions as $version) {
            $key = $version->discipline instanceof Discipline ? $version->discipline->value : Discipline::ELEC->value;

            if (! isset($groups[$key])) {
                continue;
            }

            $groups[$key]['versions'][] = $version;
        }

        foreach ($groups as $key => $group) {
            $groups[$key]['version_count'] = count($group['versions']);
        }

        return ['list' => array_values($groups)];
    }

    public function find(int|string $id): BomVersion
    {
        $key = (int) $id;

        $version = $key > 0 ? BomVersion::query()->with(['items.material', 'project', 'createdByUser:id,name,username'])->find($key) : null;

        if ($version === null) {
            throw new BusinessException(sprintf('BOM 版本[%s]不存在', (string) $id), ErrorCode::NOT_FOUND);
        }

        $this->markIssuedItems($version);

        return $version;
    }

    /**
     * 新建草稿：基于当前 EFFECTIVE（或指定 based_on_version_id）复制明细；无基础版本则为 version_no=1 的空草稿。
     *
     * @param  array<string, mixed>  $data
     */
    public function createDraft(Project $project, array $data, User $user): BomVersion
    {
        $discipline = Discipline::tryFromOrNull($data['discipline'] ?? null);

        if ($discipline === null) {
            throw new BusinessException('专业（discipline）不合法', ErrorCode::VALIDATION_FAILED);
        }

        if (! $project->allowsBusiness()) {
            throw new BusinessException('项目已关闭，不可新建 BOM 草稿', ErrorCode::BUSINESS_CONFLICT);
        }

        $existingDraft = BomVersion::query()
            ->ofProject($project->id)
            ->ofDiscipline($discipline)
            ->draft()
            ->first();

        if ($existingDraft !== null) {
            throw new BusinessException(
                sprintf('%s 专业已存在草稿版本 V%d，同一项目同一专业只允许一个草稿', $discipline->label(), (int) $existingDraft->version_no),
                ErrorCode::BUSINESS_CONFLICT,
                ['id' => (int) $existingDraft->id, 'version_no' => (int) $existingDraft->version_no, 'status' => BomStatus::DRAFT->value],
            );
        }

        $base = $this->resolveBaseVersion($project, $discipline, (int) ($data['based_on_version_id'] ?? 0));

        return DB::transaction(function () use ($project, $discipline, $base, $data, $user): BomVersion {
            $version = BomVersion::query()->create([
                'project_id' => $project->id,
                'discipline' => $discipline->value,
                'version_no' => BomVersion::nextVersionNo($project->id, $discipline),
                'status' => BomStatus::DRAFT->value,
                'change_reason' => $data['change_reason'] ?? null,
                'created_by' => $user->id,
                'effective_at' => null,
            ]);

            if ($base !== null) {
                $this->copyItems($base, $version);
            }

            return $version->refresh()->load(['items.material', 'project', 'createdByUser:id,name,username']);
        });
    }

    /**
     * 整体提交草稿明细（items 未包含的行视为删除，受"已领料不可删"保护）。
     *
     * @param  array<string, mixed>  $data
     */
    public function updateItems(BomVersion $version, array $data, User $user): BomVersion
    {
        $this->assertEditable($version);

        $items = $data['items'] ?? [];
        $items = is_array($items) ? $items : [];
        $keepMaterialIds = array_values(array_unique(array_map(
            static fn (array $row): int => (int) ($row['material_id'] ?? 0),
            $items,
        )));

        return DB::transaction(function () use ($version, $data, $items, $keepMaterialIds): BomVersion {
            /** @var BomVersion|null $locked */
            $locked = BomVersion::query()->whereKey($version->id)->lockForUpdate()->first();

            if ($locked === null) {
                throw new BusinessException('BOM 版本不存在', ErrorCode::NOT_FOUND);
            }

            $this->assertEditable($locked);

            $existing = $locked->items()->get()->keyBy(static fn (BomItem $item): int => (int) $item->material_id);

            // 1) 被整体提交移除的行：已发生领料则禁止物理删除
            foreach ($existing as $materialId => $item) {
                if (in_array((int) $materialId, $keepMaterialIds, true)) {
                    continue;
                }

                $this->assertNotIssued($locked, $item);
            }

            // 2) 新增 / 更新
            foreach ($items as $row) {
                $materialId = (int) ($row['material_id'] ?? 0);
                $attributes = [
                    'qty' => Qty::normalize($row['qty'] ?? 0),
                    'source' => (string) ($row['source'] ?? 'WAREHOUSE'),
                    'status' => isset($row['status']) ? (int) $row['status'] : 1,
                    'remark' => $row['remark'] ?? null,
                ];

                $current = $existing->get($materialId);

                if ($current !== null) {
                    $current->fill($attributes)->save();
                } else {
                    BomItem::query()->create([
                        'bom_version_id' => $locked->id,
                        'material_id' => $materialId,
                    ] + $attributes);
                }
            }

            // 3) 删除未提交且未被领料的行
            $removeIds = [];
            foreach ($existing as $materialId => $item) {
                if (! in_array((int) $materialId, $keepMaterialIds, true)) {
                    $removeIds[] = (int) $item->id;
                }
            }

            if ($removeIds !== []) {
                BomItem::query()->whereIn('id', $removeIds)->delete();
            }

            if (trim((string) ($data['change_reason'] ?? '')) !== '') {
                $locked->change_reason = trim((string) $data['change_reason']);
                $locked->save();
            }

            return $locked->refresh()->load(['items.material', 'project', 'createdByUser:id,name,username']);
        });
    }

    /**
     * 发布：DRAFT → EFFECTIVE，原 EFFECTIVE → OBSOLETE，提交后重算 planned_qty。
     */
    public function publish(BomVersion $version, ?string $changeReason, User $user): BomVersion
    {
        if (! $version->isDraft()) {
            throw new BusinessException(
                sprintf('只有草稿版本可发布，当前版本状态为[%s]', $version->status instanceof BomStatus ? $version->status->label() : (string) $version->status),
                ErrorCode::BUSINESS_CONFLICT,
            );
        }

        $project = $version->project ?? $this->projectOf((int) $version->project_id);

        if (! $project->allowsBusiness()) {
            throw new BusinessException('项目已关闭，不可发布 BOM', ErrorCode::BUSINESS_CONFLICT);
        }

        $reason = trim((string) $changeReason);

        // 首个版本（version_no=1）允许不填变更原因
        if ($reason === '' && (int) $version->version_no > 1) {
            throw new BusinessException('发布 BOM 版本必须填写变更原因（change_reason）', ErrorCode::VALIDATION_FAILED);
        }

        $published = DB::transaction(function () use ($version, $reason): BomVersion {
            BomVersion::query()
                ->where('project_id', $version->project_id)
                ->where('discipline', $version->discipline instanceof Discipline ? $version->discipline->value : Discipline::ELEC->value)
                ->where('status', BomStatus::EFFECTIVE->value)
                ->where('id', '!=', $version->id)
                ->lockForUpdate()
                ->get()
                ->each(function (BomVersion $old): void {
                    $old->status = BomStatus::OBSOLETE->value;
                    $old->save();
                });

            $version->status = BomStatus::EFFECTIVE->value;
            $version->effective_at = now();

            if ($reason !== '') {
                $version->change_reason = $reason;
            }

            $version->save();

            return $version->refresh();
        });

        // 事务提交后重算计划量（Job 内部 afterCommit=true）
        RecalculateProjectPlanned::dispatch((int) $published->project_id)->afterCommit();

        return $published->load(['items.material', 'project', 'createdByUser:id,name,username']);
    }

    /**
     * 删除：仅 DRAFT 可删（明细随外键级联）。
     */
    public function delete(BomVersion $version): void
    {
        if (! $version->isDraft()) {
            throw new BusinessException(
                sprintf('只有草稿版本可删除，当前版本状态为[%s]', $version->status instanceof BomStatus ? $version->status->label() : (string) $version->status),
                ErrorCode::BUSINESS_CONFLICT,
            );
        }

        DB::transaction(function () use ($version): void {
            BomItem::query()->where('bom_version_id', $version->id)->delete();
            $version->delete();
        });
    }

    /**
     * 版本对比：added / removed / changed（带 before_/after_）+ summary 计数。
     *
     * @return array<string, mixed>
     */
    public function diff(BomVersion $a, BomVersion $b): array
    {
        if ((int) $a->project_id !== (int) $b->project_id) {
            throw new BusinessException('只能对比同一项目下的 BOM 版本', ErrorCode::BUSINESS_CONFLICT);
        }

        $aItems = $a->items()->with('material')->get()->keyBy(static fn (BomItem $item): int => (int) $item->material_id);
        $bItems = $b->items()->with('material')->get()->keyBy(static fn (BomItem $item): int => (int) $item->material_id);

        $added = [];
        $removed = [];
        $changed = [];
        $unchanged = 0;

        foreach ($bItems as $materialId => $new) {
            $old = $aItems->get($materialId);

            if ($old === null) {
                $added[] = $this->diffLine($new);

                continue;
            }

            $qtyChanged = ! Qty::eq($old->qty, $new->qty);
            $sourceChanged = $old->source !== $new->source;
            $statusChanged = (int) $old->status !== (int) $new->status;

            if (! $qtyChanged && ! $sourceChanged && ! $statusChanged) {
                $unchanged++;

                continue;
            }

            $changed[] = $this->diffLine($new) + [
                'before_qty' => Qty::normalize($old->qty),
                'after_qty' => Qty::normalize($new->qty),
                'before_source' => $old->source instanceof BomItemSource ? $old->source->value : (string) $old->source,
                'after_source' => $new->source instanceof BomItemSource ? $new->source->value : (string) $new->source,
                'before_status' => (int) $old->status,
                'after_status' => (int) $new->status,
                'before_remark' => $old->remark,
                'qty_changed' => $qtyChanged,
                'source_changed' => $sourceChanged,
                'status_changed' => $statusChanged,
            ];
        }

        foreach ($aItems as $materialId => $old) {
            if (! $bItems->has($materialId)) {
                $removed[] = $this->diffLine($old);
            }
        }

        return [
            'version_a' => $this->versionBrief($a),
            'version_b' => $this->versionBrief($b),
            'added' => $added,
            'removed' => $removed,
            'changed' => $changed,
            'summary' => [
                'added' => count($added),
                'removed' => count($removed),
                'changed' => count($changed),
                'unchanged' => $unchanged,
                'a_item_count' => $aItems->count(),
                'b_item_count' => $bItems->count(),
            ],
        ];
    }

    // ---------- 内部 ----------

    /**
     * @return array<string, mixed>
     */
    private function versionBrief(BomVersion $version): array
    {
        return [
            'id' => (int) $version->id,
            'project_id' => (int) $version->project_id,
            'discipline' => $version->discipline instanceof Discipline ? $version->discipline->value : (string) $version->discipline,
            'version_no' => (int) $version->version_no,
            'status' => $version->status instanceof BomStatus ? $version->status->value : (string) $version->status,
            'status_label' => $version->status instanceof BomStatus ? $version->status->label() : null,
            'change_reason' => $version->change_reason,
            'effective_at' => $version->effective_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function diffLine(BomItem $item): array
    {
        $material = $item->material;

        return [
            'material_id' => (int) $item->material_id,
            'material_code' => $material?->code,
            'material_name' => $material?->name,
            'spec' => $material?->spec,
            'unit' => $material?->unit,
            'qty' => Qty::normalize($item->qty),
            'source' => $item->source instanceof BomItemSource ? $item->source->value : (string) $item->source,
            'status' => (int) $item->status,
            'remark' => $item->remark,
        ];
    }

    private function resolveBaseVersion(Project $project, Discipline $discipline, int $basedOnVersionId): ?BomVersion
    {
        if ($basedOnVersionId <= 0) {
            return $project->effectiveBomVersion($discipline);
        }

        $base = BomVersion::query()
            ->ofProject($project->id)
            ->ofDiscipline($discipline)
            ->find($basedOnVersionId);

        if ($base === null) {
            throw new BusinessException(
                sprintf('基础 BOM 版本[%d]不存在或不属于该项目/专业', $basedOnVersionId),
                ErrorCode::NOT_FOUND,
            );
        }

        return $base;
    }

    private function copyItems(BomVersion $from, BomVersion $to): void
    {
        $now = now();
        $rows = [];

        foreach ($from->items()->get() as $item) {
            $rows[] = [
                'bom_version_id' => $to->id,
                'material_id' => (int) $item->material_id,
                'qty' => Qty::normalize($item->qty),
                'source' => $item->source instanceof BomItemSource ? $item->source->value : (string) $item->source,
                'status' => (int) $item->status,
                'remark' => $item->remark,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($rows !== []) {
            BomItem::query()->insert($rows);
        }
    }

    private function assertEditable(BomVersion $version): void
    {
        if (! $version->isEditable()) {
            throw new BusinessException(
                sprintf('BOM 版本 V%d 状态为[%s]，只有草稿（DRAFT）可编辑', (int) $version->version_no, $version->status instanceof BomStatus ? $version->status->label() : (string) $version->status),
                ErrorCode::BUSINESS_CONFLICT,
                ['id' => (int) $version->id, 'status' => $version->status instanceof BomStatus ? $version->status->value : null],
            );
        }
    }

    /**
     * 已发生领料的行禁止物理删除（只能改 qty 或 status=0）。
     */
    private function assertNotIssued(BomVersion $version, BomItem $item): void
    {
        if (! $this->materialIssued((int) $version->project_id, (int) $item->material_id, (int) $item->id)) {
            return;
        }

        $code = $item->material?->code ?? ('#'.$item->material_id);

        throw new BusinessException(
            sprintf('物料[%s]已发生领料，该 BOM 行不可删除；请把数量改为 0 或将 status 置为 0（取消）', $code),
            ErrorCode::BUSINESS_CONFLICT,
            [
                'bom_item_id' => (int) $item->id,
                'material_id' => (int) $item->material_id,
                'material_code' => $code,
            ],
        );
    }

    /**
     * 三处校验：outbound_order_item.bom_item_id 直接引用 / 同项目同物料的未取消领料单行 / inventory_txn(OUT)。
     */
    private function materialIssued(int $projectId, int $materialId, int $bomItemId): bool
    {
        if ($bomItemId > 0 && OutboundOrderItem::query()->where('outbound_order_item.bom_item_id', $bomItemId)->exists()) {
            return true;
        }

        return in_array($materialId, $this->issuedMaterialIds($projectId), true);
    }

    /**
     * 本项目已发生领料的物料 ID 集合（未取消领料单明细 ∪ OUT 流水）。
     *
     * @return list<int>
     */
    private function issuedMaterialIds(int $projectId): array
    {
        $fromOrders = OutboundOrderItem::query()
            ->join('outbound_order', 'outbound_order.id', '=', 'outbound_order_item.order_id')
            ->where('outbound_order.project_id', $projectId)
            ->where('outbound_order.status', '!=', OutboundStatus::CANCELLED->value)
            ->pluck('outbound_order_item.material_id')
            ->map(static fn ($value): int => (int) $value)
            ->all();

        $fromTxns = InventoryTxn::query()
            ->where('inventory_txn.project_id', $projectId)
            ->where('inventory_txn.biz_type', BizType::OUT->value)
            ->pluck('inventory_txn.material_id')
            ->map(static fn ($value): int => (int) $value)
            ->all();

        return array_values(array_unique(array_merge($fromOrders, $fromTxns)));
    }

    /**
     * 给明细行打上 locked_by_outbound 标记（前端 BOM 编辑器据此禁用"删除行"按钮）。
     */
    private function markIssuedItems(BomVersion $version): void
    {
        if (! $version->relationLoaded('items')) {
            return;
        }

        $issued = $this->issuedMaterialIds((int) $version->project_id);

        foreach ($version->items as $item) {
            $item->setAttribute('locked_by_outbound', in_array((int) $item->material_id, $issued, true));
        }
    }

    private function projectOf(int $projectId): Project
    {
        $project = Project::query()->find($projectId);

        if ($project === null) {
            throw new BusinessException(sprintf('项目[%d]不存在', $projectId), ErrorCode::NOT_FOUND);
        }

        return $project;
    }
}
