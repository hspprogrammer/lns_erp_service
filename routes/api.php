<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BomVersionController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\EnumController;
use App\Http\Controllers\Api\V1\InboundOrderController;
use App\Http\Controllers\Api\V1\InventoryController;
use App\Http\Controllers\Api\V1\MaterialCategoryController;
use App\Http\Controllers\Api\V1\MaterialController;
use App\Http\Controllers\Api\V1\OperationLogController;
use App\Http\Controllers\Api\V1\OutboundOrderController;
use App\Http\Controllers\Api\V1\ProjectController;
use App\Http\Controllers\Api\V1\PurchaseOrderController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\ReturnOrderController;
use App\Http\Controllers\Api\V1\RoleController;
use App\Http\Controllers\Api\V1\ScanController;
use App\Http\Controllers\Api\V1\SupplierController;
use App\Http\Controllers\Api\V1\UserController;
use App\Http\Controllers\Api\V1\WarehouseController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API v1 路由（《开发要求》7.2）
|--------------------------------------------------------------------------
| 认证：Authorization: Bearer {token}（Sanctum），禁止 session。
| 响应：{ "code": 0, "msg": "ok", "data": {} }
| 权限：permission:xxx 为功能权限；warehouse.access 为数据权限（仓库越权 40301）。
*/

Route::prefix('v1')->group(function () {

    // ---------- 公开接口 ----------
    Route::post('auth/login', [AuthController::class, 'login'])
        ->middleware('throttle:login')
        ->name('auth.login');

    // 扫码解析：小程序 / PC 扫码落地页共用，未登录可访问（6.3 / 6.4）
    Route::get('scan/{shortCode}', [ScanController::class, 'show'])
        ->where('shortCode', '[A-Z2-9]{6,12}')
        ->name('scan.show');

    // ---------- 需登录 ----------
    // user.active：账号被停用或删除后，已签发的 Token 立即失效（40100）
    Route::middleware(['auth:sanctum', 'user.active'])->group(function () {

        // 认证
        Route::get('auth/me', [AuthController::class, 'me'])->name('auth.me');
        Route::post('auth/refresh', [AuthController::class, 'refresh'])->name('auth.refresh');
        Route::post('auth/logout', [AuthController::class, 'logout'])->name('auth.logout');
        Route::put('auth/profile', [AuthController::class, 'updateProfile'])->name('auth.profile.update');
        Route::put('auth/password', [AuthController::class, 'updatePassword'])->name('auth.password.update');

        // 枚举字典（前端下拉/标签）
        Route::get('enums', [EnumController::class, 'index'])->name('enums.index');

        // 首页待办
        Route::get('dashboard/summary', [DashboardController::class, 'summary'])->name('dashboard.summary');

        // 物料分类
        Route::get('material-categories', [MaterialCategoryController::class, 'index'])->middleware('permission:material.view')->name('material-categories.index');
        Route::post('material-categories', [MaterialCategoryController::class, 'store'])->middleware('permission:category.create', 'operation.log:category.create')->name('material-categories.store');
        Route::put('material-categories/{id}', [MaterialCategoryController::class, 'update'])->middleware('permission:category.update', 'operation.log:category.update')->name('material-categories.update');
        Route::delete('material-categories/{id}', [MaterialCategoryController::class, 'destroy'])->middleware('permission:category.delete', 'operation.log:category.delete')->name('material-categories.destroy');

        // 物料
        Route::get('materials', [MaterialController::class, 'index'])->middleware('permission:material.view')->name('materials.index');
        Route::post('materials', [MaterialController::class, 'store'])->middleware('permission:material.create', 'operation.log:material.create')->name('materials.store');
        Route::get('materials/{id}', [MaterialController::class, 'show'])->middleware('permission:material.view')->name('materials.show');
        Route::put('materials/{id}', [MaterialController::class, 'update'])->middleware('permission:material.update', 'operation.log:material.update')->name('materials.update');
        Route::delete('materials/{id}', [MaterialController::class, 'destroy'])->middleware('permission:material.delete', 'operation.log:material.delete')->name('materials.destroy');
        // 批量生成二维码标签 PDF（6.2）
        Route::post('materials/qrcode/batch', [MaterialController::class, 'qrcodeBatch'])->middleware('permission:material.qrcode', 'operation.log:material.qrcode')->name('materials.qrcode.batch');
        Route::get('materials/{id}/qrcode', [MaterialController::class, 'qrcode'])->middleware('permission:material.view')->name('materials.qrcode.show');

        // 仓库
        Route::get('warehouses', [WarehouseController::class, 'index'])->name('warehouses.index');
        // 全量启用仓库（不受数据权限过滤），仅用于管理员给他人配置数据权限；必须排在 {id} 之前
        Route::get('warehouses/options', [WarehouseController::class, 'options'])->middleware('permission:user.update')->name('warehouses.options');
        Route::post('warehouses', [WarehouseController::class, 'store'])->middleware('permission:warehouse.create', 'operation.log:warehouse.create')->name('warehouses.store');
        Route::get('warehouses/{id}', [WarehouseController::class, 'show'])->name('warehouses.show');
        Route::put('warehouses/{id}', [WarehouseController::class, 'update'])->middleware('permission:warehouse.update', 'warehouse.access', 'operation.log:warehouse.update')->name('warehouses.update');
        Route::delete('warehouses/{id}', [WarehouseController::class, 'destroy'])->middleware('permission:warehouse.delete', 'warehouse.access', 'operation.log:warehouse.delete')->name('warehouses.destroy');

        // 供应商
        Route::get('suppliers', [SupplierController::class, 'index'])->middleware('permission:supplier.view')->name('suppliers.index');
        Route::post('suppliers', [SupplierController::class, 'store'])->middleware('permission:supplier.create', 'operation.log:supplier.create')->name('suppliers.store');
        Route::put('suppliers/{id}', [SupplierController::class, 'update'])->middleware('permission:supplier.update', 'operation.log:supplier.update')->name('suppliers.update');
        Route::delete('suppliers/{id}', [SupplierController::class, 'destroy'])->middleware('permission:supplier.delete', 'operation.log:supplier.delete')->name('suppliers.destroy');

        // 库存
        Route::get('inventory', [InventoryController::class, 'index'])->middleware('permission:inventory.view')->name('inventory.index');
        Route::get('inventory/low-stock', [InventoryController::class, 'lowStock'])->middleware('permission:inventory.view')->name('inventory.low-stock');
        Route::get('inventory/txns', [InventoryController::class, 'txns'])->middleware('permission:inventory.view')->name('inventory.txns');
        Route::post('inventory/adjust', [InventoryController::class, 'adjust'])->middleware('permission:inventory.adjust', 'warehouse.access', 'operation.log:inventory.adjust')->name('inventory.adjust');
        Route::get('inventory/reconcile', [InventoryController::class, 'reconcile'])->middleware('permission:inventory.view')->name('inventory.reconcile');

        // 入库单
        Route::get('inbound-orders', [InboundOrderController::class, 'index'])->middleware('permission:inbound.view')->name('inbound-orders.index');
        Route::post('inbound-orders', [InboundOrderController::class, 'store'])->middleware('permission:inbound.create', 'warehouse.access', 'operation.log:inbound.create')->name('inbound-orders.store');
        Route::get('inbound-orders/{id}', [InboundOrderController::class, 'show'])->middleware('permission:inbound.view')->name('inbound-orders.show');
        Route::put('inbound-orders/{id}', [InboundOrderController::class, 'update'])->middleware('permission:inbound.create', 'warehouse.access', 'operation.log:inbound.update')->name('inbound-orders.update');
        Route::post('inbound-orders/{id}/confirm', [InboundOrderController::class, 'confirm'])->middleware('permission:inbound.confirm', 'operation.log:inbound.confirm')->name('inbound-orders.confirm');
        Route::post('inbound-orders/{id}/cancel', [InboundOrderController::class, 'cancel'])->middleware('permission:inbound.cancel', 'operation.log:inbound.cancel')->name('inbound-orders.cancel');

        // 领料出库单
        Route::get('outbound-orders', [OutboundOrderController::class, 'index'])->middleware('permission:outbound.view')->name('outbound-orders.index');
        Route::get('outbound-orders/bom-lines', [OutboundOrderController::class, 'bomLines'])->middleware('permission:outbound.view')->name('outbound-orders.bom-lines');
        Route::post('outbound-orders', [OutboundOrderController::class, 'store'])->middleware('permission:outbound.create', 'warehouse.access', 'operation.log:outbound.create')->name('outbound-orders.store');
        Route::get('outbound-orders/{id}', [OutboundOrderController::class, 'show'])->middleware('permission:outbound.view')->name('outbound-orders.show');
        Route::put('outbound-orders/{id}', [OutboundOrderController::class, 'update'])->middleware('permission:outbound.create', 'warehouse.access', 'operation.log:outbound.update')->name('outbound-orders.update');
        Route::post('outbound-orders/{id}/submit', [OutboundOrderController::class, 'submit'])->middleware('permission:outbound.submit', 'operation.log:outbound.submit')->name('outbound-orders.submit');
        Route::post('outbound-orders/{id}/approve', [OutboundOrderController::class, 'approve'])->middleware('permission:outbound.approve', 'operation.log:outbound.approve')->name('outbound-orders.approve');
        Route::post('outbound-orders/{id}/reject', [OutboundOrderController::class, 'reject'])->middleware('permission:outbound.approve', 'operation.log:outbound.reject')->name('outbound-orders.reject');
        Route::post('outbound-orders/{id}/confirm', [OutboundOrderController::class, 'confirm'])->middleware('permission:outbound.confirm', 'operation.log:outbound.confirm')->name('outbound-orders.confirm');
        Route::post('outbound-orders/{id}/cancel', [OutboundOrderController::class, 'cancel'])->middleware('permission:outbound.cancel', 'operation.log:outbound.cancel')->name('outbound-orders.cancel');

        // 退库单
        Route::get('return-orders', [ReturnOrderController::class, 'index'])->middleware('permission:return.view')->name('return-orders.index');
        Route::post('return-orders', [ReturnOrderController::class, 'store'])->middleware('permission:return.create', 'warehouse.access', 'operation.log:return.create')->name('return-orders.store');
        Route::get('return-orders/{id}', [ReturnOrderController::class, 'show'])->middleware('permission:return.view')->name('return-orders.show');
        Route::put('return-orders/{id}', [ReturnOrderController::class, 'update'])->middleware('permission:return.create', 'warehouse.access', 'operation.log:return.update')->name('return-orders.update');
        Route::post('return-orders/{id}/confirm', [ReturnOrderController::class, 'confirm'])->middleware('permission:return.confirm', 'operation.log:return.confirm')->name('return-orders.confirm');
        Route::post('return-orders/{id}/cancel', [ReturnOrderController::class, 'cancel'])->middleware('permission:return.cancel', 'operation.log:return.cancel')->name('return-orders.cancel');

        // 项目
        Route::get('projects', [ProjectController::class, 'index'])->middleware('permission:project.view')->name('projects.index');
        Route::post('projects', [ProjectController::class, 'store'])->middleware('permission:project.create', 'operation.log:project.create')->name('projects.store');
        Route::get('projects/{id}', [ProjectController::class, 'show'])->middleware('permission:project.view')->name('projects.show');
        Route::put('projects/{id}', [ProjectController::class, 'update'])->middleware('permission:project.update', 'operation.log:project.update')->name('projects.update');
        Route::delete('projects/{id}', [ProjectController::class, 'destroy'])->middleware('permission:project.delete', 'operation.log:project.delete')->name('projects.destroy');
        Route::get('projects/{id}/consumption', [ProjectController::class, 'consumption'])->middleware('permission:report.consumption.view')->name('projects.consumption');

        // BOM 版本
        Route::get('projects/{id}/bom/versions', [BomVersionController::class, 'index'])->middleware('permission:bom.view')->name('bom.versions.index');
        Route::post('projects/{id}/bom/versions', [BomVersionController::class, 'store'])->middleware('permission:bom.draft', 'operation.log:bom.draft')->name('bom.versions.store');
        Route::get('bom/versions/{id}', [BomVersionController::class, 'show'])->middleware('permission:bom.view')->name('bom.versions.show');
        Route::put('bom/versions/{id}', [BomVersionController::class, 'update'])->middleware('permission:bom.edit', 'operation.log:bom.edit')->name('bom.versions.update');
        Route::post('bom/versions/{id}/publish', [BomVersionController::class, 'publish'])->middleware('permission:bom.publish', 'operation.log:bom.publish')->name('bom.versions.publish');
        Route::delete('bom/versions/{id}', [BomVersionController::class, 'destroy'])->middleware('permission:bom.edit', 'operation.log:bom.delete')->name('bom.versions.destroy');
        Route::get('bom/versions/{a}/diff/{b}', [BomVersionController::class, 'diff'])->middleware('permission:bom.view')->name('bom.versions.diff');

        // 采购（一期：采购单 + 到货登记，支持直发）
        Route::get('purchase-orders', [PurchaseOrderController::class, 'index'])->middleware('permission:purchase.view')->name('purchase-orders.index');
        Route::post('purchase-orders', [PurchaseOrderController::class, 'store'])->middleware('permission:purchase.create', 'operation.log:purchase.create')->name('purchase-orders.store');
        Route::get('purchase-orders/{id}', [PurchaseOrderController::class, 'show'])->middleware('permission:purchase.view')->name('purchase-orders.show');
        Route::put('purchase-orders/{id}', [PurchaseOrderController::class, 'update'])->middleware('permission:purchase.create', 'operation.log:purchase.update')->name('purchase-orders.update');
        Route::post('purchase-orders/{id}/receive', [PurchaseOrderController::class, 'receive'])->middleware('permission:purchase.receive', 'operation.log:purchase.receive')->name('purchase-orders.receive');
        Route::post('purchase-orders/{id}/cancel', [PurchaseOrderController::class, 'cancel'])->middleware('permission:purchase.create', 'operation.log:purchase.cancel')->name('purchase-orders.cancel');

        // 报表
        Route::get('reports/consumption', [ReportController::class, 'consumption'])->middleware('permission:report.consumption.view')->name('reports.consumption');
        Route::get('reports/consumption/export', [ReportController::class, 'exportConsumption'])->middleware('permission:report.consumption.view')->name('reports.consumption.export');

        // 用户与角色
        Route::get('users', [UserController::class, 'index'])->middleware('permission:user.view')->name('users.index');
        // 负责人下拉选项（项目/BOM 页需要，project.view 或 user.view 任一即可）；必须排在 {id} 之前
        Route::get('users/options', [UserController::class, 'options'])->middleware('permission:project.view|user.view')->name('users.options');
        Route::post('users', [UserController::class, 'store'])->middleware('permission:user.create', 'operation.log:user.create')->name('users.store');
        Route::get('users/{id}', [UserController::class, 'show'])->middleware('permission:user.view')->name('users.show');
        Route::put('users/{id}', [UserController::class, 'update'])->middleware('permission:user.update', 'operation.log:user.update')->name('users.update');
        Route::delete('users/{id}', [UserController::class, 'destroy'])->middleware('permission:user.delete', 'operation.log:user.delete')->name('users.destroy');
        Route::post('users/{id}/reset-password', [UserController::class, 'resetPassword'])->middleware('permission:user.update', 'operation.log:user.reset-password')->name('users.reset-password');
        Route::put('users/{id}/warehouses', [UserController::class, 'syncWarehouses'])->middleware('permission:user.update', 'operation.log:user.warehouses')->name('users.warehouses');

        Route::get('roles', [RoleController::class, 'index'])->middleware('permission:role.view')->name('roles.index');
        Route::post('roles', [RoleController::class, 'store'])->middleware('permission:role.create', 'operation.log:role.create')->name('roles.store');
        Route::put('roles/{id}', [RoleController::class, 'update'])->middleware('permission:role.update', 'operation.log:role.update')->name('roles.update');
        Route::delete('roles/{id}', [RoleController::class, 'destroy'])->middleware('permission:role.delete', 'operation.log:role.delete')->name('roles.destroy');
        Route::get('permissions', [RoleController::class, 'permissions'])->middleware('permission:role.view')->name('permissions.index');

        // 操作日志
        Route::get('operation-logs', [OperationLogController::class, 'index'])->middleware('permission:log.view')->name('operation-logs.index');
    });
});
