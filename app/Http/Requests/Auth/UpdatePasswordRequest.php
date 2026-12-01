<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use App\Http\Requests\BaseApiRequest;

/**
 * 修改本人密码（PUT /auth/password）。
 */
class UpdatePasswordRequest extends BaseApiRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'old_password' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'max:64', 'confirmed'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'old_password.required' => '请输入原密码',
            'password.required' => '请输入新密码',
            'password.min' => '新密码至少 8 位',
            'password.confirmed' => '两次输入的新密码不一致',
        ];
    }
}
