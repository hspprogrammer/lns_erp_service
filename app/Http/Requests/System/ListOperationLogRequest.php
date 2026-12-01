<?php

declare(strict_types=1);

namespace App\Http\Requests\System;

use App\Http\Requests\BaseApiRequest;
use Illuminate\Validation\Rule;

/**
 * 操作日志列表筛选校验（GET /operation-logs，9.3）。
 * 支持：biz_type / status / method / path / ip / keyword / operator_id / start_date / end_date。
 */
class ListOperationLogRequest extends BaseApiRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'page' => ['nullable', 'integer', 'min:1'],
            'size' => ['nullable', 'integer', 'min:1', 'max:200'],
            'keyword' => ['nullable', 'string', 'max:64'],
            'biz_type' => ['nullable', 'string', 'max:64'],
            'status' => ['nullable', 'integer', Rule::in([0, 1])],
            'method' => ['nullable', 'string', Rule::in(['GET', 'POST', 'PUT', 'PATCH', 'DELETE'])],
            'path' => ['nullable', 'string', 'max:255'],
            'ip' => ['nullable', 'string', 'max:45'],
            'operator_id' => ['nullable', 'integer', 'min:1'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
        ];
    }

    /**
     * @return array{page: int, size: int, keyword: string|null, biz_type: string|null, status: int|null, method: string|null, path: string|null, ip: string|null, operator_id: int|null, start: string|null, end: string|null}
     */
    public function filters(): array
    {
        [$start, $end] = $this->dateRange();
        $bizType = trim((string) $this->input('biz_type', ''));
        $path = trim((string) $this->input('path', ''));
        $ip = trim((string) $this->input('ip', ''));
        $operatorId = (int) $this->input('operator_id', 0);

        return $this->pagination() + [
            'keyword' => $this->keyword(),
            'biz_type' => $bizType !== '' ? $bizType : null,
            'status' => $this->filled('status') ? (int) $this->input('status') : null,
            'method' => $this->filled('method') ? strtoupper((string) $this->input('method')) : null,
            'path' => $path !== '' ? $path : null,
            'ip' => $ip !== '' ? $ip : null,
            'operator_id' => $operatorId > 0 ? $operatorId : null,
            'start' => $start,
            'end' => $end,
        ];
    }
}
