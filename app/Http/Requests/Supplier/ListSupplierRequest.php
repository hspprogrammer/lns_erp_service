<?php

declare(strict_types=1);

namespace App\Http\Requests\Supplier;

use App\Http\Requests\BaseApiRequest;
use Illuminate\Validation\Rule;

/**
 * 供应商列表筛选校验（GET /suppliers）。
 */
class ListSupplierRequest extends BaseApiRequest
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
        ];
    }

    /**
     * @return array{page: int, size: int, keyword: string|null, status: mixed}
     */
    public function filters(): array
    {
        return $this->pagination() + [
            'keyword' => $this->keyword(),
            'status' => $this->input('status'),
        ];
    }
}
