<?php

declare(strict_types=1);

namespace App\Http\Requests\Outbound;

use App\Http\Requests\BaseApiRequest;

/**
 * 领料页 BOM 行查询（GET /outbound-orders/bom-lines）：需求 / 已领 / 已退 / 剩余可领。
 */
class OutboundBomLinesRequest extends BaseApiRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'project_id' => ['required', 'integer', 'exists:project,id'],
            'bom_version_id' => ['nullable', 'integer', 'exists:bom_version,id'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'project_id.required' => '项目必须选择',
            'project_id.integer' => '项目必须是整数',
            'project_id.exists' => '项目不存在',
            'bom_version_id.integer' => 'BOM 版本必须是整数',
            'bom_version_id.exists' => 'BOM 版本不存在',
        ];
    }
}
