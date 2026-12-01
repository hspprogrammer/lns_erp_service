<?php

declare(strict_types=1);

namespace App\Http\Requests\Material;

use App\Http\Requests\BaseApiRequest;
use App\Models\MaterialCategory;

/**
 * 新建物料分类校验（POST /material-categories，4.1）。parent_id=0 为顶级。
 */
class StoreCategoryRequest extends BaseApiRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:64', function (string $attribute, mixed $value, \Closure $fail): void {
                // 同级（同 parent_id）下名称唯一
                if (MaterialCategory::query()
                    ->where('parent_id', (int) $this->input('parent_id', 0))
                    ->where('name', (string) $value)
                    ->exists()) {
                    $fail('同级下已存在同名分类');
                }
            }],
            // parent_id=0 表示顶级，>0 时必须是未删除的分类
            'parent_id' => ['nullable', 'integer', 'min:0', function (string $attribute, mixed $value, \Closure $fail): void {
                if ((int) $value > 0 && MaterialCategory::query()->whereKey((int) $value)->doesntExist()) {
                    $fail('父分类不存在');
                }
            }],
            'sort' => ['nullable', 'integer', 'min:0', 'max:999999'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'parent_id' => (int) $this->input('parent_id', 0),
            'sort' => (int) $this->input('sort', 0),
        ]);
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => '请输入分类名称',
            'parent_id.exists' => '父分类不存在',
        ];
    }
}
