<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * 业务错误码（见《开发要求》7.1）。
 *
 * 0 为成功；4xxxx 为客户端错误；5xxxx 为服务端错误。
 * 40400/40500/42900 为在文档基础上的扩展，便于前端区分场景。
 */
enum ErrorCode: int
{
    case SUCCESS = 0;
    case VALIDATION_FAILED = 40001;
    case UNAUTHENTICATED = 40100;
    case FORBIDDEN = 40300;
    case DATA_FORBIDDEN = 40301;
    case NOT_FOUND = 40400;
    case METHOD_NOT_ALLOWED = 40500;
    case BUSINESS_CONFLICT = 40900;
    case TOO_MANY_REQUESTS = 42900;
    case SERVER_ERROR = 50000;

    /**
     * 错误码对应的 HTTP 状态码。
     */
    public function httpStatus(): int
    {
        return match ($this) {
            self::SUCCESS => 200,
            self::VALIDATION_FAILED => 422,
            self::UNAUTHENTICATED => 401,
            self::FORBIDDEN, self::DATA_FORBIDDEN => 403,
            self::NOT_FOUND => 404,
            self::METHOD_NOT_ALLOWED => 405,
            self::BUSINESS_CONFLICT => 409,
            self::TOO_MANY_REQUESTS => 429,
            self::SERVER_ERROR => 500,
        };
    }

    /**
     * 默认提示文案（可被具体异常消息覆盖）。
     */
    public function defaultMessage(): string
    {
        return match ($this) {
            self::SUCCESS => 'ok',
            self::VALIDATION_FAILED => '参数校验失败',
            self::UNAUTHENTICATED => '未登录或登录已失效',
            self::FORBIDDEN => '无权限执行该操作',
            self::DATA_FORBIDDEN => '数据权限不足',
            self::NOT_FOUND => '资源不存在',
            self::METHOD_NOT_ALLOWED => '请求方法不被允许',
            self::BUSINESS_CONFLICT => '业务冲突',
            self::TOO_MANY_REQUESTS => '请求过于频繁，请稍后再试',
            self::SERVER_ERROR => '服务器错误',
        };
    }

    /**
     * 兼容 int / 枚举 两种入参。
     */
    public static function fromCode(int|self $code): self
    {
        if ($code instanceof self) {
            return $code;
        }

        return self::tryFrom($code) ?? self::SERVER_ERROR;
    }
}
