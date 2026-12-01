<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Enums\ErrorCode;
use App\Support\ApiResponse;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Exceptions\UnauthorizedException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * API 异常统一渲染。
 *
 * 只要请求命中 /api/* 或 Accept: application/json，一律返回 {code,msg,data} 结构，
 * HTTP 状态码与业务错误码保持语义一致（前端拦截器两者都会处理）。
 */
final class ApiExceptionHandler
{
    public static function register(Exceptions $exceptions): void
    {
        $exceptions->render(function (Throwable $e, Request $request) {
            if (! self::isApiRequest($request)) {
                return null;
            }

            return self::toResponse($e, $request);
        });
    }

    public static function isApiRequest(Request $request): bool
    {
        return $request->is('api/*') || $request->expectsJson();
    }

    public static function toResponse(Throwable $e, Request $request): JsonResponse
    {
        // 业务异常自带错误码
        if ($e instanceof BusinessException) {
            return ApiResponse::error($e->errorCode, $e->getMessage(), $e->data);
        }

        // 参数校验失败：40001，data.errors 为字段级明细
        if ($e instanceof ValidationException) {
            $first = collect($e->errors())->flatten()->first() ?? ErrorCode::VALIDATION_FAILED->defaultMessage();

            return ApiResponse::error(
                ErrorCode::VALIDATION_FAILED,
                $first,
                ['errors' => $e->errors()],
            );
        }

        // 未登录 / Token 失效：40100
        // 框架原文是英文（"Unauthenticated."），前端 ElMessage 会直出，这里统一中文
        if ($e instanceof AuthenticationException) {
            return ApiResponse::error(ErrorCode::UNAUTHENTICATED);
        }

        // 功能权限不足：40300（spatie 原文是英文，同样统一中文）
        if ($e instanceof UnauthorizedException || $e instanceof AuthorizationException) {
            return ApiResponse::error(ErrorCode::FORBIDDEN);
        }

        if ($e instanceof MethodNotAllowedHttpException) {
            return ApiResponse::error(ErrorCode::METHOD_NOT_ALLOWED, ErrorCode::METHOD_NOT_ALLOWED->defaultMessage());
        }

        if ($e instanceof ThrottleRequestsException) {
            return ApiResponse::error(ErrorCode::TOO_MANY_REQUESTS, ErrorCode::TOO_MANY_REQUESTS->defaultMessage());
        }

        if ($e instanceof ModelNotFoundException) {
            return ApiResponse::error(ErrorCode::NOT_FOUND, ErrorCode::NOT_FOUND->defaultMessage());
        }

        if ($e instanceof NotFoundHttpException) {
            return ApiResponse::error(ErrorCode::NOT_FOUND, ErrorCode::NOT_FOUND->defaultMessage());
        }

        if ($e instanceof HttpExceptionInterface) {
            $status = $e->getStatusCode();

            return ApiResponse::error(
                self::codeForHttpStatus($status),
                $e->getMessage() !== '' ? $e->getMessage() : self::codeForHttpStatus($status)->defaultMessage(),
                null,
                $status,
            );
        }

        // 数据库异常：不外泄 SQL 细节
        if ($e instanceof QueryException) {
            report($e);

            return ApiResponse::error(
                ErrorCode::SERVER_ERROR,
                config('app.debug') ? '数据库错误：'.$e->getMessage() : ErrorCode::SERVER_ERROR->defaultMessage(),
            );
        }

        report($e);

        return ApiResponse::error(
            ErrorCode::SERVER_ERROR,
            config('app.debug') ? $e->getMessage() : ErrorCode::SERVER_ERROR->defaultMessage(),
        );
    }

    private static function codeForHttpStatus(int $status): ErrorCode
    {
        return match (true) {
            $status === 401 => ErrorCode::UNAUTHENTICATED,
            $status === 403 => ErrorCode::FORBIDDEN,
            $status === 404 => ErrorCode::NOT_FOUND,
            $status === 405 => ErrorCode::METHOD_NOT_ALLOWED,
            $status === 409 => ErrorCode::BUSINESS_CONFLICT,
            $status === 422 => ErrorCode::VALIDATION_FAILED,
            $status === 429 => ErrorCode::TOO_MANY_REQUESTS,
            default => ErrorCode::SERVER_ERROR,
        };
    }
}
