<?php

declare(strict_types=1);

namespace App\Http\Requests\ReturnOrder;

use App\Http\Requests\BaseApiRequest;

/**
 * 创建退库单（POST /return-orders）：DRAFT，qty = good_qty + scrap_qty 由服务端计算。
 */
class ReturnOrderStoreRequest extends BaseApiRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'project_id' => ['required', 'integer', 'exists:project,id'],
            'warehouse_id' => ['required', 'integer', 'exists:warehouse,id'],
            'outbound_order_id' => ['nullable', 'integer', 'exists:outbound_order,id'],
            'remark' => ['nullable', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.material_id' => ['required', 'integer', 'exists:material,id'],
            'items.*.good_qty' => ['nullable', 'numeric', 'gte:0', 'lte:99999999999'],
            'items.*.scrap_qty' => ['nullable', 'numeric', 'gte:0', 'lte:99999999999'],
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
            'project_id.required' => '项目必须选择',
            'project_id.integer' => '项目必须是整数',
            'project_id.exists' => '项目不存在',
            'warehouse_id.required' => '仓库必须选择',
            'warehouse_id.integer' => '仓库必须是整数',
            'warehouse_id.exists' => '仓库不存在',
            'outbound_order_id.integer' => '关联领料单必须是整数',
            'outbound_order_id.exists' => '关联的领料单不存在',
            'remark.string' => '备注必须是字符串',
            'remark.max' => '备注不能超过 255 个字符',
            'items.required' => '退库明细不能为空',
            'items.array' => '退库明细必须是数组',
            'items.min' => '退库明细至少 1 行',
            'items.max' => '退库明细最多 200 行',
            'items.*.material_id.required' => '退库明细的物料必须选择',
            'items.*.material_id.integer' => '退库明细的物料必须是整数',
            'items.*.material_id.exists' => '退库明细中存在无效物料',
            'items.*.good_qty.numeric' => '良品数量必须是数字',
            'items.*.good_qty.gte' => '良品数量不能为负数',
            'items.*.good_qty.lte' => '良品数量超出允许范围',
            'items.*.scrap_qty.numeric' => '报废数量必须是数字',
            'items.*.scrap_qty.gte' => '报废数量不能为负数',
            'items.*.scrap_qty.lte' => '报废数量超出允许范围',
            'items.*.location_id.integer' => '库位必须是整数',
            'items.*.location_id.min' => '库位不合法',
            'items.*.remark.string' => '明细备注必须是字符串',
            'items.*.remark.max' => '明细备注不能超过 255 个字符',
        ];
    }
}
