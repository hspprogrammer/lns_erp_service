<?php

declare(strict_types=1);

namespace App\Http\Requests\Warehouse;

use App\Enums\WarehouseType;
use App\Http\Requests\BaseApiRequest;
use Illuminate\Validation\Rule;

/**
 * 仓库列表筛选校验（GET /warehouses）。
 */
class ListWarehouseRequest extends BaseApiRequest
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
            'type' => ['nullable', Rule::in(WarehouseType::values())],
            'status' => ['nullable', 'integer', Rule::in([0, 1])],
        ];
    }

    /**
     * @return array{page: int, size: int, keyword: string|null, type: mixed, status: mixed}
     */
    public function filters(): array
    {
        return $this->pagination() + [
            'keyword' => $this->keyword(),
            'type' => $this->input('type'),
            'status' => $this->input('status'),
        ];
    }
}
