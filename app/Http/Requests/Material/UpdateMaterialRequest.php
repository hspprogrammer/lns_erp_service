<?php

declare(strict_types=1);

namespace App\Http\Requests\Material;

use App\Enums\ManageType;
use App\Http\Requests\BaseApiRequest;
use Illuminate\Validation\Rule;

/**
 * 更新物料校验（PUT /materials/{id}，4.1）。qr_code 短码不可修改。
 */
class UpdateMaterialRequest extends BaseApiRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $id = (int) $this->route('id');

        return [
            'code' => ['required', 'string', 'max:64', Rule::unique('material', 'code')->ignore($id)],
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

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'code.unique' => '物料编码已存在',
            'manage_type.in' => '管理方式不合法',
            'category_id.exists' => '物料分类不存在',
        ];
    }
}
