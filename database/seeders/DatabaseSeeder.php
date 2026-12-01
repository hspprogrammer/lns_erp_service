<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * 数据库初始化入口（docs/CONVENTIONS.md 6：php artisan migrate --seed）。
 *
 * 顺序不可调换：RolePermissionSeeder 先建角色与权限，DemoDataSeeder 才能给用户绑角色。
 * 两者都是幂等的，可重复执行。
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            // 1) 功能权限 + 5 个角色（《开发要求》3.1）
            RolePermissionSeeder::class,
            // 2) 演示数据：仓库 / 分类 / 物料 / 供应商 / 用户 / 项目 / BOM / 期初库存
            DemoDataSeeder::class,
        ]);
    }
}
