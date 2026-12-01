<?php

declare(strict_types=1);

namespace App\Http\Requests\System;

use App\Http\Requests\BaseApiRequest;
use Illuminate\Validation\Rule;

/**
 * 用户列表筛选校验（GET /users）。
 */
class ListUserRequest extends BaseApiRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'page' => ['nullable', 'integer', 'min:1'],
            'size' => ['nullable', 'integer', 'min:1', 'max:200'],
            'keyword' => ['nullable', 'string', 'max:64'],
            'status' => ['nullable', 'integer', Rule::in([0, 1])],
            'role' => ['nullable', 'string', 'max:64', Rule::exists('roles', 'name')],
        ];
    }

    /**
     * @return array{page: int, size: int, keyword: string|null, status: mixed, role: string|null}
     */
    public function filters(): array
    {
        $role = trim((string) $this->input('role', ''));

        return $this->pagination() + [
            'keyword' => $this->keyword(),
            'status' => $this->input('status'),
            'role' => $role !== '' ? $role : null,
        ];
    }
}
