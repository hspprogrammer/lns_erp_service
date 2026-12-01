<?php

declare(strict_types=1);

namespace App\Http\Requests\Outbound;

use App\Http\Requests\BaseApiRequest;

/**
 * 创建领料出库单（POST /outbound-orders）：DRAFT，超出剩余可领由服务端标记 exceed。
 */
class OutboundStoreRequest extends BaseApiRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'project_id' => ['required', 'integer', 'exists:project,id'],
            'warehouse_id' => ['required', 'integer', 'exists:warehouse,id'],
            'bom_version_id' => ['nullable', 'integer', 'exists:bom_version,id'],
            'remark' => ['nullable', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.material_id' => ['required', 'integer', 'exists:material,id'],
            'items.*.apply_qty' => ['required', 'numeric', 'gt:0', 'lte:99999999999'],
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
            'bom_version_id.integer' => 'BOM 版本必须是整数',
            'bom_version_id.exists' => 'BOM 版本不存在',
            'remark.string' => '备注必须是字符串',
            'remark.max' => '备注不能超过 255 个字符',
            'items.required' => '领料明细不能为空',
            'items.array' => '领料明细必须是数组',
            'items.min' => '领料明细至少 1 行',
            'items.max' => '领料明细最多 200 行',
            'items.*.material_id.required' => '领料明细的物料必须选择',
            'items.*.material_id.integer' => '领料明细的物料必须是整数',
            'items.*.material_id.exists' => '领料明细中存在无效物料',
            'items.*.apply_qty.required' => '申请数量必须填写',
            'items.*.apply_qty.numeric' => '申请数量必须是数字',
            'items.*.apply_qty.gt' => '申请数量必须大于 0',
            'items.*.apply_qty.lte' => '申请数量超出允许范围',
            'items.*.location_id.integer' => '库位必须是整数',
            'items.*.location_id.min' => '库位不合法',
            'items.*.remark.string' => '明细备注必须是字符串',
            'items.*.remark.max' => '明细备注不能超过 255 个字符',
        ];
    }
}
