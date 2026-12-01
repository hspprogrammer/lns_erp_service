<?php

use App\Exceptions\ApiExceptionHandler;
use App\Http\Middleware\EnsureJsonResponse;
use App\Http\Middleware\EnsureUserActive;
use App\Http\Middleware\EnsureWarehouseAccess;
use App\Http\Middleware\RecordOperationLog;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // API 一律返回 JSON，并把 Accept 头置为 application/json
        $middleware->api(prepend: [
            EnsureJsonResponse::class,
        ]);

        $middleware->alias([
            // spatie/laravel-permission：功能权限
            'role' => RoleMiddleware::class,
            'permission' => PermissionMiddleware::class,
            'role_or_permission' => RoleOrPermissionMiddleware::class,
            // 数据权限：请求中的 warehouse_id 必须在当前用户可访问仓库内
            'warehouse.access' => EnsureWarehouseAccess::class,
            // 账号状态：停用/已删除用户的 Token 一律视为失效（40100）
            'user.active' => EnsureUserActive::class,
            // 关键操作审计
            'operation.log' => RecordOperationLog::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        ApiExceptionHandler::register($exceptions);
    })->create();
