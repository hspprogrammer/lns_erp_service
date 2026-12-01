<?php

declare(strict_types=1);

namespace App\Http\Requests\Inventory;

use App\Http\Requests\BaseApiRequest;

/**
 * 库存调整（POST /inventory/adjust）：biz_type=ADJUST，正负皆可、不能为 0。
 */
class InventoryAdjustRequest extends BaseApiRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'warehouse_id' => ['required', 'integer', 'exists:warehouse,id'],
            'material_id' => ['required', 'integer', 'exists:material,id'],
            'delta' => ['required', 'numeric', 'between:-99999999999,99999999999'],
            'remark' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'warehouse_id.required' => '仓库必须选择',
            'warehouse_id.integer' => '仓库必须是整数',
            'warehouse_id.exists' => '仓库不存在',
            'material_id.required' => '物料必须选择',
            'material_id.integer' => '物料必须是整数',
            'material_id.exists' => '物料不存在',
            'delta.required' => '调整数量必须填写',
            'delta.numeric' => '调整数量必须是数字',
            'delta.between' => '调整数量超出允许范围',
            'remark.string' => '备注必须是字符串',
            'remark.max' => '备注不能超过 255 个字符',
        ];
    }
}
