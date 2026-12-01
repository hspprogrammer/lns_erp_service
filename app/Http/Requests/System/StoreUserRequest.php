<?php

declare(strict_types=1);

namespace App\Http\Requests\System;

use App\Http\Requests\BaseApiRequest;
use Illuminate\Validation\Rule;

/**
 * 新建用户校验（POST /users，9.2）。username/email 唯一含软删行（与 DB 唯一索引一致）。
 */
class StoreUserRequest extends BaseApiRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'username' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_.\-]+$/', Rule::unique('users', 'username')],
            'name' => ['required', 'string', 'max:64'],
            'email' => ['nullable', 'email', 'max:128', Rule::unique('users', 'email')],
            'phone' => ['nullable', 'string', 'max:32'],
            'password' => ['required', 'string', 'min:8', 'max:64', 'confirmed'],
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
            'username.required' => '请输入登录账号',
            'username.regex' => '账号只能包含字母、数字、下划线、点、中划线',
            'username.unique' => '登录账号已存在',
            'email.unique' => '该邮箱已被其他账号使用',
            'password.required' => '请输入初始密码',
            'password.min' => '密码至少 8 位',
            'password.confirmed' => '两次输入的密码不一致',
            'roles.*.exists' => '角色不存在',
            'warehouse_ids.*.exists' => '仓库不存在',
        ];
    }
}
