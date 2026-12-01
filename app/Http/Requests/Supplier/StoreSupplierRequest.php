<?php

declare(strict_types=1);

namespace App\Http\Requests\Supplier;

use App\Http\Requests\BaseApiRequest;
use Illuminate\Validation\Rule;

/**
 * 新建供应商校验（POST /suppliers，4.4）。
 */
class StoreSupplierRequest extends BaseApiRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:32', Rule::unique('supplier', 'code')],
            'name' => ['required', 'string', 'max:128'],
            'contact' => ['nullable', 'string', 'max:64'],
            'phone' => ['nullable', 'string', 'max:32'],
            'address' => ['nullable', 'string', 'max:255'],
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
            'code.required' => '请输入供应商编码',
            'code.unique' => '供应商编码已存在',
            'name.required' => '请输入供应商名称',
        ];
    }
}
