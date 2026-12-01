<?php

declare(strict_types=1);

namespace App\Http\Requests\Outbound;

use App\Http\Requests\BaseApiRequest;

/**
 * 驳回领料单（POST /outbound-orders/{id}/reject）：SUBMITTED → DRAFT。
 */
class OutboundRejectRequest extends BaseApiRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'remark' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'remark.string' => '驳回原因必须是字符串',
            'remark.max' => '驳回原因不能超过 255 个字符',
        ];
    }
}
