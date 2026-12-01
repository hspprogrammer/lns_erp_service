<?php

declare(strict_types=1);

namespace App\Http\Requests\Bom;

use App\Enums\Discipline;
use App\Http\Requests\BaseApiRequest;
use Illuminate\Validation\Rule;

/**
 * 新建 BOM 草稿（《开发要求》5.3）。
 *
 * 基于当前 EFFECTIVE 版本复制；传 based_on_version_id 则以指定版本为基础。
 * 同项目同专业只允许一个 DRAFT（由 BomService 校验并返回 40900 + 已存在草稿 id）。
 */
class StoreBomVersionRequest extends BaseApiRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'discipline' => ['required', Rule::in(Discipline::values())],
            'based_on_version_id' => ['nullable', 'integer', 'min:1'],
            'change_reason' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'discipline' => '专业',
            'based_on_version_id' => '基础版本',
            'change_reason' => '变更原因',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'discipline.required' => '请选择专业（ELEC / MECH）',
            'discipline.in' => '专业只能是 ELEC 或 MECH',
        ];
    }
}
