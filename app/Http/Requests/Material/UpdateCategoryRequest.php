<?php

declare(strict_types=1);

namespace App\Http\Requests\Material;

use App\Http\Requests\BaseApiRequest;
use App\Models\MaterialCategory;

/**
 * 更新物料分类校验（PUT /material-categories/{id}）。防环校验在 MaterialService。
 */
class UpdateCategoryRequest extends BaseApiRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:64', function (string $attribute, mixed $value, \Closure $fail): void {
                // parent_id 未提交时沿用当前父级，保证改名也做同级重名校验
                $parentId = $this->has('parent_id')
                    ? (int) $this->input('parent_id', 0)
                    : $this->currentParentId();

                $this->assertSiblingNameUnique($fail, (string) $value, $parentId);
            }],
            // parent_id=0 表示顶级，>0 时必须是未删除的分类
            'parent_id' => ['sometimes', 'nullable', 'integer', 'min:0', function (string $attribute, mixed $value, \Closure $fail): void {
                if ((int) $value > 0 && MaterialCategory::query()->whereKey((int) $value)->doesntExist()) {
                    $fail('父分类不存在');
                }
            }],
            'sort' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:999999'],
        ];
    }

    /**
     * 只回填用户**实际提交**的字段。
     *
     * 之前无条件补 0：只传 name 的 PUT 会把子分类静默提升为顶级、并把 sort 清零。
     */
    protected function prepareForValidation(): void
    {
        $merge = [];

        if ($this->has('parent_id')) {
            $merge['parent_id'] = (int) $this->input('parent_id', 0);
        }

        if ($this->has('sort')) {
            $merge['sort'] = (int) $this->input('sort', 0);
        }

        if ($merge !== []) {
            $this->merge($merge);
        }
    }

    /**
     * 未提交 parent_id 时取当前分类的父级（用于同级重名校验的作用域）。
     */
    private function currentParentId(): int
    {
        return (int) MaterialCategory::query()->whereKey($this->route('id'))->value('parent_id');
    }

    /**
     * 同级（同 parent_id）下名称唯一，排除自身与软删行。
     */
    private function assertSiblingNameUnique(\Closure $fail, string $name, int $parentId): void
    {
        if ($name === '') {
            return;
        }

        $exists = MaterialCategory::query()
            ->where('parent_id', $parentId)
            ->where('name', $name)
            ->whereKeyNot($this->route('id'))
            ->exists();

        if ($exists) {
            $fail('同级下已存在同名分类');
        }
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
