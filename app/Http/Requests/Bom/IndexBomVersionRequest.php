<?php

declare(strict_types=1);

namespace App\Http\Requests\Bom;

use App\Enums\BomStatus;
use App\Enums\Discipline;
use App\Http\Requests\BaseApiRequest;
use Illuminate\Validation\Rule;

/**
 * BOM 版本列表查询（按 discipline 分组）。
 */
class IndexBomVersionRequest extends BaseApiRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'discipline' => ['nullable', Rule::in(Discipline::values())],
            'status' => ['nullable', Rule::in(BomStatus::values())],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'discipline' => '专业',
            'status' => '版本状态',
        ];
    }

    /**
     * @return array{discipline: string|null, status: string|null}
     */
    public function filters(): array
    {
        return [
            'discipline' => $this->input('discipline'),
            'status' => $this->input('status'),
        ];
    }
}
