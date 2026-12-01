<?php

declare(strict_types=1);

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // 时区：接口按 ISO 8601 (+08:00) 返回
        Date::use(Carbon::class);

        // 登录接口限流：同一 IP + 账号 每分钟 10 次
        RateLimiter::for('login', function (Request $request) {
            $key = strtolower((string) $request->input('username', $request->ip()));

            return Limit::perMinute(10)->by($request->ip().'|'.$key);
        });

        // 通用写接口限流，防抖
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(600)->by($request->user()?->id ?: $request->ip());
        });
    }
}
