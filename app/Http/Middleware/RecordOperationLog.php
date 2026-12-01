<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\OperationLog;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * 关键操作审计（《开发要求》9.3）。
 *
 * 用法：->middleware('operation.log:outbound.confirm')
 * 不传参数时使用路由名作为 biz_type。记录失败绝不影响主流程。
 */
class RecordOperationLog
{
    /**
     * 敏感字段不落库。
     *
     * @var list<string>
     */
    private const HIDDEN_FIELDS = ['password', 'password_confirmation', 'old_password', 'new_password', 'token'];

    public function handle(Request $request, Closure $next, ?string $bizType = null): Response
    {
        /** @var Response $response */
        $response = $next($request);

        try {
            $this->record($request, $response, $bizType);
        } catch (Throwable $e) {
            report($e);
        }

        return $response;
    }

    private function record(Request $request, Response $response, ?string $bizType): void
    {
        $user = $request->user();
        $bizType = $bizType ?: ($request->route()?->getName() ?: $request->path());

        $payload = Arr::except($request->all(), self::HIDDEN_FIELDS);

        $bizId = null;
        foreach (['id', 'order', 'version', 'project', 'material', 'warehouse', 'user', 'role'] as $key) {
            $value = $request->route($key);
            if (is_numeric($value)) {
                $bizId = (int) $value;
                break;
            }
        }

        $responseCode = null;
        $content = $response->getContent();
        if (is_string($content) && $content !== '') {
            $decoded = json_decode($content, true);
            if (is_array($decoded) && array_key_exists('code', $decoded)) {
                $responseCode = (int) $decoded['code'];
            }
        }

        OperationLog::query()->create([
            'operator_id' => $user?->id,
            'operator_name' => $user?->name,
            'biz_type' => mb_substr($bizType, 0, 64),
            'biz_id' => $bizId,
            'biz_no' => is_string($request->input('order_no')) ? mb_substr((string) $request->input('order_no'), 0, 32) : null,
            'method' => $request->method(),
            'path' => mb_substr($request->path(), 0, 255),
            'payload' => $payload,
            'ip' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
            'http_status' => $response->getStatusCode(),
            'response_code' => $responseCode,
            'status' => $response->getStatusCode() < 400 && ($responseCode === null || $responseCode === 0) ? 1 : 0,
        ]);
    }
}
