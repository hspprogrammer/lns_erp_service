<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\OperationLog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * 操作日志出参（B 组）。字段名与 operation_log 列一致。
 *
 * @mixin OperationLog
 */
class OperationLogResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->resource->id,
            'operator_id' => $this->resource->operator_id,
            'operator_name' => $this->resource->operator_name,
            'biz_type' => $this->resource->biz_type,
            'biz_id' => $this->resource->biz_id,
            'biz_no' => $this->resource->biz_no,
            'method' => $this->resource->method,
            'path' => $this->resource->path,
            'payload' => $this->resource->payload,
            'ip' => $this->resource->ip,
            'user_agent' => $this->resource->user_agent,
            'http_status' => $this->resource->http_status,
            'response_code' => $this->resource->response_code,
            'status' => (int) $this->resource->status,
            'created_at' => $this->resource->created_at?->toIso8601String(),
        ];
    }
}
