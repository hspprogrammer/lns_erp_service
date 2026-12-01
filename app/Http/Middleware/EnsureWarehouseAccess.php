<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Enums\ErrorCode;
use App\Exceptions\BusinessException;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 数据权限中间件：仓库越权直接拒绝（40301）。
 *
 * 《开发要求》3.2：所有涉及 warehouse_id 的查询与写入，必须经过
 * User::accessibleWarehouseIds() 校验。路由层挂本中间件做第一道拦截，
 * Service 层再校验一次（双保险），禁止在 Controller 里手写 whereIn。
 *
 * 检查来源：
 *  - 路由参数 warehouse / warehouse_id
 *  - 查询参数 warehouse_id / warehouse_ids
 *  - 请求体 warehouse_id
 */
class EnsureWarehouseAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var User|null $user */
        $user = $request->user();

        if ($user === null) {
            throw new BusinessException(ErrorCode::UNAUTHENTICATED->defaultMessage(), ErrorCode::UNAUTHENTICATED);
        }

        foreach ($this->warehouseIdsFrom($request) as $warehouseId) {
            if (! $user->canAccessWarehouse($warehouseId)) {
                throw new BusinessException(
                    sprintf('无权访问仓库[%d]的数据', $warehouseId),
                    ErrorCode::DATA_FORBIDDEN,
                );
            }
        }

        return $next($request);
    }

    /**
     * @return list<int>
     */
    private function warehouseIdsFrom(Request $request): array
    {
        $raw = [];

        foreach (['warehouse', 'warehouse_id'] as $key) {
            $value = $request->route($key);
            if ($value !== null) {
                $raw[] = $value;
            }
            if (($value = $request->input($key)) !== null) {
                $raw[] = $value;
            }
        }

        foreach (['warehouse_ids'] as $key) {
            $value = $request->input($key);
            if (is_array($value)) {
                $raw = array_merge($raw, $value);
            }
        }

        $ids = [];
        foreach ($raw as $value) {
            if (is_array($value)) {
                continue;
            }
            if (is_numeric($value) && (int) $value > 0) {
                $ids[] = (int) $value;
            }
        }

        return array_values(array_unique($ids));
    }
}
