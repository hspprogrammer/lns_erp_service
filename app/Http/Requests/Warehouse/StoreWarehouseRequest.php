<?php

declare(strict_types=1);

namespace App\Http\Requests\Warehouse;

use App\Enums\WarehouseType;
use App\Http\Requests\BaseApiRequest;
use Illuminate\Validation\Rule;

/**
 * 新建仓库校验（POST /warehouses，4.1）。
 */
class StoreWarehouseRequest extends BaseApiRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:32', Rule::unique('warehouse', 'code')],
            'name' => ['required', 'string', 'max:64'],
            'type' => ['required', Rule::in(WarehouseType::values())],
            'status' => ['nullable', 'integer', Rule::in([0, 1])],
            'remark' => ['nullable', 'string', 'max:255'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'type' => $this->filled('type') ? $this->input('type') : WarehouseType::RAW->value,
        ]);
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'code.required' => '请输入仓库编码',
            'code.unique' => '仓库编码已存在',
            'name.required' => '请输入仓库名称',
            'type.in' => '仓库类型不合法',
        ];
    }
}
