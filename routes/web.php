<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web 路由（API-only 后端）
|--------------------------------------------------------------------------
| 前端是独立项目 erp_web（Vue3 SPA），后端只提供 /api/v1 接口与 Swagger 文档。
| 二维码落地页 /s/{shortCode} 由 erp_web 提供，域名取 config('wms.qr_base_url')。
*/

Route::get('/', fn () => response()->json([
    'service' => config('app.name'),
    'version' => 'v1.0.0',
    'api' => url('/api/v1'),
    'docs' => url('/api-docs'),
    'health' => url('/up'),
    'frontend' => config('wms.qr_base_url'),
    'time' => now()->toIso8601String(),
]));
