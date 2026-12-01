<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\ErrorCode;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\ResourceCollection;

/**
 * 统一响应体（见《开发要求》7.1）。
 *
 * 成功：{ "code": 0, "msg": "ok", "data": {} }
 * 分页：{ "code": 0, "msg": "ok", "data": { "list": [], "total": 0, "page": 1, "size": 20 } }
 * 失败：{ "code": 40900, "msg": "库存不足", "data": null }
 */
final class ApiResponse
{
    private function __construct() {}

    public static function success(mixed $data = null, string $msg = 'ok', int $httpStatus = 200): JsonResponse
    {
        return new JsonResponse([
            'code' => ErrorCode::SUCCESS->value,
            'msg' => $msg,
            'data' => self::prepare($data),
        ], $httpStatus);
    }

    /**
     * 分页响应：list / total / page / size。
     */
    public static function paginated(LengthAwarePaginator $paginator, string $msg = 'ok'): JsonResponse
    {
        $items = $paginator->getCollection();

        return new JsonResponse([
            'code' => ErrorCode::SUCCESS->value,
            'msg' => $msg,
            'data' => [
                'list' => self::prepare($items instanceof Arrayable ? $items->toArray() : $items->all()),
                'total' => $paginator->total(),
                'page' => $paginator->currentPage(),
                'size' => $paginator->perPage(),
            ],
        ], 200);
    }

    public static function error(
        ErrorCode|int $code = ErrorCode::SERVER_ERROR,
        string $msg = '',
        mixed $data = null,
        ?int $httpStatus = null,
    ): JsonResponse {
        $errorCode = ErrorCode::fromCode($code);

        return new JsonResponse([
            'code' => $errorCode->value,
            'msg' => $msg !== '' ? $msg : $errorCode->defaultMessage(),
            'data' => self::prepare($data),
        ], $httpStatus ?? $errorCode->httpStatus());
    }

    /**
     * Resource / Arrayable 统一转数组，避免 json_encode 出意外结构。
     */
    private static function prepare(mixed $data): mixed
    {
        if ($data instanceof ResourceCollection || $data instanceof Arrayable) {
            return $data->toArray(request());
        }

        return $data;
    }
}
