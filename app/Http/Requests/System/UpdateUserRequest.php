<?php

declare(strict_types=1);

namespace App\Http\Requests\System;

use App\Http\Requests\BaseApiRequest;
use Illuminate\Validation\Rule;

/**
 * 更新用户校验（PUT /users/{id}）：username / password 不在此改（密码走 reset-password）。
 */
class UpdateUserRequest extends BaseApiRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $id = (int) $this->route('id');

        return [
            'name' => ['required', 'string', 'max:64'],
            'email' => ['nullable', 'email', 'max:128', Rule::unique('users', 'email')->ignore($id)],
            'phone' => ['nullable', 'string', 'max:32'],
            'status' => ['nullable', 'integer', Rule::in([0, 1])],
            'remark' => ['nullable', 'string', 'max:255'],
            'roles' => ['nullable', 'array'],
            'roles.*' => ['string', Rule::exists('roles', 'name')],
            'warehouse_ids' => ['nullable', 'array'],
            'warehouse_ids.*' => ['integer', 'min:1', Rule::exists('warehouse', 'id')->whereNull('deleted_at')],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'email.unique' => '该邮箱已被其他账号使用',
            'roles.*.exists' => '角色不存在',
            'warehouse_ids.*.exists' => '仓库不存在',
        ];
    }
}
