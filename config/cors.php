<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| 跨域配置
|--------------------------------------------------------------------------
| 前端是独立项目 erp_web（开发期 http://localhost:5173）。
| 开发期走 vite proxy、生产走 nginx 反代时属于同域，不触发 CORS；
| 若前后端分开部署（不同域名/端口），在 .env 里配置 CORS_ALLOWED_ORIGINS。
| 认证使用 Sanctum Bearer Token（无 Cookie），因此不需要 supports_credentials。
*/

return [
    'paths' => ['api/*', 'sanctum/*', 'up'],

    'allowed_methods' => ['*'],

    'allowed_origins' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('CORS_ALLOWED_ORIGINS', 'http://localhost:5173,http://127.0.0.1:5173'))
    ))),

    'allowed_origins_patterns' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('CORS_ALLOWED_ORIGINS_PATTERNS', ''))
    ))),

    'allowed_headers' => ['*'],

    'exposed_headers' => ['Content-Disposition'],

    'max_age' => 86400,

    'supports_credentials' => false,
];
