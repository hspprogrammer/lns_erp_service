<?php

declare(strict_types=1);

namespace App\Http\Requests\Outbound;

use App\Http\Requests\BaseApiRequest;

/**
 * 审批领料单（POST /outbound-orders/{id}/approve）：超 BOM 行需 allow_exceed=true 放行（§7.3）。
 */
class OutboundApproveRequest extends BaseApiRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'allow_exceed' => ['nullable', 'boolean'],
            'remark' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'allow_exceed.boolean' => 'allow_exceed 必须是布尔值',
            'remark.string' => '审批备注必须是字符串',
            'remark.max' => '审批备注不能超过 255 个字符',
        ];
    }
}
