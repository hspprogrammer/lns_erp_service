<?php

declare(strict_types=1);

namespace App\Http\Requests\System;

use App\Http\Requests\BaseApiRequest;

/**
 * 管理员重置用户密码（POST /users/{id}/reset-password）。
 */
class ResetPasswordRequest extends BaseApiRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'password' => ['required', 'string', 'min:8', 'max:64', 'confirmed'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'password.required' => '请输入新密码',
            'password.min' => '新密码至少 8 位',
            'password.confirmed' => '两次输入的新密码不一致',
        ];
    }
}
