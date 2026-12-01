<?php

declare(strict_types=1);

namespace App\Http\Requests\Warehouse;

use App\Enums\WarehouseType;
use App\Http\Requests\BaseApiRequest;
use Illuminate\Validation\Rule;

/**
 * 更新仓库校验（PUT /warehouses/{id}）。数据权限（40301）由控制器 assertCanAccessWarehouse 把关。
 */
class UpdateWarehouseRequest extends BaseApiRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $id = (int) $this->route('id');

        return [
            'code' => ['required', 'string', 'max:32', Rule::unique('warehouse', 'code')->ignore($id)],
            'name' => ['required', 'string', 'max:64'],
            'type' => ['required', Rule::in(WarehouseType::values())],
            'status' => ['nullable', 'integer', Rule::in([0, 1])],
            'remark' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'code.unique' => '仓库编码已存在',
            'type.in' => '仓库类型不合法',
        ];
    }
}
