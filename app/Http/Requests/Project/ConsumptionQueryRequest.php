<?php

declare(strict_types=1);

namespace App\Http\Requests\Project;

use App\Enums\Discipline;
use App\Http\Requests\BaseApiRequest;
use Illuminate\Validation\Rule;

/**
 * 消耗统计查询（GET /projects/{id}/consumption 与 GET /reports/consumption 共用）。
 *
 * 口径（docs/CONVENTIONS.md 7.3）：数量一律只读 project_material_summary；
 * warehouse_id / start_date / end_date 只做「数据权限 + 流水存在性」过滤，不参与数量计算。
 */
class ConsumptionQueryRequest extends BaseApiRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'project_id' => ['nullable', 'integer', 'min:1', 'exists:project,id'],
            'warehouse_id' => ['nullable', 'integer', 'min:1'],
            'discipline' => ['nullable', Rule::in(Discipline::values())],
            'material_keyword' => ['nullable', 'string', 'max:64'],
            'group_by' => ['nullable', Rule::in(['material', 'discipline', 'source'])],
            'only_consumed' => ['nullable', 'boolean'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'page' => ['nullable', 'integer', 'min:1'],
            'size' => ['nullable', 'integer', 'min:1', 'max:200'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'project_id' => '项目',
            'warehouse_id' => '仓库',
            'discipline' => '专业',
            'material_keyword' => '物料关键字',
            'group_by' => '分组维度',
            'start_date' => '开始日期',
            'end_date' => '结束日期',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'end_date.after_or_equal' => '结束日期不能早于开始日期',
            'group_by.in' => 'group_by 只能是 material / discipline / source',
        ];
    }

    /**
     * 归一化过滤条件（时间范围补齐到日边界）。
     *
     * @return array<string, mixed>
     */
    public function filters(?int $projectId = null): array
    {
        [$from, $to] = $this->dateRange();

        $resolvedProjectId = $projectId ?? ((int) $this->input('project_id', 0) ?: null);

        return [
            'project_id' => $resolvedProjectId,
            'warehouse_id' => (int) $this->input('warehouse_id', 0) ?: null,
            'discipline' => $this->input('discipline'),
            'material_keyword' => trim((string) $this->input('material_keyword', '')) ?: null,
            'group_by' => (string) $this->input('group_by', 'material'),
            'only_consumed' => $this->boolean('only_consumed'),
            'start_date' => $from,
            'end_date' => $to,
        ];
    }
}
