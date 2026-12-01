<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * 功能权限码字典（docs/CONVENTIONS.md 4.1，《开发要求》3.1 / 3.2）。
 *
 * 说明：
 *  - 这里是**权限码的唯一真相**，路由中间件 permission:xxx、前端 v-permission、
 *    RolePermissionSeeder 全部以本类为准，禁止在业务代码里写字符串字面量；
 *  - 权限粒度到按钮（如 outbound.confirm、bom.publish）；
 *  - 数据权限（能操作哪些仓库）不在这里，走 warehouse_user + User::accessibleWarehouseIds()；
 *  - 本类是常量容器而非 backed enum：spatie 需要字符串数组，且权限码会随模块增加，
 *    用常量 + GROUPS 分组比 enum 更适合做「分组树 + 角色矩阵」。
 *
 * 角色中文名见 ROLE_LABELS（spatie 的 roles 表只有 name 字段，中文名不落库，
 * 由 GET /api/v1/roles 通过本类返回给前端展示）。
 */
final class Permission
{
    /**
     * spatie 角色/权限统一使用的 guard（与 App\Models\User::$guard_name 一致）。
     *
     * 不跟随 config('auth.defaults.guard')：Sanctum 认证后运行时默认 guard 会变成 sanctum。
     */
    public const GUARD = 'web';

    // ---------- 物料 / 分类（《开发要求》7.2 物料模块、6.2 标签打印） ----------
    public const MATERIAL_VIEW = 'material.view';

    public const MATERIAL_CREATE = 'material.create';

    public const MATERIAL_UPDATE = 'material.update';

    public const MATERIAL_DELETE = 'material.delete';

    public const MATERIAL_QRCODE = 'material.qrcode';

    public const CATEGORY_CREATE = 'category.create';

    public const CATEGORY_UPDATE = 'category.update';

    public const CATEGORY_DELETE = 'category.delete';

    // ---------- 仓库 ----------
    public const WAREHOUSE_VIEW = 'warehouse.view';

    public const WAREHOUSE_CREATE = 'warehouse.create';

    public const WAREHOUSE_UPDATE = 'warehouse.update';

    public const WAREHOUSE_DELETE = 'warehouse.delete';

    // ---------- 供应商 ----------
    public const SUPPLIER_VIEW = 'supplier.view';

    public const SUPPLIER_CREATE = 'supplier.create';

    public const SUPPLIER_UPDATE = 'supplier.update';

    public const SUPPLIER_DELETE = 'supplier.delete';

    // ---------- 库存（4.2） ----------
    public const INVENTORY_VIEW = 'inventory.view';

    public const INVENTORY_ADJUST = 'inventory.adjust';

    // ---------- 入库单（4.4 / 5.4） ----------
    public const INBOUND_VIEW = 'inbound.view';

    public const INBOUND_CREATE = 'inbound.create';

    public const INBOUND_CONFIRM = 'inbound.confirm';

    public const INBOUND_CANCEL = 'inbound.cancel';

    // ---------- 领料出库单（5.1，单级审批） ----------
    public const OUTBOUND_VIEW = 'outbound.view';

    public const OUTBOUND_CREATE = 'outbound.create';

    public const OUTBOUND_SUBMIT = 'outbound.submit';

    public const OUTBOUND_APPROVE = 'outbound.approve';

    public const OUTBOUND_CONFIRM = 'outbound.confirm';

    public const OUTBOUND_CANCEL = 'outbound.cancel';

    // ---------- 退库单（5.2） ----------
    public const RETURN_VIEW = 'return.view';

    public const RETURN_CREATE = 'return.create';

    public const RETURN_CONFIRM = 'return.confirm';

    public const RETURN_CANCEL = 'return.cancel';

    // ---------- 项目 / BOM（4.3 / 5.3） ----------
    public const PROJECT_VIEW = 'project.view';

    public const PROJECT_CREATE = 'project.create';

    public const PROJECT_UPDATE = 'project.update';

    public const PROJECT_DELETE = 'project.delete';

    public const BOM_VIEW = 'bom.view';

    public const BOM_DRAFT = 'bom.draft';

    public const BOM_EDIT = 'bom.edit';

    public const BOM_PUBLISH = 'bom.publish';

    // ---------- 采购（一期仅到货登记） ----------
    public const PURCHASE_VIEW = 'purchase.view';

    public const PURCHASE_CREATE = 'purchase.create';

    public const PURCHASE_RECEIVE = 'purchase.receive';

    // ---------- 报表（5.5） ----------
    public const REPORT_CONSUMPTION_VIEW = 'report.consumption.view';

    // ---------- 系统管理（用户 / 角色 / 日志） ----------
    public const USER_VIEW = 'user.view';

    public const USER_CREATE = 'user.create';

    public const USER_UPDATE = 'user.update';

    public const USER_DELETE = 'user.delete';

    public const ROLE_VIEW = 'role.view';

    public const ROLE_CREATE = 'role.create';

    public const ROLE_UPDATE = 'role.update';

    public const ROLE_DELETE = 'role.delete';

    public const LOG_VIEW = 'log.view';

    /**
     * 角色 code（与 App\Models\User::ROLE_* 一致，《开发要求》3.1）。
     */
    public const ROLE_ADMIN = 'admin';

    public const ROLE_PROJECT_MANAGER = 'project_manager';

    public const ROLE_WAREHOUSE = 'warehouse';

    public const ROLE_ELEC_DESIGN = 'elec_design';

    public const ROLE_MECH_DESIGN = 'mech_design';

    public const ROLE_PURCHASE = 'purchase';

    /**
     * 角色中文名（《开发要求》3.1 角色定义表）。
     *
     * @var array<string, string>
     */
    public const ROLE_LABELS = [
        self::ROLE_ADMIN => '系统管理员',
        self::ROLE_PROJECT_MANAGER => '项目经理',
        self::ROLE_WAREHOUSE => '仓库管理员',
        self::ROLE_ELEC_DESIGN => '电气设计',
        self::ROLE_MECH_DESIGN => '机械设计',
        self::ROLE_PURCHASE => '采购',
    ];

    /**
     * 权限分组（前端角色授权页的树形数据源，GET /api/v1/permissions）。
     *
     * all() 由本结构派生，保证「权限码清单」只有一处定义。
     *
     * @var array<string, array{label: string, permissions: list<string>}>
     */
    public const GROUPS = [
        'material' => [
            'label' => '物料管理',
            'permissions' => [
                self::MATERIAL_VIEW,
                self::MATERIAL_CREATE,
                self::MATERIAL_UPDATE,
                self::MATERIAL_DELETE,
                self::MATERIAL_QRCODE,
                self::CATEGORY_CREATE,
                self::CATEGORY_UPDATE,
                self::CATEGORY_DELETE,
            ],
        ],
        'warehouse' => [
            'label' => '仓库管理',
            'permissions' => [
                self::WAREHOUSE_VIEW,
                self::WAREHOUSE_CREATE,
                self::WAREHOUSE_UPDATE,
                self::WAREHOUSE_DELETE,
            ],
        ],
        'supplier' => [
            'label' => '供应商管理',
            'permissions' => [
                self::SUPPLIER_VIEW,
                self::SUPPLIER_CREATE,
                self::SUPPLIER_UPDATE,
                self::SUPPLIER_DELETE,
            ],
        ],
        'inventory' => [
            'label' => '库存管理',
            'permissions' => [
                self::INVENTORY_VIEW,
                self::INVENTORY_ADJUST,
            ],
        ],
        'inbound' => [
            'label' => '入库管理',
            'permissions' => [
                self::INBOUND_VIEW,
                self::INBOUND_CREATE,
                self::INBOUND_CONFIRM,
                self::INBOUND_CANCEL,
            ],
        ],
        'outbound' => [
            'label' => '领料出库',
            'permissions' => [
                self::OUTBOUND_VIEW,
                self::OUTBOUND_CREATE,
                self::OUTBOUND_SUBMIT,
                self::OUTBOUND_APPROVE,
                self::OUTBOUND_CONFIRM,
                self::OUTBOUND_CANCEL,
            ],
        ],
        'return' => [
            'label' => '项目退库',
            'permissions' => [
                self::RETURN_VIEW,
                self::RETURN_CREATE,
                self::RETURN_CONFIRM,
                self::RETURN_CANCEL,
            ],
        ],
        'project' => [
            'label' => '项目管理',
            'permissions' => [
                self::PROJECT_VIEW,
                self::PROJECT_CREATE,
                self::PROJECT_UPDATE,
                self::PROJECT_DELETE,
            ],
        ],
        'bom' => [
            'label' => 'BOM 管理',
            'permissions' => [
                self::BOM_VIEW,
                self::BOM_DRAFT,
                self::BOM_EDIT,
                self::BOM_PUBLISH,
            ],
        ],
        'purchase' => [
            'label' => '采购管理',
            'permissions' => [
                self::PURCHASE_VIEW,
                self::PURCHASE_CREATE,
                self::PURCHASE_RECEIVE,
            ],
        ],
        'report' => [
            'label' => '报表',
            'permissions' => [
                self::REPORT_CONSUMPTION_VIEW,
            ],
        ],
        'system' => [
            'label' => '系统管理',
            'permissions' => [
                self::USER_VIEW,
                self::USER_CREATE,
                self::USER_UPDATE,
                self::USER_DELETE,
                self::ROLE_VIEW,
                self::ROLE_CREATE,
                self::ROLE_UPDATE,
                self::ROLE_DELETE,
                self::LOG_VIEW,
            ],
        ],
    ];

    /**
     * 私有构造：纯静态字典类。
     */
    private function __construct() {}

    /**
     * 全部权限码（去重、按分组顺序）。
     *
     * @return list<string>
     */
    public static function all(): array
    {
        $all = [];

        foreach (self::GROUPS as $group) {
            foreach ($group['permissions'] as $code) {
                $all[$code] = true;
            }
        }

        return array_keys($all);
    }

    /**
     * 分组结构（前端授权树）。
     *
     * @return list<array{group: string, label: string, permissions: list<string>}>
     */
    public static function groups(): array
    {
        $groups = [];

        foreach (self::GROUPS as $code => $group) {
            $groups[] = [
                'group' => $code,
                'label' => $group['label'],
                'permissions' => array_values($group['permissions']),
            ];
        }

        return $groups;
    }

    /**
     * 角色 => 权限码矩阵（《开发要求》3.1 角色定义）。
     *
     * admin 拥有全部权限；其余四个角色按"核心权限"分配，未列出的模块默认不可见
     * （前端路由按权限码动态挂载，见 docs/CONVENTIONS.md 5）。
     *
     * @return array<string, list<string>>
     */
    public static function matrix(): array
    {
        return [
            // 系统管理员：用户 / 角色 / 物料 / 仓库 / 全局配置 → 全部权限
            self::ROLE_ADMIN => self::all(),

            // 项目经理：管理项目（建项目/改状态）、审批领料、看项目消耗（2026-11-30 需求变更：
            // 项目不再由设计人员创建，设计只维护 BOM 与提领料申请）
            self::ROLE_PROJECT_MANAGER => [
                self::PROJECT_VIEW,
                self::PROJECT_CREATE,
                self::PROJECT_UPDATE,
                self::PROJECT_DELETE,
                self::BOM_VIEW,
                self::MATERIAL_VIEW,
                self::WAREHOUSE_VIEW,
                self::INVENTORY_VIEW,
                self::OUTBOUND_VIEW,
                self::OUTBOUND_APPROVE,
                self::RETURN_VIEW,
                self::PURCHASE_VIEW,
                self::REPORT_CONSUMPTION_VIEW,
            ],

            // 仓库管理员：所属仓库的入库、出库确认、退库、调整、打码
            self::ROLE_WAREHOUSE => [
                self::MATERIAL_VIEW,
                self::MATERIAL_QRCODE,
                self::WAREHOUSE_VIEW,
                self::INVENTORY_VIEW,
                self::INVENTORY_ADJUST,
                self::INBOUND_VIEW,
                self::INBOUND_CREATE,
                self::INBOUND_CONFIRM,
                self::INBOUND_CANCEL,
                self::OUTBOUND_VIEW,
                self::OUTBOUND_CONFIRM,
                self::OUTBOUND_CANCEL,
                self::RETURN_VIEW,
                self::RETURN_CREATE,
                self::RETURN_CONFIRM,
                self::RETURN_CANCEL,
                self::REPORT_CONSUMPTION_VIEW,
                self::LOG_VIEW,
            ],

            // 电气设计：建项目、维护电气 BOM、提领料申请、看项目消耗
            self::ROLE_ELEC_DESIGN => self::designPermissions(),

            // 机械设计：同电气，维护机械 BOM（BOM 专业由 discipline 字段区分，权限码相同）
            self::ROLE_MECH_DESIGN => self::designPermissions(),

            // 采购：采购申请、到货登记、供应商、物料价格
            self::ROLE_PURCHASE => [
                self::SUPPLIER_VIEW,
                self::SUPPLIER_CREATE,
                self::SUPPLIER_UPDATE,
                self::SUPPLIER_DELETE,
                self::PURCHASE_VIEW,
                self::PURCHASE_CREATE,
                self::PURCHASE_RECEIVE,
                self::MATERIAL_VIEW,
                self::MATERIAL_UPDATE,
                self::INBOUND_VIEW,
                self::INBOUND_CREATE,
                self::INBOUND_CONFIRM,
                self::PROJECT_VIEW,
                self::REPORT_CONSUMPTION_VIEW,
            ],
        ];
    }

    /**
     * 设计角色（电气 / 机械）通用权限集。
     *
     * 2026-11-30 需求变更：设计角色不再建项目（project.create/update/delete 归项目经理），
     * 只保留 project.view（选项目提领料）+ 维护本专业 BOM + 提领料申请 + 看消耗。
     *
     * @return list<string>
     */
    public static function designPermissions(): array
    {
        return [
            self::PROJECT_VIEW,
            self::BOM_VIEW,
            self::BOM_DRAFT,
            self::BOM_EDIT,
            self::BOM_PUBLISH,
            self::MATERIAL_VIEW,
            self::INVENTORY_VIEW,
            self::OUTBOUND_VIEW,
            self::OUTBOUND_CREATE,
            self::OUTBOUND_SUBMIT,
            self::RETURN_VIEW,
            self::RETURN_CREATE,
            self::REPORT_CONSUMPTION_VIEW,
        ];
    }

    /**
     * 全部角色 code。
     *
     * @return list<string>
     */
    public static function roles(): array
    {
        return array_keys(self::matrix());
    }

    /**
     * 指定角色的权限码；未知角色返回空数组（不给任何权限）。
     *
     * @return list<string>
     */
    public static function forRole(string $role): array
    {
        return self::matrix()[$role] ?? [];
    }

    /**
     * 角色中文名，未知角色原样返回 code。
     */
    public static function roleLabel(string $role): string
    {
        return self::ROLE_LABELS[$role] ?? $role;
    }

    /**
     * 权限码是否合法（用于 RoleController 保存前的校验）。
     */
    public static function isValid(string $code): bool
    {
        return in_array($code, self::all(), true);
    }
}
