# LNS 仓管系统 · 后端服务（erp_service）

面向研发/制造型团队的内部仓储管理系统后端，提供多仓库物料管理、项目 BOM 领料、退库与消耗统计，以及二维码扫码能力。

- **技术栈**：Laravel 13 · PHP 8.3+ · MySQL 8.0（utf8mb4）· Redis（可选）· Sanctum · spatie/laravel-permission
- **形态**：纯 API（`/api/v1`），无服务端渲染页面
- **前端**：独立项目 [`../erp_web`](../erp_web)（Vue 3 + TypeScript + Element Plus）

## 1. 环境要求

| 组件 | 版本 | 说明 |
|---|---|---|
| PHP | ≥ 8.3（实测 8.4） | 扩展：pdo_mysql、mbstring、openssl、gd、zip、bcmath、fileinfo、redis（可选） |
| Composer | 2.x | |
| MySQL | 8.0+ | 需支持 `STORED` 生成列、`ENUM` |
| Redis | 5+ | **可选**：未部署时 `CACHE_STORE`/`QUEUE_CONNECTION`/`SESSION_DRIVER` 用 `database` |

## 2. 安装

```bash
composer install
cp .env.example .env
php artisan key:generate

# 配置 .env：DB_HOST / DB_PORT / DB_DATABASE / DB_USERNAME / DB_PASSWORD
mysql -uroot -p -e "CREATE DATABASE lns_erp CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"

php artisan migrate --seed        # 建表 + 角色权限 + 演示数据
php artisan storage:link          # 如需本地存储附件
php artisan serve                 # http://localhost:8000
```

### Composer 镜像说明

项目在 `composer.json` 中固定了 `repositories.packagist = https://mirrors.tencent.com/composer/`。
国内阿里云镜像的包元数据存在滞后（曾无法解析 Laravel 13），如无网络问题可删除该段改用官方源。

### Redis（可选）

部署 Redis 后把 `.env` 改为：

```dotenv
CACHE_STORE=redis
QUEUE_CONNECTION=redis
SESSION_DRIVER=redis
```

代码不依赖具体驱动，切换无需改业务代码。

## 3. 默认账号

`php artisan db:seed` 会创建以下演示账号，密码统一 `password`：

| 账号 | 角色 | 数据权限 |
|---|---|---|
| `admin` | 系统管理员 | 全部仓库 |
| `pm01` | 项目经理 | 全部仓库（审批/查看单据也受数据权限约束，PM 账号需绑定仓库） |
| `wh01` | 仓库管理员 | 原料仓 / 半成品仓 / 成品仓 |
| `elec01` | 电气设计 | 原料仓 / 半成品仓 |
| `mech01` | 机械设计 | 原料仓 / 半成品仓 |
| `pur01` | 采购 | 原料仓 |

> 生产环境请立即修改密码或删除演示账号（`DemoDataSeeder` 可单独不执行）。

## 4. 接口约定

- 前缀 `/api/v1`，认证 `Authorization: Bearer {token}`（Sanctum，Token 存 `personal_access_tokens`，可吊销）
- 统一响应：`{ "code": 0, "msg": "ok", "data": {} }`
- 分页响应：`{ "code": 0, "data": { "list": [], "total": 0, "page": 1, "size": 20 } }`
- 数量 `DECIMAL(14,3)`、金额 `DECIMAL(14,2)`，**均以字符串传输**
- 时间 ISO 8601（`2026-01-01T10:00:00+08:00`）

| code | 含义 |
|---|---|
| 0 | 成功 |
| 40001 | 参数校验失败 |
| 40100 | 未登录 / Token 失效 |
| 40300 | 无权限（功能权限） |
| 40301 | 数据权限不足（仓库越权） |
| 40400 | 资源不存在 |
| 40900 | 业务冲突（库存不足、状态非法、超量退库…） |
| 42900 | 请求过于频繁 |
| 50000 | 服务器错误 |

**接口文档（OpenAPI）**：`php artisan l5-swagger:generate` 后访问 `/api/documentation`，JSON 在 `/docs/api-docs.json`。
生产环境建议在 `config/l5-swagger.php` 的 `routes.middleware.api` 加上 `auth:sanctum`。

## 5. 权限模型

**功能权限**（spatie/laravel-permission，粒度到按钮）+ **数据权限**（`warehouse_user` 表）双保险。

- 角色：`admin` / `project_manager` / `warehouse` / `elec_design` / `mech_design` / `purchase`（见 `app/Enums/Permission.php` 的矩阵；项目由项目经理管理，设计角色只维护 BOM 与提领料申请）
- 数据权限唯一入口：`User::accessibleWarehouseIds()`；路由层 `warehouse.access` 中间件 + Service 层二次校验，禁止在 Controller 手写 `whereIn`
- 审计：关键写操作路由挂 `operation.log:<biz_type>`，落 `operation_log` 表

## 6. 库存铁律

> **`inventory_txn` 是唯一真相来源，`inventory` 只是冗余汇总，任何变动必须双写。**

- 所有库存变动只能走 `App\Services\InventoryService`（`increase` / `decrease` / `adjust` / `recordScrap` / `recordDirectOut`），禁止直接写 `inventory` 表
- `lockForUpdate()` 必须在事务内；事务内禁止文件、HTTP、消息等慢操作
- 退库 `change_qty` 为正，`related_txn_id` 指向原出库流水
- `DIRECT_OUT`（采购直发）与 `SCRAP`（报废）只写流水、不动 `inventory`
- 对账：`php artisan inventory:reconcile [--warehouse=] [--fix]`，有差异退出码非 0

## 7. BOM 版本规则

- **不要原地改 BOM**：修改 = 复制当前 `EFFECTIVE` → `version_no+1` 的 `DRAFT` → 编辑 → 发布
- 发布后同项目同专业的原 `EFFECTIVE` 置 `OBSOLETE`；`EFFECTIVE` 版本只读
- 已发生领料的 BOM 行不允许物理删除，只能改数量或标记取消，且必须填 `change_reason`
- 出库单冗余存 `bom_version_id`，历史领料可定位到具体版本
- 一个项目按专业（`ELEC` / `MECH`）拆分 BOM，消耗统计合并

## 8. 消耗统计口径

```
净消耗     = 累计 OUT 出库 − 累计 RETURN 退库（仅 warehouse 领用）
项目总消耗 = 净消耗 + direct_qty（采购直发）
差异       = 实际消耗 − 计划消耗（当前 EFFECTIVE BOM 需求）
```

报表**只读** `project_material_summary`（增量维护，异步更新），禁止实时 `SUM(inventory_txn)`。

## 9. 测试

```bash
php artisan test                                   # 全部（使用 lns_erp_test）
php artisan test --filter=OutboundOrder            # 单个
$env:DB_DATABASE='lns_erp_test'; php artisan test  # PowerShell 指定库
```

测试用独立 MySQL 库（`phpunit.xml`），保证 `ENUM`、生成列、行锁行为与生产一致。
覆盖重点：库存并发扣减只成功一单、退库超量被拒、跨仓库越权 40301、BOM 版本规则、扫码页公开可读。

## 10. 部署要点

```nginx
server {
    listen 80;
    server_name erp.example.com;
    root /var/www/erp_web/dist;          # 前端项目产物
    index index.html;

    location / { try_files $uri $uri/ /index.html; }   # SPA history 路由

    location /api/ {
        proxy_pass http://127.0.0.1:8000;
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
    }

    location /docs/  { proxy_pass http://127.0.0.1:8000; }   # 可选：仅内网开放
    location /storage/ { proxy_pass http://127.0.0.1:8000; }
}
```

- 生产 `.env`：`APP_ENV=production`、`APP_DEBUG=false`、`APP_URL=https://erp.example.com`、`FRONTEND_URL=https://erp.example.com`
- 队列：`php artisan queue:work --tries=3` 由 Supervisor 守护；BOM 发布与消耗汇总依赖队列
- 定时任务：`* * * * * cd /var/www/erp_service && php artisan schedule:run >> /dev/null 2>&1`
- 前端与后端不同域时：配置 `CORS_ALLOWED_ORIGINS`，并把 `WMS_QR_BASE_URL` 指向前端域名（二维码落地页 `/s/{shortCode}` 由前端承载）

## 11. 目录结构

```
app/
├── Console/Commands/     # inventory:reconcile 等
├── Enums/                # 业务枚举 + 错误码 + 权限矩阵
├── Exceptions/           # BusinessException / 统一异常渲染
├── Http/
│   ├── Controllers/Api/V1/   # 薄控制器
│   ├── Middleware/           # 数据权限、审计、JSON 协商
│   ├── Requests/             # 表单校验
│   └── Resources/            # 出参
├── Jobs/                 # 消耗汇总、BOM 计划量重算（afterCommit）
├── Models/               # 单数表名，显式 $table
├── OpenApi/              # Swagger 全局声明
├── Services/             # 业务与事务（InventoryService 是库存唯一入口）
└── Support/              # ApiResponse / Qty / ShortCode / OrderNoGenerator
docs/
├── CONVENTIONS.md        # 开发约定、遗留项决策、模块分工
└── PROGRESS.md           # 开发进度快照
```

## 12. 需业务方确认的遗留项（当前默认实现）

见 [`docs/CONVENTIONS.md` §3](docs/CONVENTIONS.md)。六项默认决策：仅数量管理、单级审批、退库不强制关联原领料单、一期不启用库位、允许采购直发、BOM 按专业拆分。开关集中在 `config/wms.php` 的 `features` 段。