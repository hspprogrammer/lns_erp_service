<?php

declare(strict_types=1);

namespace App\Http\Requests\Project;

use App\Enums\ProjectStatus;
use App\Http\Requests\BaseApiRequest;
use Illuminate\Validation\Rule;

/**
 * 新建项目（《开发要求》4.3）。code 全局唯一；新建只允许 PLANNING / RUNNING。
 */
class StoreProjectRequest extends BaseApiRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:32', 'alpha_dash', Rule::unique('project', 'code')],
            'name' => ['required', 'string', 'max:128'],
            'owner_id' => ['nullable', 'integer', 'min:1', 'exists:users,id'],
            'status' => ['nullable', Rule::in([ProjectStatus::PLANNING->value, ProjectStatus::RUNNING->value])],
            'start_at' => ['nullable', 'date'],
            'end_at' => ['nullable', 'date', 'after_or_equal:start_at'],
            'remark' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'code' => '项目编码',
            'name' => '项目名称',
            'owner_id' => '项目负责人',
            'status' => '项目状态',
            'start_at' => '开始日期',
            'end_at' => '结束日期',
            'remark' => '备注',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'code.unique' => '项目编码已存在',
            'code.alpha_dash' => '项目编码只能包含字母、数字、下划线和短横线',
            'end_at.after_or_equal' => '结束日期不能早于开始日期',
        ];
    }
}
