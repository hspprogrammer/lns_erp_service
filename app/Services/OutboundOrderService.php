<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\BizType;
use App\Enums\BomStatus;
use App\Enums\ErrorCode;
use App\Enums\OutboundStatus;
use App\Exceptions\BusinessException;
use App\Http\Requests\BaseApiRequest;
use App\Http\Requests\Outbound\OutboundIndexRequest;
use App\Jobs\UpdateProjectConsumption;
use App\Models\BomItem;
use App\Models\BomVersion;
use App\Models\InventoryTxn;
use App\Models\OutboundOrder;
use App\Models\Project;
use App\Models\User;
use App\Support\OrderNoGenerator;
use App\Support\Qty;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * 领料出库单服务（A 组，《开发要求》5.1，docs/CONVENTIONS.md §7.3）。
 *
 * 状态机：DRAFT → SUBMITTED → APPROVED → CONFIRMED（前置可 CANCELLED，reject 回 DRAFT）。
 * 强校验：apply_qty ≤ 剩余可领（BOM 需求 − 已领 + 已退），超出行 exceed=1，
 * 审批需 allow_exceed=true 放行；确认逐行 InventoryService::decrease(OUT) 并
 * dispatch UpdateProjectConsumption(afterCommit)；重复确认 → 40900。
 */
class OutboundOrderService
{
    public function __construct(private readonly InventoryService $inventoryService) {}

    /**
     * 列表：分页 + 关键字 + 状态/项目/仓库/申请人 + 时间范围，数据权限过滤。
     */
    public function paginate(OutboundIndexRequest $request, User $user): LengthAwarePaginator
    {
        $warehouseIds = $this->resolveWarehouseScope($request, $user);
        [$start, $end] = $request->dateRange();

        ['page' => $page, 'size' => $size] = $request->pagination();

        $query = OutboundOrder::query()
            ->ofWarehouses($warehouseIds)
            ->status($request->input('status'))
            ->keyword($request->keyword())
            ->ofProject($this->intOrNull($request, 'project_id'))
            ->ofApplicant($this->intOrNull($request, 'applicant_id'))
            ->betweenDates($start, $end)
            ->with(['project', 'warehouse', 'bomVersion', 'applicant', 'approver', 'confirmedBy']);

        // pending_me=1：我申请的 + （持有 outbound.approve 时）全部待审批
        if ($request->boolean('pending_me')) {
            $userId = $user->id;
            $canApprove = $user->can('outbound.approve');
            $query->where(function ($q) use ($userId, $canApprove): void {
                $q->where('outbound_order.applicant_id', $userId);
                if ($canApprove) {
                    $q->orWhere('outbound_order.status', OutboundStatus::SUBMITTED->value);
                }
            });
        }

        return $query->orderByDesc('outbound_order.id')
            ->paginate($size, ['*'], 'page', $page);
    }

    /**
     * 详情（含明细），越权 40301；明细附带 returned_qty / returnable_qty（前端退库页契约）。
     */
    public function find(int $id, User $user): OutboundOrder
    {
        /** @var OutboundOrder $order */
        $order = OutboundOrder::query()
            ->with(['project', 'warehouse', 'bomVersion', 'applicant', 'approver', 'confirmedBy', 'items.material'])
            ->findOrFail($id);

        $user->assertCanAccessWarehouse($order->warehouse_id);

        $returned = $this->returnedByMaterial((int) $order->project_id);

        foreach ($order->items as $item) {
            $returnedQty = Qty::add(
                $returned[$item->material_id]['good'] ?? Qty::zero(),
                $returned[$item->material_id]['scrap'] ?? Qty::zero(),
            );
            $item->setAttribute('returned_qty', $returnedQty);
            $item->setAttribute('returnable_qty', Qty::max(Qty::sub($item->effectiveQty(), $returnedQty), Qty::zero()));
        }

        return $order;
    }

    /**
     * 领料页 BOM 行（§7.1 交付要求 4）：需求 / 已领 / 已退 / 剩余可领。
     *
     * @return list<array<string, mixed>>
     */
    public function bomLines(int $projectId, ?int $bomVersionId = null): array
    {
        $project = Project::query()->findOrFail($projectId);

        if ($bomVersionId !== null) {
            $versions = BomVersion::query()
                ->whereKey($bomVersionId)
                ->where('project_id', $project->id)
                ->with('items.material')
                ->get();

            if ($versions->isEmpty()) {
                throw new BusinessException('BOM 版本不存在或不属于该项目', ErrorCode::NOT_FOUND);
            }
        } else {
            $versions = $project->effectiveBomVersions()->with('items.material')->get();
        }

        $issued = $this->issuedByMaterial($project->id);
        $returned = $this->returnedByMaterial($project->id);

        $lines = [];

        foreach ($versions as $version) {
            foreach ($version->items as $item) {
                if (! $item->isEnabled()) {
                    continue;
                }

                $bomQty = Qty::normalize($item->qty);
                $issuedQty = $issued[$item->material_id] ?? Qty::zero();
                $returnedQty = Qty::add(
                    $returned[$item->material_id]['good'] ?? Qty::zero(),
                    $returned[$item->material_id]['scrap'] ?? Qty::zero(),
                );

                $lines[] = [
                    'bom_item_id' => $item->id,
                    'bom_version_id' => $version->id,
                    'version_no' => $version->version_no,
                    'discipline' => $version->discipline?->value ?? (string) $version->discipline,
                    'material_id' => $item->material_id,
                    'material' => [
                        'id' => $item->material?->id ?? $item->material_id,
                        'code' => $item->material?->code,
                        'name' => $item->material?->name,
                        'spec' => $item->material?->spec,
                        'unit' => $item->material?->unit,
                    ],
                    'source' => $item->source?->value ?? (string) $item->source,
                    'bom_qty' => $bomQty,
                    'issued_qty' => $issuedQty,
                    'returned_qty' => $returnedQty,
                    'remaining_qty' => Qty::add(Qty::sub($bomQty, $issuedQty), $returnedQty),
                ];
            }
        }

        return $lines;
    }

    /**
     * 项目累计出库（按物料，OUT 流水口径）：material_id => qty。
     *
     * @return array<int, string>
     */
    public function issuedByMaterial(int $projectId): array
    {
        $rows = InventoryTxn::query()
            ->select('material_id', DB::raw('SUM(change_qty) AS total'))
            ->where('project_id', $projectId)
            ->where('biz_type', BizType::OUT->value)
            ->groupBy('material_id')
            ->get();

        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row->material_id] = Qty::abs($row->total);
        }

        return $map;
    }

    /**
     * 项目累计退库（按物料）：material_id => ['good'=>良品, 'scrap'=>报废]，均取流水口径。
     *
     * @return array<int, array{good: string, scrap: string}>
     */
    public function returnedByMaterial(int $projectId): array
    {
        $rows = InventoryTxn::query()
            ->select(
                'material_id',
                DB::raw("SUM(CASE WHEN biz_type = 'RETURN' THEN change_qty ELSE 0 END) AS good_total"),
                DB::raw("SUM(CASE WHEN biz_type = 'SCRAP' THEN -change_qty ELSE 0 END) AS scrap_total"),
            )
            ->where('project_id', $projectId)
            ->whereIn('biz_type', [BizType::RETURN->value, BizType::SCRAP->value])
            ->groupBy('material_id')
            ->get();

        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row->material_id] = [
                'good' => Qty::normalize($row->good_total),
                'scrap' => Qty::normalize($row->scrap_total),
            ];
        }

        return $map;
    }

    /**
     * 创建草稿领料单：校验项目可发生业务，逐行计算 exceed（§7.3）。
     *
     * @param  array<string, mixed>  $data  OutboundStoreRequest::validated()
     */
    public function store(array $data, User $user): OutboundOrder
    {
        $user->assertCanAccessWarehouse($data['warehouse_id']);

        $project = Project::query()->findOrFail((int) $data['project_id']);
        if (! $project->allowsBusiness()) {
            throw new BusinessException('项目已关闭，不可发起领料', ErrorCode::BUSINESS_CONFLICT);
        }

        $bomVersionId = $this->resolveBomVersionId($project, $data['bom_version_id'] ?? null);

        return DB::transaction(function () use ($data, $project, $bomVersionId, $user): OutboundOrder {
            $order = OutboundOrder::query()->create([
                'order_no' => OrderNoGenerator::outbound(),
                'project_id' => $project->id,
                'bom_version_id' => $bomVersionId,
                'warehouse_id' => (int) $data['warehouse_id'],
                'status' => OutboundStatus::DRAFT->value,
                'applicant_id' => $user->id,
                'remark' => $data['remark'] ?? null,
            ]);

            $this->syncItems($order, $data['items'] ?? [], $project, $bomVersionId);

            return $order->load(['project', 'warehouse', 'applicant', 'items.material']);
        });
    }

    /**
     * 修改草稿（项目/BOM 版本不可改，明细整体替换并重算 exceed）。
     *
     * @param  array<string, mixed>  $data
     */
    public function update(int $id, array $data, User $user): OutboundOrder
    {
        return DB::transaction(function () use ($id, $data, $user): OutboundOrder {
            $order = $this->lock($id);

            if (! $order->isEditable()) {
                throw new BusinessException(
                    sprintf('领料单当前状态[%s]不可修改，仅草稿可编辑', $order->status->label()),
                    ErrorCode::BUSINESS_CONFLICT,
                );
            }

            $user->assertCanAccessWarehouse($data['warehouse_id']);

            $project = Project::query()->findOrFail($order->project_id);

            $order->warehouse_id = (int) $data['warehouse_id'];
            $order->remark = $data['remark'] ?? null;
            $order->save();

            $this->syncItems($order, $data['items'] ?? [], $project, $order->bom_version_id);

            return $order->load(['project', 'warehouse', 'applicant', 'items.material']);
        });
    }

    /**
     * 提交审批：DRAFT → SUBMITTED，提交时按最新口径重算 exceed。
     */
    public function submit(int $id, User $user): OutboundOrder
    {
        DB::transaction(function () use ($id, $user): void {
            $order = $this->lock($id);
            $user->assertCanAccessWarehouse($order->warehouse_id);

            if ($order->isSubmitted()) {
                throw new BusinessException('领料单已提交，请勿重复提交', ErrorCode::BUSINESS_CONFLICT);
            }

            if (! $order->canSubmit()) {
                throw new BusinessException(
                    sprintf('领料单当前状态[%s]不可提交', $order->status->label()),
                    ErrorCode::BUSINESS_CONFLICT,
                );
            }

            $project = Project::query()->findOrFail($order->project_id);
            $this->recalculateExceed($order, $project);

            $order->status = OutboundStatus::SUBMITTED;
            $order->submitted_at = now();
            $order->save();
        });

        return $this->find($id, $user);
    }

    /**
     * 审批通过：SUBMITTED → APPROVED；存在 exceed 行且未放行 → 40900（遗留项 2）。
     */
    public function approve(int $id, User $user, bool $allowExceed = false, ?string $remark = null): OutboundOrder
    {
        DB::transaction(function () use ($id, $user, $allowExceed, $remark): void {
            $order = $this->lock($id);
            $user->assertCanAccessWarehouse($order->warehouse_id);

            if ($order->isApproved()) {
                throw new BusinessException('领料单已审批，请勿重复审批', ErrorCode::BUSINESS_CONFLICT);
            }

            if (! $order->canApprove()) {
                throw new BusinessException(
                    sprintf('领料单当前状态[%s]不可审批', $order->status->label()),
                    ErrorCode::BUSINESS_CONFLICT,
                );
            }

            $hasExceed = $order->items()->exceeded()->exists();
            if ($hasExceed && ! $allowExceed) {
                throw new BusinessException(
                    '存在超出剩余可领的明细行，需审批人放行（allow_exceed=true）',
                    ErrorCode::BUSINESS_CONFLICT,
                );
            }

            $order->status = OutboundStatus::APPROVED;
            $order->approver_id = $user->id;
            $order->approved_at = now();
            $order->allow_exceed = $allowExceed ? 1 : 0;
            if ($remark !== null && trim($remark) !== '') {
                $order->remark = trim($remark);
            }
            $order->save();
        });

        return $this->find($id, $user);
    }

    /**
     * 审批驳回：SUBMITTED → DRAFT。
     */
    public function reject(int $id, User $user, ?string $remark = null): OutboundOrder
    {
        DB::transaction(function () use ($id, $user, $remark): void {
            $order = $this->lock($id);
            $user->assertCanAccessWarehouse($order->warehouse_id);

            if (! $order->canReject()) {
                throw new BusinessException(
                    sprintf('领料单当前状态[%s]不可驳回', $order->status->label()),
                    ErrorCode::BUSINESS_CONFLICT,
                );
            }

            $order->status = OutboundStatus::DRAFT;
            if ($remark !== null && trim($remark) !== '') {
                $order->remark = trim($remark);
            }
            $order->save();
        });

        return $this->find($id, $user);
    }

    /**
     * 确认出库：APPROVED → CONFIRMED，逐行 decrease(OUT) 并 dispatch 消耗汇总 Job（§7.3）。
     *
     * @param  array<int, string>  $actualQtys  item_id => actual_qty（缺省取 apply_qty）
     */
    public function confirm(int $id, User $user, array $actualQtys = []): OutboundOrder
    {
        DB::transaction(function () use ($id, $user, $actualQtys): void {
            $order = $this->lock($id);
            $user->assertCanAccessWarehouse($order->warehouse_id);

            if ($order->isConfirmed()) {
                throw new BusinessException('领料单已确认出库，请勿重复确认', ErrorCode::BUSINESS_CONFLICT);
            }

            if (! $order->canConfirm()) {
                throw new BusinessException(
                    sprintf('领料单当前状态[%s]不可确认出库，需先审批', $order->status->label()),
                    ErrorCode::BUSINESS_CONFLICT,
                );
            }

            $items = $order->items()->with('material')->get();
            if ($items->isEmpty()) {
                throw new BusinessException('领料单没有明细，无法确认出库', ErrorCode::BUSINESS_CONFLICT);
            }

            $deltas = [];

            foreach ($items as $item) {
                $qty = Qty::normalize($actualQtys[$item->id] ?? $item->apply_qty);

                if (Qty::lte($qty, '0')) {
                    throw new BusinessException(
                        sprintf('物料[%s]实发数量必须大于 0', $item->material?->code ?? $item->material_id),
                        ErrorCode::VALIDATION_FAILED,
                    );
                }

                $this->inventoryService->decrease($item->material_id, $order->warehouse_id, $qty, [
                    'biz_type' => BizType::OUT,
                    'biz_no' => $order->order_no,
                    'project_id' => $order->project_id,
                    'bom_version_id' => $order->bom_version_id,
                    'location_id' => $item->location_id,
                    'operator_id' => $user->id,
                    'remark' => '领料出库',
                ]);

                $item->actual_qty = $qty;
                $item->save();

                $materialId = (int) $item->material_id;
                $deltas[$materialId]['issued'] = Qty::add($deltas[$materialId]['issued'] ?? Qty::zero(), $qty);
            }

            $order->status = OutboundStatus::CONFIRMED;
            $order->confirmed_by = $user->id;
            $order->confirmed_at = now();
            $order->save();

            // 异步消耗统计（事务提交后执行，§7.2）
            UpdateProjectConsumption::dispatch($order->project_id, $deltas)->afterCommit();
        });

        return $this->find($id, $user);
    }

    /**
     * 取消：CONFIRMED / CANCELLED 之外均可取消。
     */
    public function cancel(int $id, User $user, ?string $remark = null): OutboundOrder
    {
        DB::transaction(function () use ($id, $user, $remark): void {
            $order = $this->lock($id);
            $user->assertCanAccessWarehouse($order->warehouse_id);

            if ($order->isCancelled()) {
                throw new BusinessException('领料单已取消，请勿重复操作', ErrorCode::BUSINESS_CONFLICT);
            }

            if (! $order->canCancel()) {
                throw new BusinessException(
                    sprintf('领料单当前状态[%s]不可取消，已确认出库只能退库冲正', $order->status->label()),
                    ErrorCode::BUSINESS_CONFLICT,
                );
            }

            $order->status = OutboundStatus::CANCELLED;
            if ($remark !== null && trim($remark) !== '') {
                $order->remark = trim($remark);
            }
            $order->save();
        });

        return $this->find($id, $user);
    }

    // ---------- 内部 ----------

    /**
     * 明细整体替换并计算 exceed / bom_item_id。
     *
     * @param  list<array<string, mixed>>  $items
     */
    private function syncItems(OutboundOrder $order, array $items, Project $project, ?int $bomVersionId): void
    {
        if ($items === []) {
            throw new BusinessException('领料明细不能为空', ErrorCode::VALIDATION_FAILED);
        }

        $demand = $this->demandByMaterial($project, $bomVersionId);
        $issued = $this->issuedByMaterial($project->id);
        $returned = $this->returnedByMaterial($project->id);
        $bomItemIds = $this->bomItemIdMap($project, $bomVersionId);

        $order->items()->delete();

        foreach ($items as $item) {
            $materialId = (int) $item['material_id'];
            $applyQty = Qty::normalize($item['apply_qty']);

            if (Qty::lte($applyQty, '0')) {
                throw new BusinessException('申请数量必须大于 0', ErrorCode::VALIDATION_FAILED);
            }

            // 剩余可领 = BOM 需求 − 已领 + 已退（§7.3；同单多行同物料时把已生成行计入"已领"）
            $returnedQty = Qty::add(
                $returned[$materialId]['good'] ?? Qty::zero(),
                $returned[$materialId]['scrap'] ?? Qty::zero(),
            );
            $remaining = Qty::add(Qty::sub($demand[$materialId] ?? Qty::zero(), $issued[$materialId] ?? Qty::zero()), $returnedQty);

            $order->items()->create([
                'material_id' => $materialId,
                'bom_item_id' => $bomItemIds[$materialId] ?? null,
                'apply_qty' => $applyQty,
                'actual_qty' => null,
                'exceed' => Qty::gt($applyQty, $remaining) ? 1 : 0,
                'location_id' => (int) ($item['location_id'] ?? 0),
                'remark' => $item['remark'] ?? null,
            ]);

            $issued[$materialId] = Qty::add($issued[$materialId] ?? Qty::zero(), $applyQty);
        }
    }

    /**
     * 提交前按最新流水口径重算 exceed。
     */
    private function recalculateExceed(OutboundOrder $order, Project $project): void
    {
        $demand = $this->demandByMaterial($project, $order->bom_version_id);
        $issued = $this->issuedByMaterial($project->id);
        $returned = $this->returnedByMaterial($project->id);

        foreach ($order->items()->get() as $item) {
            $materialId = (int) $item->material_id;
            $returnedQty = Qty::add(
                $returned[$materialId]['good'] ?? Qty::zero(),
                $returned[$materialId]['scrap'] ?? Qty::zero(),
            );
            $remaining = Qty::add(Qty::sub($demand[$materialId] ?? Qty::zero(), $issued[$materialId] ?? Qty::zero()), $returnedQty);

            $item->exceed = Qty::gt($item->apply_qty, $remaining) ? 1 : 0;
            $item->save();

            $issued[$materialId] = Qty::add($issued[$materialId] ?? Qty::zero(), $item->apply_qty);
        }
    }

    /**
     * BOM 需求（按物料汇总，只认 status=1 行）：指定版本用该版本，否则用全部 EFFECTIVE 版本。
     *
     * @return array<int, string>
     */
    private function demandByMaterial(Project $project, ?int $bomVersionId): array
    {
        $query = BomItem::query()
            ->active()
            ->select('material_id', DB::raw('SUM(qty) AS total'));

        if ($bomVersionId !== null) {
            $query->where('bom_version_id', $bomVersionId);
        } else {
            $versionIds = BomVersion::query()
                ->ofProject($project->id)
                ->effective()
                ->pluck('id');
            $query->whereIn('bom_version_id', $versionIds);
        }

        $map = [];
        foreach ($query->groupBy('material_id')->get() as $row) {
            $map[(int) $row->material_id] = Qty::normalize($row->total);
        }

        return $map;
    }

    /**
     * material_id => bom_item_id（用于明细冗余来源 BOM 行）。
     *
     * @return array<int, int>
     */
    private function bomItemIdMap(Project $project, ?int $bomVersionId): array
    {
        $query = BomItem::query()->active();

        if ($bomVersionId !== null) {
            $query->where('bom_version_id', $bomVersionId);
        } else {
            $versionIds = BomVersion::query()->ofProject($project->id)->where('status', BomStatus::EFFECTIVE->value)->pluck('id');
            $query->whereIn('bom_version_id', $versionIds);
        }

        return $query->pluck('id', 'material_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    private function resolveBomVersionId(Project $project, mixed $bomVersionId): ?int
    {
        if ($bomVersionId === null || $bomVersionId === '') {
            return null;
        }

        $exists = BomVersion::query()
            ->whereKey((int) $bomVersionId)
            ->where('project_id', $project->id)
            ->exists();

        if (! $exists) {
            throw new BusinessException('BOM 版本不存在或不属于该项目', ErrorCode::VALIDATION_FAILED);
        }

        return (int) $bomVersionId;
    }

    private function lock(int $id): OutboundOrder
    {
        /** @var OutboundOrder|null $order */
        $order = OutboundOrder::query()->whereKey($id)->lockForUpdate()->first();

        return $order ?? throw new BusinessException('领料单不存在', ErrorCode::NOT_FOUND);
    }

    /**
     * @return list<int>
     */
    private function resolveWarehouseScope(BaseApiRequest $request, User $user): array
    {
        $value = $request->input('warehouse_id');
        $warehouseId = ($value === null || $value === '' || is_array($value)) ? null : (int) $value;

        if ($warehouseId !== null && $warehouseId > 0) {
            $user->assertCanAccessWarehouse($warehouseId);

            return [$warehouseId];
        }

        return $user->accessibleWarehouseIds();
    }

    private function intOrNull(BaseApiRequest $request, string $key): ?int
    {
        $value = $request->input($key);

        if ($value === null || $value === '' || is_array($value)) {
            return null;
        }

        return (int) $value;
    }
}
