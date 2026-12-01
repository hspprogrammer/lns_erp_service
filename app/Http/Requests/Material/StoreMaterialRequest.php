<?php

declare(strict_types=1);

namespace App\Http\Requests\Material;

use App\Enums\ManageType;
use App\Http\Requests\BaseApiRequest;
use Illuminate\Validation\Rule;

/**
 * 新建物料校验（POST /materials，4.1）。code 唯一含软删行（与 DB 唯一索引口径一致）。
 */
class StoreMaterialRequest extends BaseApiRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:64', Rule::unique('material', 'code')],
            'name' => ['required', 'string', 'max:128'],
            'spec' => ['nullable', 'string', 'max:255'],
            'unit' => ['required', 'string', 'max:16'],
            'category_id' => ['nullable', 'integer', 'min:1', Rule::exists('material_category', 'id')->whereNull('deleted_at')],
            'manage_type' => ['required', Rule::in(ManageType::values())],
            'safety_qty' => ['nullable', 'numeric', 'min:0', 'max:99999999999'],
            'purchase_price' => ['nullable', 'numeric', 'min:0', 'max:99999999999'],
            'status' => ['nullable', 'integer', Rule::in([0, 1])],
            'remark' => ['nullable', 'string', 'max:255'],
        ];
    }

    protected function prepareForValidation(): void
    {
        // 默认值与 DB 列默认一致（unit PCS / manage_type QTY / status 1）
        $this->merge([
            'unit' => $this->filled('unit') ? $this->input('unit') : 'PCS',
            'manage_type' => $this->filled('manage_type') ? $this->input('manage_type') : ManageType::QTY->value,
        ]);
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'code.required' => '请输入物料编码',
            'code.unique' => '物料编码已存在',
            'name.required' => '请输入物料名称',
            'manage_type.in' => '管理方式不合法',
            'category_id.exists' => '物料分类不存在',
        ];
    }
}
