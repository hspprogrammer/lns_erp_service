<?php

declare(strict_types=1);

namespace App\Http\Requests\System;

use App\Http\Requests\BaseApiRequest;
use Illuminate\Validation\Rule;

/**
 * 同步用户数据权限仓库（PUT /users/{id}/warehouses，3.2）。warehouse_ids 传空数组 = 清空授权。
 */
class SyncUserWarehousesRequest extends BaseApiRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'warehouse_ids' => ['present', 'array'],
            'warehouse_ids.*' => ['integer', 'min:1', Rule::exists('warehouse', 'id')->whereNull('deleted_at')],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'warehouse_ids.present' => '请传 warehouse_ids（清空授权传空数组）',
            'warehouse_ids.*.exists' => '仓库不存在',
        ];
    }
}
