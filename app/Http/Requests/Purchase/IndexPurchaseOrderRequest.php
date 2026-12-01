<?php

declare(strict_types=1);

namespace App\Http\Requests\Purchase;

use App\Enums\PurchaseStatus;
use App\Http\Requests\BaseApiRequest;
use Illuminate\Validation\Rule;

/**
 * 采购单列表查询。
 */
class IndexPurchaseOrderRequest extends BaseApiRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'keyword' => ['nullable', 'string', 'max:32'],
            'status' => ['nullable', Rule::in(PurchaseStatus::values())],
            'supplier_id' => ['nullable', 'integer', 'min:1'],
            'project_id' => ['nullable', 'integer', 'min:1'],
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
            'keyword' => '采购单号',
            'status' => '状态',
            'supplier_id' => '供应商',
            'project_id' => '项目',
            'start_date' => '开始日期',
            'end_date' => '结束日期',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function filters(): array
    {
        [$from, $to] = $this->dateRange();

        return [
            'keyword' => $this->keyword(),
            'status' => $this->input('status'),
            'supplier_id' => $this->input('supplier_id'),
            'project_id' => $this->input('project_id'),
            'start_date' => $from,
            'end_date' => $to,
        ];
    }
}
