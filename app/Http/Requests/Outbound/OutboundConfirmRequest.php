<?php

declare(strict_types=1);

namespace App\Http\Requests\Outbound;

use App\Http\Requests\BaseApiRequest;

/**
 * 确认出库（POST /outbound-orders/{id}/confirm）：可选逐行回填实发数量，缺省取申请数量。
 */
class OutboundConfirmRequest extends BaseApiRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'items' => ['nullable', 'array', 'max:200'],
            'items.*.id' => ['required_with:items', 'integer', 'min:1'],
            'items.*.actual_qty' => ['required_with:items', 'numeric', 'gt:0', 'lte:99999999999'],
            'remark' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'items.array' => '实发明细必须是数组',
            'items.max' => '实发明细最多 200 行',
            'items.*.id.required_with' => '实发明细缺少明细行 ID',
            'items.*.id.integer' => '明细行 ID 必须是整数',
            'items.*.id.min' => '明细行 ID 不合法',
            'items.*.actual_qty.required_with' => '实发数量必须填写',
            'items.*.actual_qty.numeric' => '实发数量必须是数字',
            'items.*.actual_qty.gt' => '实发数量必须大于 0',
            'items.*.actual_qty.lte' => '实发数量超出允许范围',
            'remark.string' => '备注必须是字符串',
            'remark.max' => '备注不能超过 255 个字符',
        ];
    }

    /**
     * 实发数量映射：item_id => actual_qty。
     *
     * @return array<int, string>
     */
    public function actualQtys(): array
    {
        $map = [];

        foreach ((array) $this->input('items', []) as $item) {
            if (is_array($item) && isset($item['id'], $item['actual_qty'])) {
                $map[(int) $item['id']] = (string) $item['actual_qty'];
            }
        }

        return $map;
    }
}
