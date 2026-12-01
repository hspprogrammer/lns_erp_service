<?php

declare(strict_types=1);

namespace App\Http\Requests\Inbound;

use App\Enums\InboundType;
use App\Http\Requests\BaseApiRequest;
use Illuminate\Validation\Rule;

/**
 * 创建入库单（POST /inbound-orders）：DRAFT，明细至少 1 行。
 */
class InboundStoreRequest extends BaseApiRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'type' => ['required', Rule::in(InboundType::values())],
            'warehouse_id' => ['required', 'integer', 'exists:warehouse,id'],
            'supplier_id' => ['nullable', 'integer', 'exists:supplier,id'],
            'project_id' => ['nullable', 'integer', 'exists:project,id', 'required_if:type,RETURN_IN'],
            'remark' => ['nullable', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.material_id' => ['required', 'integer', 'exists:material,id'],
            'items.*.qty' => ['required', 'numeric', 'gt:0', 'lte:99999999999'],
            'items.*.unit_price' => ['nullable', 'numeric', 'gte:0', 'lte:99999999999'],
            'items.*.location_id' => ['nullable', 'integer', 'min:0'],
            'items.*.remark' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'type.required' => '入库单类型必须选择',
            'type.in' => '入库单类型不合法',
            'warehouse_id.required' => '仓库必须选择',
            'warehouse_id.integer' => '仓库必须是整数',
            'warehouse_id.exists' => '仓库不存在',
            'supplier_id.integer' => '供应商必须是整数',
            'supplier_id.exists' => '供应商不存在',
            'project_id.integer' => '项目必须是整数',
            'project_id.exists' => '项目不存在',
            'project_id.required_if' => '退库入库必须关联项目',
            'remark.string' => '备注必须是字符串',
            'remark.max' => '备注不能超过 255 个字符',
            'items.required' => '入库明细不能为空',
            'items.array' => '入库明细必须是数组',
            'items.min' => '入库明细至少 1 行',
            'items.max' => '入库明细最多 200 行',
            'items.*.material_id.required' => '入库明细的物料必须选择',
            'items.*.material_id.integer' => '入库明细的物料必须是整数',
            'items.*.material_id.exists' => '入库明细中存在无效物料',
            'items.*.qty.required' => '入库数量必须填写',
            'items.*.qty.numeric' => '入库数量必须是数字',
            'items.*.qty.gt' => '入库数量必须大于 0',
            'items.*.qty.lte' => '入库数量超出允许范围',
            'items.*.unit_price.numeric' => '单价必须是数字',
            'items.*.unit_price.gte' => '单价不能为负数',
            'items.*.unit_price.lte' => '单价超出允许范围',
            'items.*.location_id.integer' => '库位必须是整数',
            'items.*.location_id.min' => '库位不合法',
            'items.*.remark.string' => '明细备注必须是字符串',
            'items.*.remark.max' => '明细备注不能超过 255 个字符',
        ];
    }
}
