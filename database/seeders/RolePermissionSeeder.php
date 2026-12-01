<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\Permission as PermissionCode;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * 角色与功能权限初始化（《开发要求》3.1 / docs/CONVENTIONS.md 4.1）。
 *
 * 权限码与角色矩阵的唯一真相是 App\Enums\Permission（本 Seeder 只做同步）。
 * 幂等：Permission::firstOrCreate + Role::firstOrCreate + syncPermissions，可重复执行。
 *
 * 角色中文名（spatie roles 表只有 name 字段，中文名不落库，见 PermissionCode::ROLE_LABELS）：
 *  - admin           系统管理员：用户 / 角色 / 物料 / 仓库 / 全局配置（全部权限）
 *  - project_manager 项目经理：建项目/管项目、审批领料、看项目消耗（2026-11-30 需求变更新增）
 *  - warehouse       仓库管理员：所属仓库的入库、出库确认、退库、库存调整、打码
 *  - elec_design     电气设计：维护电气 BOM、提领料申请、看项目消耗（不再建项目）
 *  - mech_design     机械设计：同电气，维护机械 BOM
 *  - purchase        采购：采购申请、到货登记、供应商、物料价格
 *
 * 数据权限（能操作哪些仓库）不在这里，走 warehouse_user（见 DemoDataSeeder）。
 */
class RolePermissionSeeder extends Seeder
{
    public function run(): void
    {
        // 同步前清缓存，避免 spatie 读到旧权限集合
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        // 固定 web guard：auth:sanctum 会把运行时默认 guard 改成 sanctum，
        // 角色与权限必须与 User::$guard_name 保持一致，否则按名字查不到权限。
        $guard = defined(PermissionCode::class.'::GUARD') ? PermissionCode::GUARD : 'web';

        foreach (PermissionCode::all() as $code) {
            Permission::query()->firstOrCreate([
                'name' => $code,
                'guard_name' => $guard,
            ]);
        }

        foreach (PermissionCode::matrix() as $roleName => $permissions) {
            $role = Role::query()->firstOrCreate([
                'name' => $roleName,
                'guard_name' => $guard,
            ]);

            // syncPermissions 幂等：多退少补，且会自动刷新 spatie 权限缓存
            $role->syncPermissions($permissions);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
