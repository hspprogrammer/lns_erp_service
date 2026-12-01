<?php

declare(strict_types=1);

namespace App\Http\Requests\Inventory;

use App\Http\Requests\BaseApiRequest;

/**
 * 低库存预警查询（GET /inventory/low-stock）：基于 material.safety_qty。
 */
class InventoryLowStockRequest extends BaseApiRequest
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
        ];
    }
}
