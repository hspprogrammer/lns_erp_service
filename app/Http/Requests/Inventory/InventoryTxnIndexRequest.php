<?php

declare(strict_types=1);

namespace App\Http\Requests\Inventory;

use App\Enums\BizType;
use App\Http\Requests\BaseApiRequest;
use Illuminate\Validation\Rule;

/**
 * 库存流水查询（GET /inventory/txns）：分页 + 关键字（单号/物料）+ 仓库 + 物料 + 类型 + 时间范围。
 */
class InventoryTxnIndexRequest extends BaseApiRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'page' => ['nullable', 'integer', 'min:1'],
            'size' => ['nullable', 'integer', 'min:1', 'max:200'],
            'keyword' => ['nullable', 'string', 'max:100'],
            'warehouse_id' => ['nullable', 'integer', 'min:1'],
            'material_id' => ['nullable', 'integer', 'min:1'],
            'project_id' => ['nullable', 'integer', 'min:1'],
            'biz_type' => ['nullable', Rule::in(BizType::values())],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'integer' => ':attribute必须是整数',
            'min' => ':attribute不能小于 :min',
            'max' => ':attribute不能大于 :max',
            'string' => ':attribute必须是字符串',
            'date' => ':attribute必须是有效日期',
            'biz_type.in' => '业务类型不合法',
            'end_date.after_or_equal' => '结束日期不能早于开始日期',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'page' => '页码',
            'size' => '每页条数',
            'keyword' => '关键字',
            'warehouse_id' => '仓库',
            'material_id' => '物料',
            'project_id' => '项目',
            'biz_type' => '业务类型',
            'start_date' => '开始日期',
            'end_date' => '结束日期',
        ];
    }
}
