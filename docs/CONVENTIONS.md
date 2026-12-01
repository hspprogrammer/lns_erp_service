# 仓管系统（WMS）开发约定与决策

> 本文件是**前后端与所有协作代理的统一约定**。开发前必读：`开发要求.md`（需求原文）、本文件（落地约定）、`routes/api.php`（接口契约）、`database/migrations/*`（表结构真相）。

## 0. 协作代理 token 纪律（所有子代理必须遵守）

1. **不要读 `开发要求.md`**（544 行）：规则已浓缩在本文件 + `database/migrations/*` + `routes/api.php`，以这三处为唯一依据。
2. 不要回读自己刚写的文件；不要用 read/glob/grep 做“确认性”重复检索。
3. 报告 ≤25 行、**不贴代码**：只给文件清单 + 设计决定 + 风险点。
4. 命令输出一律截断（`| Select-Object -Last N`）；批量语法检查只输出失败项。
5. 注释精简（一行中文即可），不生成额外 README/说明文档。
6. 只改自己任务范围内的文件；共享文件（`routes/*`、`composer.json`、`package.json`、`docs/*`、`app/Support/*`、`app/Services/InventoryService.php`、`app/Jobs/*`、`app/Models/User.php`、迁移）由主控维护，**不要改**。

## 1. 技术栈（已落地）

| 层 | 选型 | 说明 |
|---|---|---|
| 后端 | **Laravel 13** + PHP 8.4（要求 ^8.3） | 原骨架为 Laravel 12 Inertia 版，已升级到 13 |
| 认证 | Laravel Sanctum（Bearer Token） | 禁用 session 认证；小程序复用同一套接口 |
| 权限 | spatie/laravel-permission | 功能权限（按钮级）+ `warehouse_user` 数据权限 |
| 数据库 | MySQL 8.0，库名 `lns_erp`（root/Aa123456） | 测试库 `lns_erp_test` |
| 缓存/队列 | 本机未装 Redis → `CACHE_STORE=database`、`QUEUE_CONNECTION=database` | 部署 Redis 后改 `.env` 即可，代码不依赖具体驱动 |
| 二维码 | simplesoftwareio/simple-qrcode | 短码 URL，不编码业务信息 |
| PDF | barryvdh/laravel-dompdf | 40×30mm 标签 |
| 对象存储 | league/flysystem-aws-s3-v3（MinIO/S3） | 默认 `local` 磁盘，配置见 `.env.example` |
| 接口文档 | darkaonline/l5-swagger（OpenAPI） | `/api-docs` |
| 前端 | Vue 3 + TS + Vite + **Element Plus** + Pinia + Vue Router 4 + Axios | **独立项目 `../erp_web`**，不在本仓库内 |

**架构决定**：**前后端分离的两个独立项目**。
- `D:\code\LNS\ERP\erp_service`：Laravel 13 纯 API 后端（`/api/v1`），不含任何前端构建产物；`routes/web.php` 只返回服务信息，Swagger 在 `/api-docs`。
- `D:\code\LNS\ERP\erp_web`：Vue 3 + Element Plus SPA（独立 `package.json` / `vite.config.ts` / `index.html`，源码在 `src/`）。开发期 vite dev server（127.0.0.1:5173）用 proxy 把 `/api`、`/storage` 转发到 `http://localhost:8000`，天然同域免 CORS；生产用 nginx 托管 `dist` 并反代 `/api`。
- 跨域兜底：后端 `config/cors.php` 读 `CORS_ALLOWED_ORIGINS`（Sanctum Bearer Token，无 Cookie，`supports_credentials=false`）。
- 扫码落地页 `/s/:shortCode` 由 erp_web 提供；二维码内容的域名取后端 `config('wms.qr_base_url')`（`.env` 的 `WMS_QR_BASE_URL`，指向 erp_web）。接口与小程序完全复用。

Composer 镜像：项目级 `repositories.packagist = https://mirrors.tencent.com/composer/`（阿里云镜像元数据过期，无法解析 Laravel 13）。

## 2. 表命名与结构

- **表名按文档用单数**：`warehouse`、`material`、`inventory`、`inventory_txn`、`project`、`bom_version`、`bom_item`、`inbound_order`、`outbound_order`、`return_order`、`purchase_order`、`project_material_summary`、`operation_log`、`supplier`、`warehouse_user`、`material_category`、`warehouse_location`。Model 必须显式 `protected $table`。
- 软删除只用于主数据（warehouse/material/material_category/project/supplier/users），**流水与单据禁止软删除**。
- 数量一律 `DECIMAL(14,3)`，金额 `DECIMAL(14,2)`；Model cast `'decimal:3'` / `'decimal:2'`（JSON 输出为字符串）。
- `inventory.location_id`、各单据明细 `location_id` 用 `NOT NULL DEFAULT 0`（0=未启用库位），否则 MySQL 唯一索引对 NULL 不去重。

## 3. 遗留项决策（《开发要求》10.3，已按下列默认值实现，业务方如需调整只改配置/枚举）

1. 批次/序列号：一期只落地 `QTY`，`BATCH`/`SERIAL` 字段与枚举预留，不做批次台账。
2. 审批级数：**单级审批**，硬编码状态机；超 BOM 领用需审批人 `allow_exceed=true` 放行。
3. 退库是否强制关联原领料单：**不强制**（`outbound_order_id` 可空）；关联时精确回填 `related_txn_id`，未关联时按 `project_id + material_id` 找最近一条 OUT 流水。
4. 库位：**一期不启用**（表已建，字段默认 0）。
5. 采购到货允许直发项目现场：**允许**（`receive.mode=DIRECT` → `DIRECT_OUT` 流水，不动 `inventory`）。
6. BOM 按专业拆分：**是**（`discipline = ELEC | MECH`），消耗统计合并。
7. **（新增待确认）主数据编码软删后是否允许复用**：当前 `material.code` / `supplier.code` 为唯一索引且校验未排除软删行 → 软删后编码永久占用，需业务确认是否放开。

## 4. 后端编码约定

- 目录：`app/Enums`（字符串枚举）、`app/Models`、`app/Services`（业务）、`app/Http/Controllers/Api/V1`（薄控制器）、`app/Http/Requests`（校验）、`app/Http/Resources`（出参）、`app/Jobs`、`app/Console/Commands`、`app/Support`。
- 所有类文件 `declare(strict_types=1);`，PSR-12，注释用中文并标注文档章节。
- **响应**：只通过 `App\Support\ApiResponse::success() / paginated() / error()` 返回；分页返回 `{list,total,page,size}`。
- **异常**：业务错误抛 `App\Exceptions\BusinessException`（`new BusinessException('库存不足', 40900)`），错误码见 `App\Enums\ErrorCode`；统一由 `App\Exceptions\ApiExceptionHandler` 渲染成 `{code,msg,data}`。
- **控制器不写业务**：只做参数校验（FormRequest）+ 调 Service + 返回 Resource。
- **数据权限**：一律 `$user->accessibleWarehouseIds()` / `$user->assertCanAccessWarehouse($id)`；路由再挂 `warehouse.access` 中间件；**禁止在 Controller 手写 whereIn**。
- **库存变动铁律**：`inventory` 与 `inventory_txn` 必须在同一个 `DB::transaction` 内双写，`lockForUpdate()` 必须在事务内；事务内禁止文件/HTTP/消息等慢操作；异步统计走队列 Job。
- **单号**：`App\Support\OrderNoGenerator`（前缀+日期+序号，如 `OB20261130001`）；短码 `App\Support\ShortCode`（8 位 Base32，去掉 `0/O/1/I`）。
- 时间：ISO 8601 +08:00（`APP_TIMEZONE=Asia/Shanghai`）。
- 审计：关键写操作路由挂 `operation.log:<biz_type>` 中间件。
- **权限 guard 固定 `web`**（`App\Enums\Permission::GUARD`、`User::$guard_name = 'web'`）：`auth:sanctum` 认证成功后 `Auth::shouldUse('sanctum')` 会在运行时把默认 guard 改成 `sanctum`，所以**禁止**用 `config('auth.defaults.guard')` 推导 spatie 的 guard，角色/权限写操作一律传**模型**而非字符串。
- **`config/auth.php` 必须显式声明 `sanctum` guard 的 `provider => 'users'`**：否则 `getModelForGuard('sanctum')` 返回 null，`Role::users()` / `withCount('users')` 抛 `Class name must be a valid object or a string`，`GET /api/v1/roles` 必然 500（已修，勿回退）。
- **停用即失效**：登录组挂 `user.active` 中间件（停用/软删用户的旧 Token → 40100 并吊销），`UserService::update()` 在 status→0 时也主动 `tokens()->delete()`。

### 4.1 权限码（功能权限，spatie）

`material.view/create/update/delete/qrcode`、`category.create/update/delete`、`warehouse.view/create/update/delete`、`supplier.view/create/update/delete`、`inventory.view/adjust`、`inbound.view/create/confirm/cancel`、`outbound.view/create/submit/approve/confirm/cancel`、`return.view/create/confirm/cancel`、`project.view/create/update/delete`、`bom.view/draft/edit/publish`、`purchase.view/create/receive`、`report.consumption.view`、`user.view/create/update/delete`、`role.view/create/update/delete`、`log.view`

角色：`admin`（全部）、`project_manager`（项目经理：建项目/管项目、审批领料、看消耗）、`warehouse`（仓库作业）、`elec_design` / `mech_design`（**只维护本专业 BOM、提领料申请、看消耗，不建项目**）、`purchase`（采购/到货/供应商/价格）。详见 `database/seeders/RolePermissionSeeder.php` 与 `app/Enums/Permission.php`（权限码唯一真相）。

> 2026-11-30 需求变更（第 7 条）：新增 `project_manager` 角色。项目由项目经理创建与管理、查看项目消耗并审批领料（`outbound.approve` 授予 PM 与 admin）；电气/机械设计不再持有 `project.create/update/delete`。
> 注意：领料审批/单据查看同样受**数据权限**约束（3.2 统一走 `accessibleWarehouseIds`，审批路径内有 `assertCanAccessWarehouse`）——PM 账号必须在 `warehouse_user` 绑定相关仓库，否则 40301。演示账号 pm01 已绑定全部仓库。

### 4.2 状态机

- 入库单：`DRAFT → CONFIRMED | CANCELLED`
- 领料单：`DRAFT → SUBMITTED → APPROVED → CONFIRMED`，前置状态可 `CANCELLED`；`reject` 回到 `DRAFT`
- 退库单：`DRAFT → CONFIRMED | CANCELLED`
- BOM：`DRAFT → EFFECTIVE`，同项目同专业原 `EFFECTIVE → OBSOLETE`；**EFFECTIVE 只读**
- 采购单：`DRAFT → ORDERED → PARTIAL → RECEIVED`，可 `CANCELLED`

## 5. 前端编码约定（项目：erp_web）

- 入口 `src/main.ts` → `createApp` + `createPinia` + `router` + `ElementPlus`（中文 locale）+ 全局图标。
- 目录：`src/api/`（按模块封装接口）、`src/stores/`（auth/app/dict）、`src/router/`（含守卫与动态路由）、`src/layouts/`、`src/views/`、`src/components/`、`src/directives/`（`v-permission`）、`src/utils/`（request.ts 拦截器、format.ts）、`src/types/`、`src/styles/`。
- `utils/request.ts`：Axios 实例，`baseURL = import.meta.env.VITE_API_BASE_URL ?? '/api/v1'`；请求头带 `Authorization: Bearer`；响应拦截统一解包 `{code,msg,data}`，`code!==0` 用 `ElMessage.error(msg)` 提示并 reject；`40100/401` 清 token 跳登录；不吞错误。
- 权限：路由按后端 `/auth/me` 返回的权限码动态挂载；按钮级 `v-permission="'outbound.confirm'"`，**无权限直接不渲染**；仓库选择器只用 `accessibleWarehouses`；禁止 `if (role === 'admin')` 硬编码业务判断。
- 首页跳转：根路由 `/` **不写静态 `redirect: '/dashboard'`**（业务路由是登录后动态挂载的，静态 redirect 会在挂载前解析失败落到 404）；由 `router/guard.ts` 的 `resolveHomePath()` 按 permissions 取第一个有权业务路由。
- 未登录一律跳 `/login?redirect=`：`/404` 路由**不设 `meta.public`**，未知地址在未登录时由守卫转登录页（避免"未登录却直接看到 404"）。
- Token 存 `localStorage`（键 `wms_token`）。
- 数量/金额按字符串处理，展示时格式化，提交时原样回传。

## 7. 模块分工与跨模块契约（wave2 三组代理必须遵守）

### 7.1 文件归属（只能改自己范围内的文件）

| 组 | 负责模块 | 拥有的文件 |
|---|---|---|
| **A 单据组** | 库存 + 入库 + 领料出库 + 退库 + 对账 | `app/Services/{InventoryQueryService,InboundOrderService,OutboundOrderService,ReturnOrderService}.php`、`app/Http/Controllers/Api/V1/{InventoryController,InboundOrderController,OutboundOrderController,ReturnOrderController}.php`、对应的 `app/Http/Requests/Inventory/*`、`Requests/Inbound/*`、`Requests/Outbound/*`、`Requests/ReturnOrder/*`、`app/Http/Resources/{Inventory,InventoryTxn,InboundOrder,OutboundOrder,ReturnOrder}*.php`、`app/Console/Commands/ReconcileInventory.php`、`tests/Feature/Inventory/*`、`tests/Feature/Inbound/*`、`tests/Feature/Outbound/*`、`tests/Feature/ReturnOrder/*` |
| **B 主数据/系统组** | 认证 + 枚举字典 + 首页 + 物料/分类/仓库/供应商 + 二维码标签 + 用户/角色/日志 | `app/Http/Controllers/Api/V1/{AuthController,EnumController,DashboardController,MaterialController,MaterialCategoryController,WarehouseController,SupplierController,UserController,RoleController,OperationLogController}.php`、`app/Services/{AuthService,MaterialService,QrLabelService,UserService}.php`、`Requests/{Auth,Material,Warehouse,Supplier,System}/*`、`Resources/{User,Role,Material,MaterialCategory,Warehouse,Supplier,OperationLog,Dashboard,Auth}*.php`、`tests/Feature/{Auth,Material,Warehouse,System}/*` |
| **C 项目/BOM/采购组** | 项目 + BOM 版本 + 采购到货/直发 + 扫码 + 消耗报表 | `app/Http/Controllers/Api/V1/{ProjectController,BomVersionController,PurchaseOrderController,ScanController,ReportController}.php`、`app/Services/{ProjectService,BomService,PurchaseService,ScanService,ConsumptionService}.php`、`Requests/{Project,Bom,Purchase}/*`、`Resources/{Project,BomVersion,BomItem,PurchaseOrder,Scan,Consumption}*.php`、`tests/Feature/{Project,Bom,Purchase,Scan,Report}/*` |

**共享文件（主控维护，禁止修改）**：`routes/*.php`、`database/migrations/*`、`app/Models/*`、`app/Enums/*`、`app/Support/*`、`app/Jobs/*`、`app/Services/InventoryService.php`、`app/Http/Requests/BaseApiRequest.php`、`app/Http/Middleware/*`、`app/Exceptions/*`、`config/*`、`database/seeders/*`、`database/factories/*`、`tests/Concerns/*`、`docs/*`、composer.json、.env*。发现共享文件有问题 → **在报告里提出，不要自己改**。

### 7.2 跨模块调用契约

- **库存变动只准调 `App\Services\InventoryService`**（increase / decrease / adjust / recordScrap / recordDirectOut / availableQty / onHandQty / assertSufficient / findRow）。禁止任何模块直接写 `inventory` 表。
- 消耗统计只准 dispatch `App\Jobs\UpdateProjectConsumption`（增量）与 `App\Jobs\RecalculateProjectPlanned`（BOM 发布后重算计划量），必须 `->afterCommit()` 或在事务提交后 dispatch。
- 采购到货（C 组）需要生成入库单时，调用 A 组契约方法：
  `InboundOrderService::createFromPurchase(PurchaseOrder $po, array $lines, int $warehouseId, User $user): InboundOrder`
  —— `$lines` 为 `[['material_id'=>int,'qty'=>string,'unit_price'=>?string,'remark'=>?string], ...]`；方法内在一个事务里创建 `type=PURCHASE`、`status=CONFIRMED`、`purchase_order_id` 关联的入库单并调用 `InventoryService::increase()` 写库存与流水；返回已确认单据。**C 组按此签名编码即可，不要自己实现入库逻辑。**
- Resource 里需要物料/仓库/项目信息时，**直接 map 关系的少量字段**（如 `code/name/spec/unit`），不要引用其他组的 Resource 类。
- 单据确认类接口必须在 `DB::transaction` 内完成：状态流转 + 库存双写 + 汇总 Job dispatch（事务内 dispatch 用 `afterCommit`）。事务内禁止 PDF/HTTP/队列同步阻塞等慢操作。
- 状态非法、库存不足、超量退库等一律 `throw new BusinessException(msg, 40900)`；数据权限用 `$user->assertCanAccessWarehouse($warehouseId)`（40301）。

### 7.3 业务规则要点（实现时必须落地）

- 领料：`apply_qty ≤ 剩余可领 = BOM 需求 − 已领 + 已退`；超出则 `outbound_order_item.exceed=1`，审批时若存在 exceed 行且未传 `allow_exceed=true` → 40900。确认时 `actual_qty` 默认取 `apply_qty`，逐行 `InventoryService::decrease(biz_type=OUT, biz_no=order_no, project_id, bom_version_id)`。确认后不可改，只能退库冲正。
- 退库：确认时按物料校验「项目累计退库 ≤ 项目累计出库」（含历史，走 `inventory_txn` 或汇总表），良品 `increase(biz_type=RETURN, related_txn_id=原 OUT 流水)`，报废 `recordScrap(biz_type=SCRAP)` 不动库存。`related_txn_id` 取原领料单该物料的 OUT 流水（无关联单据时取该项目该物料最近一条 OUT）。
- BOM：EFFECTIVE 只读；改 = 复制成 `version_no+1` 的 DRAFT；发布时同项目同专业原 EFFECTIVE → OBSOLETE，写 `effective_at`，dispatch 计划量重算；已发生领料的 BOM 行不可物理删除（改 `status=0` 或改数量，且必须填 `change_reason`）；`GET /bom/versions/{a}/diff/{b}` 返回 added/removed/changed（数量变化带 before/after）。
- 直发：`purchase receive mode=DIRECT` → `InventoryService::recordDirectOut()`（warehouse_id 传 null）+ `UpdateProjectConsumption(direct)`，不影响库存但计入项目总消耗。
- 消耗口径：净消耗 = 累计 OUT − 累计 RETURN；项目总消耗 = 净消耗 + direct_qty；差异 = 实际 − 计划（planned_qty）。报表只读 `project_material_summary`，禁止实时 SUM(inventory_txn)。
- 对账命令 `php artisan inventory:reconcile`：按 `InventoryService::AFFECTING_BIZ_TYPES` 汇总流水与 `inventory.qty` 比对，输出不一致清单，支持 `--fix` 与 `--warehouse=`，退出码非 0 表示有差异。
- 审批：一期单级，`outbound.approve` 仅 admin 持有（默认矩阵）。

### 7.4 测试与并发

- 每组只跑自己的测试，且**必须用独立测试库**，避免并行冲突：
  - A 组：`$env:DB_DATABASE='lns_erp_test_a'; php artisan test --filter=<YourTest>`
  - B 组：`lns_erp_test_b`；C 组：`lns_erp_test_c`
  （PHPUnit 的 `<env>` 不覆盖已存在的系统环境变量，故 shell 里设置即可生效；三个库已建好）
- 用 `tests/Concerns/ApiTestHelpers`（`actingAsRole()`、`apiPost()`、`assertOkData()`、`assertBusinessCode()`）；测试类继承 `Tests\TestCase` 并 `use RefreshDatabase, ApiTestHelpers`。
- 必须覆盖：库存并发扣减只成功一单（两个连接 + `innodb_lock_wait_timeout=1` 或直接顺序断言 + 行锁验证）、退库超量被拒、跨仓库越权 40301、BOM EFFECTIVE 不可编辑/发布后旧版 OBSOLETE、扫码页未登录可见、单据状态机非法流转 40900。
- 输出截断：`php artisan test --filter=X 2>&1 | Select-Object -Last 30`。

```bash
# 后端（erp_service）
composer install && php artisan key:generate
php artisan migrate --seed            # 建库并灌入角色/权限/演示数据
php artisan serve                     # http://localhost:8000
php artisan test                      # Feature 测试（使用 lns_erp_test）
php artisan inventory:reconcile       # 库存与流水对账脚本
php artisan l5-swagger:generate       # 生成 OpenAPI 文档 → /api-docs

# 前端（erp_web，独立项目）
cd ../erp_web
npm install
npm run dev                           # http://127.0.0.1:5173（已配置 /api 代理到 8000）
npm run build                         # 生产构建 → dist/
```
