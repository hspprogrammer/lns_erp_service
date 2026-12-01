<?php

declare(strict_types=1);

namespace App\Http\Requests\System;

use App\Enums\Permission as PermissionCode;
use App\Http\Requests\BaseApiRequest;
use Illuminate\Validation\Rule;

/**
 * 新建角色校验（POST /roles，9.2）。权限码必须存在于 App\Enums\Permission::all()。
 */
class StoreRoleRequest extends BaseApiRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:64', 'regex:/^[a-z][a-z0-9_]*$/', Rule::unique('roles', 'name')],
            'permissions' => ['nullable', 'array'],
            'permissions.*' => ['string', Rule::in(PermissionCode::all())],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => '请输入角色标识',
            'name.regex' => '角色标识只能为小写字母、数字、下划线，且以字母开头',
            'name.unique' => '角色标识已存在',
            'permissions.*.in' => '存在非法权限码',
        ];
    }
}
