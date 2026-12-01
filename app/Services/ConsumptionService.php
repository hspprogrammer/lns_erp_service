<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\BomItemSource;
use App\Enums\BomStatus;
use App\Enums\Discipline;
use App\Models\Project;
use App\Models\ProjectMaterialSummary;
use App\Models\User;
use App\Support\Qty;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * 消耗统计服务（《开发要求》5.5，docs/CONVENTIONS.md 7.3 消耗口径）。
 *
 * 铁律：数量一律只读 project_material_summary（累计值），**禁止实时 SUM(inventory_txn)**；
 * inventory_txn 只用于「时间范围 / 仓库」这类**存在性过滤**，不参与任何数量计算。
 *
 * 派生字段（全部用 Qty 字符串运算，禁止 float）：
 *  - net_consumed   = issued_qty - returned_qty（与 MySQL STORED 生成列同口径）
 *  - total_consumed = net_consumed + direct_qty（直发必须计入项目总消耗）
 *  - variance       = total_consumed - planned_qty（正数=超计划）
 *  - variance_rate  = variance / planned_qty（4 位小数字符串；planned_qty=0 时为 null）
 */
class ConsumptionService
{
    /**
     * 差异率小数位。
     */
    public const RATE_SCALE = 4;

    /**
     * 物料未出现在当前 EFFECTIVE BOM 时的分组占位值。
     */
    public const UNASSIGNED = 'UNASSIGNED';

    /**
     * CSV 导出行数上限（防止一次导出拖垮内存）。
     */
    public const EXPORT_LIMIT = 20000;

    /**
     * 参与「时间范围/仓库」存在性过滤的流水类型。
     */
    private const ACTIVITY_BIZ_TYPES = ['OUT', 'RETURN', 'SCRAP', 'DIRECT_OUT'];

    /**
     * 数量列（汇总口径的原始列，net_consumed 为派生值不在其中）。
     */
    private const QTY_COLUMNS = ['planned_qty', 'issued_qty', 'returned_qty', 'scrap_qty', 'direct_qty'];

    // ---------- 项目消耗（GET /projects/{id}/consumption） ----------

    /**
     * 单项目消耗统计，支持 group_by=material|discipline|source。
     *
     * @param  array<string, mixed>  $filters  支持 material_keyword
     * @return array{group_by: string, list: list<array<string, mixed>>, summary: array<string, mixed>}
     */
    public function projectConsumption(Project $project, string $groupBy = 'material', array $filters = []): array
    {
        $query = ProjectMaterialSummary::query()
            ->with(['material.category', 'project'])
            ->ofProject($project->id);

        $this->applyKeyword($query, $filters['material_keyword'] ?? null);

        if (! empty($filters['only_consumed'])) {
            $query->consumed();
        }

        $rows = $query->orderBy('project_material_summary.material_id')->get();
        $attributes = $this->bomAttributeMap([$project->id]);

        $groups = [];
        $totalRaw = $this->blankRaw();
        $materialIds = [];

        foreach ($rows as $row) {
            $info = $attributes[$this->attrKey((int) $row->project_id, (int) $row->material_id)] ?? $this->unassignedAttributes();
            $raw = $this->rawOf($row);
            $totalRaw = $this->addRaw($totalRaw, $raw);
            $materialIds[] = (int) $row->material_id;

            $key = match ($groupBy) {
                'discipline' => $info['discipline'],
                'source' => $info['source'],
                default => (string) $row->material_id,
            };

            if (! isset($groups[$key])) {
                $groups[$key] = [
                    'raw' => $this->blankRaw(),
                    'material_count' => 0,
                    'info' => $info,
                    'row' => $row,
                ];
            }

            $groups[$key]['raw'] = $this->addRaw($groups[$key]['raw'], $raw);
            $groups[$key]['material_count']++;
        }

        $list = [];

        foreach ($this->sortKeys(array_keys($groups), $groupBy) as $key) {
            $group = $groups[$key];
            $entry = $this->derive($group['raw']);
            $entry['material_count'] = $group['material_count'];

            if ($groupBy === 'discipline') {
                $entry['discipline'] = $key;
                $entry['discipline_label'] = $group['info']['discipline_label'];
            } elseif ($groupBy === 'source') {
                $entry['source'] = $key;
                $entry['source_label'] = $group['info']['source_label'];
            } else {
                $entry = array_merge($this->describe($group['row'], $group['info']), $entry);
                $entry['material_count'] = 1;
            }

            $list[] = $entry;
        }

        $summary = $this->derive($totalRaw);
        $summary['material_count'] = count($materialIds);
        $summary['group_count'] = count($groups);

        return ['group_by' => $groupBy, 'list' => $list, 'summary' => $summary];
    }

    // ---------- 消耗报表（GET /reports/consumption） ----------

    /**
     * 报表分页查询 + 合计行。
     *
     * @param  array<string, mixed>  $filters
     * @return array{list: list<array<string, mixed>>, total: int, page: int, size: int, summary: array<string, mixed>}
     */
    public function report(array $filters, User $user, int $page = 1, int $size = 20): array
    {
        $paginator = $this->baseQuery($filters, $user)
            ->orderBy('project_material_summary.project_id')
            ->orderBy('project_material_summary.material_id')
            ->paginate(perPage: $size, page: $page);

        $rows = $paginator->getCollection();
        $attributes = $this->bomAttributeMap($rows->pluck('project_id')->all());

        $list = [];
        foreach ($rows as $row) {
            $info = $attributes[$this->attrKey((int) $row->project_id, (int) $row->material_id)] ?? $this->unassignedAttributes();
            $list[] = array_merge($this->describe($row, $info), $this->derive($this->rawOf($row)));
        }

        $summary = $this->derive($this->sumRaw($this->baseQuery($filters, $user)));
        $summary['material_count'] = $paginator->total();

        return [
            'list' => $list,
            'total' => $paginator->total(),
            'page' => $paginator->currentPage(),
            'size' => $paginator->perPage(),
            'summary' => $summary,
        ];
    }

    /**
     * 导出 CSV（UTF-8 BOM，Excel 可直接打开）；末行追加合计。
     *
     * @param  array<string, mixed>  $filters
     */
    public function exportCsv(array $filters, User $user): string
    {
        $rows = $this->baseQuery($filters, $user)
            ->orderBy('project_material_summary.project_id')
            ->orderBy('project_material_summary.material_id')
            ->limit(self::EXPORT_LIMIT)
            ->get();

        $attributes = $this->bomAttributeMap($rows->pluck('project_id')->all());
        $totalRaw = $this->blankRaw();

        $handle = fopen('php://temp', 'r+');

        if ($handle === false) {
            return '';
        }

        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv($handle, self::csvHeader(), ',', '"', '');

        foreach ($rows as $row) {
            $info = $attributes[$this->attrKey((int) $row->project_id, (int) $row->material_id)] ?? $this->unassignedAttributes();
            $line = array_merge($this->describe($row, $info), $this->derive($this->rawOf($row)));
            $totalRaw = $this->addRaw($totalRaw, $this->rawOf($row));
            fputcsv($handle, self::csvLine($line), ',', '"', '');
        }

        $summary = array_merge(
            ['project_code' => '合计', 'project_name' => '', 'material_code' => '', 'material_name' => sprintf('共 %d 行', $rows->count())],
            $this->derive($totalRaw),
        );
        fputcsv($handle, self::csvLine($summary), ',', '"', '');

        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }

    /**
     * @return list<string>
     */
    public static function csvHeader(): array
    {
        return [
            '项目编码', '项目名称', '物料编码', '物料名称', '规格型号', '单位', '物料分类', '专业', '来源',
            '计划量', '累计出库', '累计退库', '报废量', '净消耗', '直发量', '总消耗', '差异', '差异率',
        ];
    }

    /**
     * @param  array<string, mixed>  $line
     * @return list<string>
     */
    public static function csvLine(array $line): array
    {
        return [
            (string) ($line['project_code'] ?? ''),
            (string) ($line['project_name'] ?? ''),
            (string) ($line['material_code'] ?? ''),
            (string) ($line['material_name'] ?? ''),
            (string) ($line['spec'] ?? ''),
            (string) ($line['unit'] ?? ''),
            (string) ($line['category_name'] ?? ''),
            (string) ($line['discipline_label'] ?? ($line['discipline'] ?? '')),
            (string) ($line['source_label'] ?? ($line['source'] ?? '')),
            (string) ($line['planned_qty'] ?? Qty::ZERO),
            (string) ($line['issued_qty'] ?? Qty::ZERO),
            (string) ($line['returned_qty'] ?? Qty::ZERO),
            (string) ($line['scrap_qty'] ?? Qty::ZERO),
            (string) ($line['net_consumed'] ?? Qty::ZERO),
            (string) ($line['direct_qty'] ?? Qty::ZERO),
            (string) ($line['total_consumed'] ?? Qty::ZERO),
            (string) ($line['variance'] ?? Qty::ZERO),
            (string) ($line['variance_rate'] ?? ''),
        ];
    }

    // ---------- 查询构造 ----------

    /**
     * 报表基础查询（只读汇总表；warehouse_id 走数据权限断言 + 存在性过滤）。
     *
     * @param  array<string, mixed>  $filters
     * @return Builder<ProjectMaterialSummary>
     */
    public function baseQuery(array $filters, ?User $user = null): Builder
    {
        $query = ProjectMaterialSummary::query()->with(['material.category', 'project']);

        $projectId = (int) ($filters['project_id'] ?? 0);
        if ($projectId > 0) {
            $query->where('project_material_summary.project_id', $projectId);
        }

        $this->applyKeyword($query, $filters['material_keyword'] ?? null, true);

        if (! empty($filters['only_consumed'])) {
            $query->consumed();
        }

        $discipline = Discipline::tryFromOrNull($filters['discipline'] ?? null);
        if ($discipline !== null) {
            $query->whereExists(function ($sub) use ($discipline): void {
                $sub->select(DB::raw(1))
                    ->from('bom_item')
                    ->join('bom_version', 'bom_version.id', '=', 'bom_item.bom_version_id')
                    ->whereColumn('bom_version.project_id', 'project_material_summary.project_id')
                    ->whereColumn('bom_item.material_id', 'project_material_summary.material_id')
                    ->where('bom_version.status', BomStatus::EFFECTIVE->value)
                    ->where('bom_item.status', 1)
                    ->where('bom_version.discipline', $discipline->value);
            });
        }

        $warehouseId = (int) ($filters['warehouse_id'] ?? 0);
        $from = $filters['start_date'] ?? null;
        $to = $filters['end_date'] ?? null;

        if ($warehouseId > 0) {
            // 数据权限：越权仓库直接 40301（路由未挂 warehouse.access，服务层兜底）
            $user?->assertCanAccessWarehouse($warehouseId);
        }

        if ($warehouseId > 0 || $from !== null || $to !== null) {
            $query->whereExists(function ($sub) use ($warehouseId, $from, $to): void {
                $sub->select(DB::raw(1))
                    ->from('inventory_txn')
                    ->whereColumn('inventory_txn.project_id', 'project_material_summary.project_id')
                    ->whereColumn('inventory_txn.material_id', 'project_material_summary.material_id')
                    ->whereIn('inventory_txn.biz_type', self::ACTIVITY_BIZ_TYPES);

                if ($warehouseId > 0) {
                    $sub->where('inventory_txn.warehouse_id', $warehouseId);
                }

                if ($from !== null && $from !== '') {
                    $sub->where('inventory_txn.created_at', '>=', $from);
                }

                if ($to !== null && $to !== '') {
                    $sub->where('inventory_txn.created_at', '<=', $to);
                }
            });
        }

        return $query;
    }

    /**
     * @param  Builder<ProjectMaterialSummary>  $query
     */
    private function applyKeyword(Builder $query, mixed $keyword, bool $withSpec = false): void
    {
        $keyword = trim((string) $keyword);

        if ($keyword === '') {
            return;
        }

        $like = '%'.$keyword.'%';

        $query->whereHas('material', function (Builder $q) use ($like, $withSpec): void {
            $q->where('material.code', 'like', $like)
                ->orWhere('material.name', 'like', $like);

            if ($withSpec) {
                $q->orWhere('material.spec', 'like', $like);
            }
        });
    }

    // ---------- 派生量 ----------

    /**
     * 原始数量列（字符串）。
     *
     * @return array<string, string>
     */
    private function rawOf(ProjectMaterialSummary $row): array
    {
        $raw = [];

        foreach (self::QTY_COLUMNS as $column) {
            $raw[$column] = Qty::normalize($row->{$column});
        }

        return $raw;
    }

    /**
     * @return array<string, string>
     */
    private function blankRaw(): array
    {
        return array_fill_keys(self::QTY_COLUMNS, Qty::ZERO);
    }

    /**
     * @param  array<string, string>  $acc
     * @param  array<string, string>  $raw
     * @return array<string, string>
     */
    private function addRaw(array $acc, array $raw): array
    {
        foreach (self::QTY_COLUMNS as $column) {
            $acc[$column] = Qty::add($acc[$column] ?? Qty::ZERO, $raw[$column] ?? Qty::ZERO);
        }

        return $acc;
    }

    /**
     * 合计：对汇总表做 SUM（不是 SUM 流水，符合口径要求）。
     *
     * @param  Builder<ProjectMaterialSummary>  $query
     * @return array<string, string>
     */
    private function sumRaw(Builder $query): array
    {
        $expressions = [];

        foreach (self::QTY_COLUMNS as $column) {
            $expressions[] = sprintf('COALESCE(SUM(project_material_summary.%s), 0) AS %s', $column, $column);
        }

        $row = $query->getQuery()->selectRaw(implode(', ', $expressions))->first();
        $raw = $this->blankRaw();

        if ($row === null) {
            return $raw;
        }

        foreach (self::QTY_COLUMNS as $column) {
            $raw[$column] = Qty::normalize($row->{$column} ?? 0);
        }

        return $raw;
    }

    /**
     * 派生：净消耗 / 总消耗 / 差异 / 差异率。
     *
     * @param  array<string, string>  $raw
     * @return array<string, mixed>
     */
    public function derive(array $raw): array
    {
        $planned = Qty::normalize($raw['planned_qty'] ?? 0);
        $issued = Qty::normalize($raw['issued_qty'] ?? 0);
        $returned = Qty::normalize($raw['returned_qty'] ?? 0);
        $scrap = Qty::normalize($raw['scrap_qty'] ?? 0);
        $direct = Qty::normalize($raw['direct_qty'] ?? 0);

        $net = Qty::sub($issued, $returned);
        $total = Qty::add($net, $direct);
        $variance = Qty::sub($total, $planned);

        return [
            'planned_qty' => $planned,
            'issued_qty' => $issued,
            'returned_qty' => $returned,
            'scrap_qty' => $scrap,
            'direct_qty' => $direct,
            'net_consumed' => $net,
            'total_consumed' => $total,
            'variance' => $variance,
            'variance_rate' => self::rate($variance, $planned),
        ];
    }

    /**
     * 差异率 = 差异 / 计划量（4 位小数字符串）；计划量为 0 时返回 null，避免除零。
     */
    public static function rate(string $numerator, string $denominator): ?string
    {
        if (Qty::isZero($denominator)) {
            return null;
        }

        return bcdiv(Qty::normalize($numerator), Qty::normalize($denominator), self::RATE_SCALE);
    }

    /**
     * 行描述字段：项目 / 物料 / 分类 / 专业 / 来源。
     *
     * @param  array<string, string>  $info
     * @return array<string, mixed>
     */
    public function describe(ProjectMaterialSummary $row, array $info): array
    {
        $material = $row->material;

        return [
            'project_id' => (int) $row->project_id,
            'project_code' => $row->project?->code,
            'project_name' => $row->project?->name,
            'material_id' => (int) $row->material_id,
            'material_code' => $material?->code,
            'material_name' => $material?->name,
            'spec' => $material?->spec,
            'unit' => $material?->unit,
            'category_id' => $material?->category_id === null ? null : (int) $material->category_id,
            'category_name' => $material?->category?->name,
            'discipline' => $info['discipline'] ?? self::UNASSIGNED,
            'discipline_label' => $info['discipline_label'] ?? '未分配',
            'source' => $info['source'] ?? self::UNASSIGNED,
            'source_label' => $info['source_label'] ?? '未分配',
        ];
    }

    /**
     * 物料 → 专业/来源 映射（取当前 EFFECTIVE BOM，专业按 ELEC 优先，避免同一物料在多专业重复计入）。
     *
     * @param  list<int|string>  $projectIds
     * @return array<string, array{discipline: string, discipline_label: string, source: string, source_label: string}>
     */
    public function bomAttributeMap(array $projectIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $projectIds), fn (int $id): bool => $id > 0)));

        if ($ids === []) {
            return [];
        }

        $rows = DB::table('bom_item')
            ->join('bom_version', 'bom_version.id', '=', 'bom_item.bom_version_id')
            ->whereIn('bom_version.project_id', $ids)
            ->where('bom_version.status', BomStatus::EFFECTIVE->value)
            ->where('bom_item.status', 1)
            ->orderBy('bom_version.discipline')
            ->orderBy('bom_item.id')
            ->get(['bom_item.material_id', 'bom_version.project_id', 'bom_version.discipline', 'bom_item.source']);

        $map = [];

        foreach ($rows as $row) {
            $key = $this->attrKey((int) $row->project_id, (int) $row->material_id);

            if (isset($map[$key])) {
                continue;
            }

            $discipline = Discipline::tryFrom((string) $row->discipline);
            $source = BomItemSource::tryFrom((string) $row->source);

            $map[$key] = [
                'discipline' => $discipline?->value ?? self::UNASSIGNED,
                'discipline_label' => $discipline?->label() ?? '未分配',
                'source' => $source?->value ?? self::UNASSIGNED,
                'source_label' => $source?->label() ?? '未分配',
            ];
        }

        return $map;
    }

    /**
     * @return array{discipline: string, discipline_label: string, source: string, source_label: string}
     */
    private function unassignedAttributes(): array
    {
        return [
            'discipline' => self::UNASSIGNED,
            'discipline_label' => '未分配',
            'source' => self::UNASSIGNED,
            'source_label' => '未分配',
        ];
    }

    private function attrKey(int $projectId, int $materialId): string
    {
        return $projectId.'-'.$materialId;
    }

    /**
     * 分组排序：专业 ELEC→MECH→未分配，来源 WAREHOUSE→PURCHASE→未分配，物料按 ID 升序。
     *
     * @param  list<string>  $keys
     * @return list<string>
     */
    private function sortKeys(array $keys, string $groupBy): array
    {
        $order = match ($groupBy) {
            'discipline' => [Discipline::ELEC->value, Discipline::MECH->value, self::UNASSIGNED],
            'source' => [BomItemSource::WAREHOUSE->value, BomItemSource::PURCHASE->value, self::UNASSIGNED],
            default => [],
        };

        usort($keys, function (string $a, string $b) use ($order, $groupBy): int {
            if ($groupBy === 'material') {
                return (int) $a <=> (int) $b;
            }

            $ia = array_search($a, $order, true);
            $ib = array_search($b, $order, true);

            return ($ia === false ? PHP_INT_MAX : $ia) <=> ($ib === false ? PHP_INT_MAX : $ib);
        });

        return $keys;
    }
}
