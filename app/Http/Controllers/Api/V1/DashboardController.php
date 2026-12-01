<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\BizType;
use App\Enums\InboundStatus;
use App\Enums\OutboundStatus;
use App\Enums\ReturnStatus;
use App\Http\Controllers\Controller;
use App\Models\InboundOrder;
use App\Models\Inventory;
use App\Models\InventoryTxn;
use App\Models\OutboundOrder;
use App\Models\Project;
use App\Models\ReturnOrder;
use App\Models\User;
use App\Support\ApiResponse;
use App\Support\Qty;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use OpenApi\Attributes as OA;

/**
 * 首页待办（GET /dashboard/summary，《开发要求》8.1，B 组）。
 *
 * 只读 Model 查询，不依赖其他组 Service；数据权限统一走 accessibleWarehouseIds()。
 * 直发（DIRECT_OUT）无仓库维度，不做仓库过滤，在 trend 中单列 direct_qty。
 */
class DashboardController extends Controller
{
    /** 低库存 TOP 条数。 */
    private const LOW_STOCK_TOP = 10;

    /** 趋势天数（近 7 天，含今天）。 */
    private const TREND_DAYS = 7;

    #[OA\Get(
        path: '/api/v1/dashboard/summary',
        operationId: 'dashboardSummary',
        summary: '首页待办数量与关键指标汇总',
        tags: ['系统'],
        security: [['bearerAuth' => []]],
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['pending_outbound_count' => 2, 'pending_inbound_count' => 1, 'pending_return_count' => 0, 'low_stock_count' => 3, 'low_stock_list' => [['material_id' => 1, 'material_name' => '断路器', 'qty' => '5.000', 'safety_qty' => '10.000']], 'trend' => [['date' => '2026-11-30', 'in_qty' => '100.000', 'out_qty' => '20.000', 'direct_qty' => '0.000']], 'my_projects' => [['id' => 1, 'code' => 'P001', 'name' => '改造项目', 'status' => 'RUNNING']]]])),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
        ]
    )]
    public function summary(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $warehouseIds = $user->accessibleWarehouseIds();

        return ApiResponse::success([
            'pending_outbound_count' => OutboundOrder::query()
                ->ofWarehouses($warehouseIds)->status(OutboundStatus::SUBMITTED)->count(),
            'pending_inbound_count' => InboundOrder::query()
                ->ofWarehouses($warehouseIds)->status(InboundStatus::DRAFT)->count(),
            'pending_return_count' => ReturnOrder::query()
                ->ofWarehouses($warehouseIds)->status(ReturnStatus::DRAFT)->count(),
            'low_stock_count' => $this->lowStockCount($warehouseIds),
            'low_stock_list' => $this->lowStockList($warehouseIds),
            'trend' => $this->trend($warehouseIds),
            'my_projects' => $this->myProjects($user),
        ]);
    }

    private function lowStockQuery(array $warehouseIds): Builder
    {
        return Inventory::query()->ofWarehouses($warehouseIds)->lowStock();
    }

    /**
     * @param  list<int>  $warehouseIds
     */
    private function lowStockCount(array $warehouseIds): int
    {
        if (! (bool) config('wms.low_stock_enabled', true)) {
            return 0;
        }

        return $this->lowStockQuery($warehouseIds)->count();
    }

    /**
     * 低库存 TOP 列表（按缺口从大到小）。
     *
     * @param  list<int>  $warehouseIds
     * @return list<array<string, mixed>>
     */
    private function lowStockList(array $warehouseIds): array
    {
        if (! (bool) config('wms.low_stock_enabled', true)) {
            return [];
        }

        return $this->lowStockQuery($warehouseIds)
            ->with(['material:id,code,name,spec,unit,safety_qty', 'warehouse:id,name'])
            ->orderByRaw('(material.safety_qty - inventory.qty) DESC')
            ->limit(self::LOW_STOCK_TOP)
            ->get()
            ->map(fn (Inventory $row): array => [
                'material_id' => (int) $row->material_id,
                'material_code' => (string) ($row->material?->code ?? ''),
                'material_name' => (string) ($row->material?->name ?? ''),
                'spec' => $row->material?->spec,
                'unit' => (string) ($row->material?->unit ?? ''),
                'qty' => $row->qty,
                'safety_qty' => $row->material?->safety_qty,
                'warehouse_name' => (string) ($row->warehouse?->name ?? ''),
            ])
            ->all();
    }

    /**
     * 近 7 天出入库趋势（inventory_txn 按天聚合）。
     *
     * in/out 只统计影响库存的 biz_type（PURCHASE_IN/OUT/RETURN/TRANSFER/ADJUST），
     * DIRECT_OUT 单列 direct_qty（直发不经仓库，不做仓库过滤），SCRAP 不计入。
     *
     * @param  list<int>  $warehouseIds
     * @return list<array{date: string, in_qty: string, out_qty: string, direct_qty: string}>
     */
    private function trend(array $warehouseIds): array
    {
        $start = now()->subDays(self::TREND_DAYS - 1)->startOfDay();
        $end = now()->endOfDay();

        $affecting = array_map(
            fn (BizType $case): string => $case->value,
            array_filter(BizType::cases(), fn (BizType $case): bool => $case->affectsInventory()),
        );

        $rows = InventoryTxn::query()
            ->ofWarehouses($warehouseIds)
            ->whereIn('biz_type', $affecting)
            ->whereBetween('created_at', [$start, $end])
            ->selectRaw('DATE(created_at) as d')
            ->selectRaw('SUM(CASE WHEN change_qty > 0 THEN change_qty ELSE 0 END) as in_qty')
            ->selectRaw('SUM(CASE WHEN change_qty < 0 THEN -change_qty ELSE 0 END) as out_qty')
            ->groupBy('d')
            ->get()
            ->keyBy('d');

        $directRows = InventoryTxn::query()
            ->where('biz_type', BizType::DIRECT_OUT->value)
            ->whereBetween('created_at', [$start, $end])
            ->selectRaw('DATE(created_at) as d')
            ->selectRaw('SUM(-change_qty) as direct_qty')
            ->groupBy('d')
            ->get()
            ->keyBy('d');

        $trend = [];

        for ($i = self::TREND_DAYS - 1; $i >= 0; $i--) {
            /** @var Carbon $day */
            $day = now()->subDays($i);
            $key = $day->toDateString();

            $trend[] = [
                'date' => $key,
                'in_qty' => Qty::normalize($rows->get($key)->in_qty ?? null),
                'out_qty' => Qty::normalize($rows->get($key)->out_qty ?? null),
                'direct_qty' => Qty::normalize($directRows->get($key)->direct_qty ?? null),
            ];
        }

        return $trend;
    }

    /**
     * 我负责的活跃项目（未关闭）。
     *
     * @return list<array{id: int, code: string, name: string, status: string, status_label: string}>
     */
    private function myProjects(User $user): array
    {
        return Project::query()
            ->ofOwner((int) $user->id)
            ->notClosed()
            ->orderByDesc('id')
            ->get()
            ->map(fn (Project $project): array => [
                'id' => (int) $project->id,
                'code' => $project->code,
                'name' => $project->name,
                'status' => $project->status->value,
                'status_label' => $project->status->label(),
            ])
            ->all();
    }
}
