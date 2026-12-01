<?php

declare(strict_types=1);

namespace App\Http\Requests\Bom;

use App\Http\Requests\BaseApiRequest;

/**
 * 发布 BOM 版本（DRAFT → EFFECTIVE）。
 *
 * change_reason 在此声明为 nullable：首个版本（version_no=1）允许为空，
 * 其余版本由 BomService 强制要求（40001）。
 */
class PublishBomVersionRequest extends BaseApiRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'change_reason' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'change_reason' => '变更原因',
        ];
    }
}
