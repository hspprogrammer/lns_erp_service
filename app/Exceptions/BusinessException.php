<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Enums\ErrorCode;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Throwable;

/**
 * 业务异常：所有可预期的业务错误（库存不足、状态非法、数据越权……）都抛这个异常。
 *
 * 用法：throw new BusinessException('库存不足', 40900);
 */
class BusinessException extends RuntimeException
{
    public readonly ErrorCode $errorCode;

    /**
     * @param  int|ErrorCode  $code  业务错误码
     * @param  mixed  $data  额外返回给前端的数据（如冲突明细）
     */
    public function __construct(
        string $message = '',
        int|ErrorCode $code = ErrorCode::BUSINESS_CONFLICT,
        public readonly mixed $data = null,
        ?Throwable $previous = null,
    ) {
        $this->errorCode = ErrorCode::fromCode($code);

        parent::__construct($message !== '' ? $message : $this->errorCode->defaultMessage(), $this->errorCode->value, $previous);
    }

    /**
     * Laravel 会自动调用异常上的 render 方法。
     */
    public function render(Request $request): JsonResponse
    {
        return ApiResponse::error(
            code: $this->errorCode,
            msg: $this->getMessage(),
            data: $this->data,
        );
    }
}
