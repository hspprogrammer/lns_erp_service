<?php

declare(strict_types=1);

namespace App\Http\Requests\Project;

use App\Enums\ProjectStatus;
use App\Http\Requests\BaseApiRequest;
use Illuminate\Validation\Rule;

/**
 * 项目列表查询（《开发要求》7.2 / 8.2 列表通用过滤）。
 */
class IndexProjectRequest extends BaseApiRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'keyword' => ['nullable', 'string', 'max:64'],
            'status' => ['nullable', Rule::in(ProjectStatus::values())],
            'owner_id' => ['nullable', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1'],
            'size' => ['nullable', 'integer', 'min:1', 'max:200'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function filters(): array
    {
        return [
            'keyword' => $this->keyword(),
            'status' => $this->input('status'),
            'owner_id' => $this->input('owner_id'),
        ];
    }
}
