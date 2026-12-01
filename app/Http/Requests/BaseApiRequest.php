<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

/**
 * API FormRequest 基类。
 *
 * - 授权交给路由中间件（permission / warehouse.access），这里默认放行；
 * - 校验失败统一 422 + 40001（由 ApiExceptionHandler 渲染），msg 取第一条错误；
 * - 提供分页与常用参数读取助手。
 */
abstract class BaseApiRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * 分页参数：page 从 1 开始，size 1~200，默认 20。
     *
     * @return array{page: int, size: int}
     */
    public function pagination(int $defaultSize = 20): array
    {
        $page = max(1, (int) $this->input('page', 1));
        $size = (int) $this->input('size', $defaultSize);

        return ['page' => $page, 'size' => min(200, max(1, $size))];
    }

    /**
     * 关键字（keyword / q）。
     */
    public function keyword(): ?string
    {
        $keyword = trim((string) $this->input('keyword', $this->input('q', '')));

        return $keyword === '' ? null : $keyword;
    }

    /**
     * 时间范围 [start, end]（含日期，end 自动补 23:59:59）。
     *
     * @return array{0: string|null, 1: string|null}
     */
    public function dateRange(string $startKey = 'start_date', string $endKey = 'end_date'): array
    {
        $start = $this->input($startKey) ?: $this->input('start');
        $end = $this->input($endKey) ?: $this->input('end');

        return [
            $start ? substr((string) $start, 0, 10).' 00:00:00' : null,
            $end ? substr((string) $end, 0, 10).' 23:59:59' : null,
        ];
    }

    /**
     * 数组型入参统一成 list（支持 ids=1,2,3 与 ids[]=1）。
     *
     * @return list<int>
     */
    public function intList(string $key): array
    {
        $value = $this->input($key, []);

        if (is_string($value)) {
            $value = explode(',', $value);
        }

        if (! is_array($value)) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map('intval', $value), fn (int $id) => $id > 0)));
    }

    protected function failedValidation(Validator $validator): void
    {
        throw new ValidationException($validator);
    }
}
