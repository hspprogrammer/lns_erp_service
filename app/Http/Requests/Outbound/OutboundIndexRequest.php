<?php

declare(strict_types=1);

namespace App\Http\Requests\Outbound;

use App\Enums\OutboundStatus;
use App\Http\Requests\BaseApiRequest;
use Illuminate\Validation\Rule;

/**
 * 领料出库单列表查询（GET /outbound-orders）。
 */
class OutboundIndexRequest extends BaseApiRequest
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
            'status' => ['nullable', Rule::in(OutboundStatus::values())],
            'project_id' => ['nullable', 'integer', 'min:1'],
            'applicant_id' => ['nullable', 'integer', 'min:1'],
            'pending_me' => ['nullable', 'boolean'],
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
            'boolean' => ':attribute必须是布尔值',
            'date' => ':attribute必须是有效日期',
            'status.in' => '领料单状态不合法',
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
            'project_id' => '项目',
            'applicant_id' => '申请人',
            'pending_me' => '待我处理',
            'start_date' => '开始日期',
            'end_date' => '结束日期',
        ];
    }
}
