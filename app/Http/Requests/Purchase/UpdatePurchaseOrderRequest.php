<?php

declare(strict_types=1);

namespace App\Http\Requests\Purchase;

use App\Enums\BomItemSource;
use App\Enums\PurchaseStatus;
use App\Http\Requests\BaseApiRequest;
use Illuminate\Validation\Rule;

/**
 * 修改采购单：仅 DRAFT 可改（PurchaseService 校验，非法状态 40900）。
 *
 * status 只允许 DRAFT / ORDERED（即"下单"动作）；items 传了就整单替换。
 */
class UpdatePurchaseOrderRequest extends BaseApiRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'supplier_id' => ['nullable', 'integer', 'min:1', 'exists:supplier,id'],
            'project_id' => ['nullable', 'integer', 'min:1', 'exists:project,id'],
            'status' => ['nullable', Rule::in([PurchaseStatus::DRAFT->value, PurchaseStatus::ORDERED->value])],
            'ordered_at' => ['nullable', 'date'],
            'expected_at' => ['nullable', 'date'],
            'remark' => ['nullable', 'string', 'max:255'],
            'items' => ['sometimes', 'array', 'min:1', 'max:500'],
            'items.*.material_id' => ['required_with:items', 'integer', 'min:1', 'exists:material,id', 'distinct'],
            'items.*.qty' => ['required_with:items', 'numeric', 'gt:0', 'max:99999999999'],
            'items.*.unit_price' => ['nullable', 'numeric', 'min:0', 'max:99999999999'],
            'items.*.source' => ['nullable', Rule::in(BomItemSource::values())],
            'items.*.remark' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'supplier_id' => '供应商',
            'project_id' => '直发项目',
            'status' => '状态',
            'ordered_at' => '下单日期',
            'expected_at' => '预计到货日期',
            'remark' => '备注',
            'items' => '采购明细',
            'items.*.material_id' => '物料',
            'items.*.qty' => '采购数量',
            'items.*.unit_price' => '单价',
            'items.*.source' => '到货方式',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'items.*.material_id.distinct' => '采购明细中物料不能重复',
            'items.*.qty.gt' => '采购数量必须大于 0',
            'status.in' => '采购单状态只能从 DRAFT 流转到 ORDERED',
        ];
    }
}
