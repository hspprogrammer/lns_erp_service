<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use App\Http\Requests\BaseApiRequest;

/**
 * 登录校验（POST /auth/login）：username 字段同时接受登录账号或邮箱。
 */
class LoginRequest extends BaseApiRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'username' => ['required', 'string', 'max:128'],
            'password' => ['required', 'string'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'username.required' => '请输入账号或邮箱',
            'password.required' => '请输入密码',
        ];
    }

    /**
     * @return array{username: string, password: string}
     */
    public function credentials(): array
    {
        return [
            'username' => (string) $this->input('username'),
            'password' => (string) $this->input('password'),
        ];
    }
}
