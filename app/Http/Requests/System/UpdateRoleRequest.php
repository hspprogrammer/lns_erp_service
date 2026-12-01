<?php

declare(strict_types=1);

namespace App\Http\Requests\System;

use App\Enums\Permission as PermissionCode;
use App\Http\Requests\BaseApiRequest;
use Illuminate\Validation\Rule;

/**
 * 更新角色校验（PUT /roles/{id}）：name 可改（admin 角色与自持角色的限制在 UserService）。
 */
class UpdateRoleRequest extends BaseApiRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $id = (int) $this->route('id');

        return [
            'name' => ['required', 'string', 'max:64', 'regex:/^[a-z][a-z0-9_]*$/', Rule::unique('roles', 'name')->ignore($id)],
            'permissions' => ['present', 'array'],
            'permissions.*' => ['string', Rule::in(PermissionCode::all())],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.regex' => '角色标识只能为小写字母、数字、下划线，且以字母开头',
            'name.unique' => '角色标识已存在',
            'permissions.present' => '请传 permissions（清空传空数组）',
            'permissions.*.in' => '存在非法权限码',
        ];
    }
}
