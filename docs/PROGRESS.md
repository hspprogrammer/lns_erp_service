# 开发进度快照（供接续/压缩上下文使用）

## 2026-12-01 上午（工作区改 D:\code\LNS\ERP · 装 pcov/xdebug · 修前端 404）

- **工作区**：已切到 `D:\code\LNS\ERP`（含 `erp_service` + `erp_web`）。
- **覆盖率工具**：启用 **pcov 1.0.12**（php.ini 已追加，备份 `php.ini.bak-20261201`）；**xdebug 3.5.3** DLL 已放入 `ext/` 但保持注释（与 pcov 冲突，需要断点调试时把两者互换）。
- **覆盖率实测**：总行覆盖 **90.89%（5250/5776）**；`InventoryService 96.97%`、`EnsureWarehouseAccess 100%`、`AuthService/AuthController/UserController/RoleController 100%`、`UserService 98.95%`、`Permission 97.75%` → 满足「核心 ≥70%、库存扣减与权限 ≥90%」。
- **🔴 阻断级线上 bug 已修**：`GET /api/v1/roles` 必然 500（前端角色页白屏）。根因：`config/auth.php` 未声明 `sanctum` guard 的 `provider` → `auth:sanctum` 认证成功后运行时默认 guard 变成 `sanctum` → spatie `Role::users()` 走 `getModelForGuard('sanctum')` 拿到 null → `withCount('users')` 抛 `Class name must be a valid object or a string`。
  修复：① `config/auth.php` 显式声明 `sanctum => {driver:sanctum, provider:users}`；② `User::$guard_name = 'web'`；③ `App\Enums\Permission::GUARD = 'web'`（`RolePermissionSeeder` 使用它，避免角色 guard 漂移）。已复现验证：roles code=0 / 6 角色 / `user_count` 正常，新建角色 DB `guard_name='web'`。
- **🟡 安全缺口已修**：停用账号的已签发 Token 原本仍可用（`auth:sanctum` 不复查 `users.status`）。新增 `user.active` 中间件（停用/软删 → 40100 并吊销 Token）挂登录路由组；`UserService::update()` 在 status→0 时 `tokens()->delete()`。`AuthFlowTest` 旧断言已按新行为改为 40100，并补 `test_disable_via_user_api_revokes_tokens`。
- **前端未登录直达 404 已修**（`erp_web`）：`/` 去掉静态 `redirect:'/dashboard'`，改由 `router/guard.ts::resolveHomePath()` 按权限算首页；`/404` 去掉 `meta.public` → 未登录访问任意地址一律跳 `/login`。`type-check` 0 错误、`build` ✓ 9.58s。
- **CI 已修**（前端拆走导致原 `npm ci` 必挂）：`erp_service/.github/workflows/{tests,lint}.yml` 改为纯后端（MySQL service + pcov + 对账 smoke / `pint --test`）；新增 `erp_web/.github/workflows/ci.yml`（eslint + type-check + build + 产物上传）。
- 运行中服务冒烟：`/roles`、`/auth/me`（53 权限）与 material-categories / suppliers / warehouses / materials / projects / inventory / reports / operation-logs / dashboard / enums 全部 code=0。
- **进行中**：`cov-tests-2` 补 0% 覆盖模块（物料分类、供应商、仓库管理、异常渲染与认证错误码）。

## 2026-12-01 上午第二批（cov-tests-2 交付后，主控修掉它报的 4 个缺陷）

`cov-tests-2` 新增 4 个测试文件（39 测试 / 426 断言），把此前 **0% 覆盖**的物料分类、供应商、仓库管理、异常渲染补齐。它同时报出 5 个缺陷，已修 4 个：

1. **物料分类 PUT 静默改层级**（中）：`UpdateCategoryRequest::prepareForValidation` 无条件把缺省的 `parent_id`/`sort` 补 0 → 只传 `name` 的 PUT 会把子分类提升为顶级并清零排序。
   → 改为只回填**实际提交**的字段，规则加 `sometimes`；补测试 `test_update_with_name_only_keeps_parent_and_sort`。
2. **同级可重名**（中）：`material_category` 无 `(parent_id,name)` 唯一约束也无校验 → Store/Update 两个 Request 均加同级重名校验（软删行不占用；不同级同名仍允许），补/改 3 条断言。
3. **仓库不存在被误报越权**（中）：`WarehouseController::accessibleOrFail` 先 `assertCanAccessWarehouse` 后 `findOrFail`，导致不存在的 id 一律 40301、`findOrFail` 分支永不可达 → 调整为**先查存在（40400）再判数据权限（40301）**；show/update/destroy 三处共用该私有方法。
4. **401/403 直出框架英文**（低）：`Unauthenticated.` 与 spatie 的 `User does not have the right permissions…` 会被前端 `ElMessage` 显示成英文 → `ApiExceptionHandler` 对 `AuthenticationException` / `AuthorizationException` / spatie `UnauthorizedException` 统一用 `ErrorCode` 的中文默认文案。
5. **未修（需业务确认）**：供应商/物料软删后 `code` 仍被唯一索引占用，不允许复用编码 → 记入 CONVENTIONS §3 遗留项（第 7 项）。

回归：**305 tests / 3427 assertions 全绿**；行覆盖率 **93.67%（5434/5801）**（此前 87.32% → 90.89% → 93.67%）；
关键模块：InventoryService 96.97%、EnsureWarehouseAccess 100%、Auth/User/Role/MaterialCategory/Supplier/Warehouse Controller 100%、Permission 97.75%；
`pint --test` PASS 258 files；`inventory:reconcile` exit 0。
唯一仍偏低的是 `ApiExceptionHandler` 44%（剩余分支需故障注入 QueryException / 通用 HttpException，属防御代码，已注明）。

**四项修复均已在线上服务（127.0.0.1:8000）实测**：只传 name 的 PUT 保持 `parent_id=14/sort=7`；同级重名 `422/40001 同级下已存在同名分类`；不存在的仓库/物料 `404/40400 资源不存在`（原 40301）；无 Token `40100 未登录或登录已失效`、越权接口 `40300 无权限执行该操作`（原英文直出）。
- **仍未做**：两个项目都未 `git init`（分支模型/Conventional Commits 无从落地）；缺 `.env.staging` / `.env.production` 模板；《开发要求》10.3 六项遗留问题待业务方书面确认（默认决策见 CONVENTIONS §3，开关在 `config/wms.php`）。

---

> **2026-11-30 22:00 定时任务已触发，夜间恢复开发。** 用户新增两条要求：
> ⑦ 新增 `project_manager`（项目经理）角色：项目由 PM 创建/管理、看项目消耗、审批领料（`outbound.approve` 授予 PM+admin）；电气/机械设计**不再**持有 `project.create/update/delete`，只维护本专业 BOM、提领料申请。→ **已落地**：`app/Enums/Permission.php`（ROLE_PROJECT_MANAGER + 矩阵 + designPermissions 收窄）、`User::ROLE_PROJECT_MANAGER`、DemoDataSeeder 新增 `pm01/password` 且两个演示项目 owner 改为 pm01、CONVENTIONS/README 已同步、前端 `RoleCode` 类型已补。重跑 `migrate:fresh --seed` + 全量测试 **148 passed** 不变。
> ⑧ 子代理并发上限 **3**。
>
> 夜间已完成：
> - `test-integration`：采购到货真入库/直发真链路 + PM 权限矩阵，5 tests / 111 assertions（后端测试总数 153）；PM 审批需仓库数据权限 → pm01 已绑定全部仓库（文档 3.2 口径，不放松校验）。
> - erp_web：lint 0 问题、type-check 0 错误、build ✓。
> - **覆盖率**：本机 PHP 无 xdebug/pcov，无法统计（环境限制，需装 pecl 扩展后 `php artisan test --coverage`）。
> - `api-docs`：**92/92 路由 OpenAPI 注解**（PHP8 属性风格，l5-swagger 12 不解析 docblock——已全部转换）、`app/OpenApi/Responses.php` 集中错误响应、`l5-swagger:generate` 成功、`/api/documentation` 200。
> - `integration-e2e`：**13 步真服务联调全通**（登录→打码 PDF→PM建项目/设计40300→BOM v1/v2/diff→入库→领料(bom-lines→submit→PM审批→仓库确认→流水连续)→扫码(匿名/登录)→退库(related_txn_id)→消耗(variance=-5.5 精确)→CSV BOM→看板→Swagger→vite代理→越权40300/40301）；后端零改动，前端修 2 文件（批量打码 `quantity`→`copies` 契约对齐）；开发库已 `migrate:fresh --seed` 还原。
> - **最终回归**：`php artisan test` → **153 passed (1377 assertions)**；`pint --test` → 245 files PASS；`inventory:reconcile` → 一致无差异；erp_web `npm run build` → ✓ 9.98s。
>
> **一期开发范围至此全部完成。** 运维注意：QUEUE_CONNECTION=database，生产必须跑 `queue:work`（BOM 计划量与消耗汇总靠队列落库）。
>
> 前一阶段状态：后端三组交付，前端两批页面完成。
> 需求原文 `开发要求.md`（勿全文读取），落地约定与分工契约 `docs/CONVENTIONS.md`。

## 项目结构（已按用户要求前后端分离）

- `D:\code\LNS\ERP\erp_service`：Laravel 13 **纯 API** 后端（本工作区）
- `D:\code\LNS\ERP\erp_web`：Vue3 + TS + Vite + Element Plus + Pinia + Router + Axios **独立 SPA**（源码 `src/`，vite proxy `/api`→`http://localhost:8000`）

## 环境事实（已验证）

- PHP 8.4.17、Composer 2.8.12、Node 22.23.4、MySQL 8.0.31（`root/Aa123456`）；**本机无 Redis** → `.env` 用 database 驱动（cache/queue/session）。
- 库：`lns_erp`（开发，已 migrate+seed 成功）、`lns_erp_test`（phpunit.xml 默认）、`lns_erp_test_a/b/c`（三组后端代理各自并行测试用）。
- Composer 镜像：全局阿里云**元数据过期**（装不了 L13）→ 项目级 `repositories.packagist = https://mirrors.tencent.com/composer/`（写在 composer.json，勿删）。npm 镜像 huaweicloud 可用。
- DSH 沙箱：工作区目录属 Administrators、当前用户无 WRITE_DAC，`workspace-write` 无法授权 → 本会话为 `danger-full-access`。新会话若报 `windows-acl workspace grant failed`，需用户切完全权限，或管理员执行 `icacls "D:\code\LNS\ERP\erp_service" /grant "hsp_xiaoxin\hsppr":(OI)(CI)F /T`。

## 已完成并验证

1. 依赖：laravel/framework **13.44.1**、sanctum 4.5、spatie/laravel-permission 8.5.1、simple-qrcode 4.2、dompdf 3.1、flysystem-aws-s3-v3、l5-swagger 12.0.1；erp_web 侧 element-plus/pinia/vue-router/axios/echarts/dayjs。
2. 移除 Laravel 12 Inertia/Fortify/Tailwind/shadcn 脚手架；后端不再有前端构建产物。
3. 迁移 13 张业务表 + users 改造 + spatie/sanctum 表；`php artisan migrate:fresh --seed --force` **全绿**（RolePermissionSeeder + DemoDataSeeder 幂等，含期初库存与 PURCHASE_IN 流水，满足对账口径）。
4. 基础设施：`ErrorCode`、`ApiResponse`、`BusinessException`、`ApiExceptionHandler`、`EnsureJsonResponse`、`EnsureWarehouseAccess`（数据权限 40301）、`RecordOperationLog`（审计）、`BaseApiRequest`、`InventoryService`（事务+行锁+双写）、`UpdateProjectConsumption`/`RecalculateProjectPlanned`（afterCommit）、`Qty`/`ShortCode`/`OrderNoGenerator`、`config/wms.php`（含 6 项遗留决策开关）、`config/cors.php`、`app/OpenApi/OpenApiSpec.php`（Swagger 全局声明，UI 在 `/api/documentation`）。
5. 领域层：12 个枚举 + `Permission`（53 权限码/角色矩阵）、20 个 Model、9 个 Factory、3 个 Seeder。
6. 接口契约：`routes/api.php` 全模块路由 + 权限中间件 + 数据权限中间件已挂好。
7. erp_web 脚手架：main.ts/App.vue/router(动态挂载+守卫)/stores(auth,app,dict)/utils(request 拦截器、download、format)/directives(v-permission,v-role)/layouts/components(TableToolbar、Pagination、DictTag、WarehouseSelect、ConfirmButton、PageContainer、EmptyPlaceholder)/19 个 api 模块/登录页/首页/扫码页/404；`type-check` 与 `build` 均 0 错误。

## 进行中（3 个子代理并行）

- `be-orders`（A 组）：**已完成**。库存/流水/低库存/调整/对账命令 + 入库 + 领料出库 + 退库；4 Service / 4 Controller / 17 Request / 9 Resource / 1 Command / 8 测试类；**51 tests passed (505 assertions)**；`inventory:reconcile` 在演示数据上 exit 0 无差异。
- `be-master`（B 组）：**已完成**。认证/枚举字典/首页待办/物料·分类·仓库·供应商/二维码 PNG+PDF 标签/用户·角色·权限/操作日志；10 Controller / 4 Service / 7 Resource / 24 Request / 9 测试类；**51 tests passed (367 assertions)**。新增路由已由主控注册：`GET /warehouses/options`（permission:user.update，全量启用仓库）与 `GET /users/options`（permission:project.view|user.view，负责人下拉），均排在 `{id}` 之前，当前共 **92 条 API 路由**。
  - 注：本机 PHP 无 imagick → 二维码 PNG 用 bacon 矩阵 + gd 栅格化（有 imagick 时自动走 simple-qrcode）；PDF 中文用 storage/fonts 的 simhei 副本。
  - ⚠️ 已知隐患（已通知 C 组）：`auth:sanctum` 上下文中 spatie 的字符串式 `findByName/syncPermissions/assignRole` 可能按 sanctum guard 解析而报 RoleDoesNotExist，**统一传模型或显式 'web' guard**。
- `be-project`（C 组）：项目 + BOM 版本化(草稿/发布/diff) + 采购到货与直发 + 扫码接口 + 消耗报表与 CSV 导出 + 测试。已追加要求：`/scan/{shortCode}` 返回 `{material,inventories,txns,actions(权限码原样),logged_in}`。
- `fe-biz-pages`：erp_web 第二批页面——入库单、领料出库（申请/BOM 需求-已领-可领/审批/确认）、退库单、项目（详情/BOM 版本/消耗统计）、BOM 编辑器与版本对比（绿/红/黄）、采购到货（含直发）、用户/角色/日志。

## 已完成（前端第一批，fe-master-pages）

- 路由已按模块拆分：`src/router/modules/{dashboard,material,warehouse,inventory,inbound,outbound,returnOrder,project,bom,purchase,system}.ts`，`routes.ts` 只做聚合；新代理只改自己的 module。
- 页面：物料（列表/分类树/新建编辑/二维码/批量打码弹窗/打印页）、仓库、供应商、库存（列表/低库存页签/流水抽屉/库存调整）、首页（待办卡片+低库存TOP+7天趋势+我的项目）、扫码落地页（响应式、公开、actions 驱动按钮）。
- 复用组件：`MaterialSelect`（远程搜物料）、`TxnDrawer`、`utils/tree.ts`；列表页标准写法见 `views/inventory/index.vue`。
- `type-check` / `build` 0 错误。

分工与跨模块契约、测试库分配见 `docs/CONVENTIONS.md` §7（**新代理必须先读**）。

## 暂停时的最终状态（2026-11-30 10:22）

| 项 | 结果 |
|---|---|
| 后端 API 路由 | **92 条**（`/api/v1`），全部可解析 |
| 后端测试 | **148 passed / 1266 assertions**（lns_erp_test，MySQL） |
| 库存对账 | `php artisan inventory:reconcile` → exit 0，无差异 |
| 代码风格 | `vendor/bin/pint --test` → **PASS，242 files** |
| 前端 | `type-check` 0 错误、`build` 成功（dist/） |
| 数据库 | `lns_erp` migrate + seed 成功；`lns_erp_test/test_a/test_b/test_c` 独立测试库 |

**后端三组交付物**

- A 组 `be-orders`：库存/流水/低库存/调整/对账命令 + 入库 + 领料出库 + 退库；51 tests。
- B 组 `be-master`：认证/枚举/首页待办/物料·分类·仓库·供应商/二维码 PNG+PDF 标签/用户·角色·权限/操作日志；51 tests。
- C 组 `be-project`：项目/BOM 版本化(草稿-发布-diff)/采购到货与直发/扫码/消耗报表+CSV；61 tests。
- 规模：19 Controller / 14 Service / 53 Request / 25 Resource / 21 Model / 27 测试类。

## 暂停时待办（恢复开发后按序执行）

1. **前端联调**：起 `php artisan serve` + `npm run dev`，跑通「物料建档 → 打码 → 建 BOM → 领料出库 → 扫码追溯 → 退库 → 消耗统计」全链路；按 C 组提示补一条 **WAREHOUSE 模式到货 → 真入库落库** 的集成断言（C 组当前用 Mock 断言传参）。
2. **OpenAPI 注解补全**：各控制器方法级 `@OA\*` 注解（全局 Info/SecurityScheme/Tag 已在 `app/OpenApi/OpenApiSpec.php`），然后 `php artisan l5-swagger:generate` 验证 `/api/documentation`。
3. **覆盖率**：核心业务 ≥ 70%，库存扣减与权限模块 ≥ 90%（当前未接入覆盖率统计）。
4. 前端 `npm run lint` 清理；后端已通过 Pint。
5. 业务方确认《开发要求》10.3 的 6 项遗留问题，若与默认决策不同，改 `config/wms.php` 的 `features` 段并按需调整服务层。
6. 生产化：队列 Supervisor、`schedule:run`、nginx 反代（见 `README.md` §10）、`/api/documentation` 访问限制。

## 已知注意点

- `project_material_summary.net_consumed` 是 MySQL STORED 生成列，**禁止写入**。
- 表名单数，Model 必须显式 `$table`；数量/金额一律字符串流转，比较走 `App\Support\Qty`。
- `inventory_txn.warehouse_id` 可空（直发 DIRECT_OUT 传 null）。
- 对账口径：`InventoryService::AFFECTING_BIZ_TYPES`（排除 DIRECT_OUT/SCRAP）。
- 一期单级审批，`outbound.approve` 默认只有 admin 持有。
- 权限 guard 用默认 `web`（Sanctum token 下 spatie 取 `auth.defaults.guard`）。
- 单号前缀：IN 入库 / RN 退库入库 / OB 领料出库 / RT 退库 / PO 采购（`config/wms.php`）。

## 常用命令

```powershell
# 后端
php artisan migrate:fresh --seed --force
php artisan serve                                   # http://localhost:8000
$env:DB_DATABASE='lns_erp_test_a'; php artisan test --filter=Xxx
php artisan inventory:reconcile                     # 对账（A 组交付）
php artisan l5-swagger:generate                     # → /api/documentation
# 前端（erp_web）
cd D:\code\LNS\ERP\erp_web; npm run dev             # http://127.0.0.1:5173
npm run type-check; npm run build
```
