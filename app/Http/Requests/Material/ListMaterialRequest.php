<?php

declare(strict_types=1);

namespace App\Http\Requests\Material;

use App\Enums\ManageType;
use App\Http\Requests\BaseApiRequest;
use Illuminate\Validation\Rule;

/**
 * 物料列表筛选校验（GET /materials，7.2）。
 */
class ListMaterialRequest extends BaseApiRequest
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
            'category_id' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', 'integer', Rule::in([0, 1])],
            'manage_type' => ['nullable', Rule::in(ManageType::values())],
        ];
    }

    /**
     * @return array{page: int, size: int, keyword: string|null, category_id: int|null, status: mixed, manage_type: mixed}
     */
    public function filters(): array
    {
        $categoryId = (int) $this->input('category_id', 0);

        return $this->pagination() + [
            'keyword' => $this->keyword(),
            'category_id' => $categoryId > 0 ? $categoryId : null,
            'status' => $this->input('status'),
            'manage_type' => $this->input('manage_type'),
        ];
    }
}
