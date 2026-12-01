<?php

declare(strict_types=1);

namespace App\Http\Requests\Material;

use App\Http\Requests\BaseApiRequest;

/**
 * 批量打印标签校验（POST /materials/qrcode/batch，6.2）。
 * 总份数上限 max_batch 在 QrLabelService 内二次校验（40001）。
 */
class QrcodeBatchRequest extends BaseApiRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $maxBatch = (int) config('wms.label.max_batch', 200);

        return [
            'items' => ['required', 'array', 'min:1'],
            'items.*.material_id' => ['required', 'integer', 'min:1'],
            'items.*.copies' => ['nullable', 'integer', 'min:1', 'max:'.$maxBatch],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'items.required' => '请选择要打码的物料',
            'items.*.material_id.required' => '物料 ID 必填',
            'items.*.copies.max' => '单个物料份数超过单次上限',
        ];
    }

    /**
     * @return list<array{material_id: int, copies: int}>
     */
    public function items(): array
    {
        $items = [];

        foreach ((array) $this->input('items', []) as $item) {
            if (! is_array($item)) {
                continue;
            }

            $items[] = [
                'material_id' => (int) ($item['material_id'] ?? 0),
                'copies' => max(1, (int) ($item['copies'] ?? 1)),
            ];
        }

        return $items;
    }
}
