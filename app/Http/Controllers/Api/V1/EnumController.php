<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\BizType;
use App\Enums\BomItemSource;
use App\Enums\BomStatus;
use App\Enums\Discipline;
use App\Enums\InboundStatus;
use App\Enums\InboundType;
use App\Enums\ManageType;
use App\Enums\OutboundStatus;
use App\Enums\Permission as PermissionCode;
use App\Enums\ProjectStatus;
use App\Enums\PurchaseStatus;
use App\Enums\ReturnStatus;
use App\Enums\WarehouseType;
use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use OpenApi\Attributes as OA;

/**
 * 枚举字典接口（GET /api/v1/enums，前端下拉/标签统一数据源，B 组）。
 *
 * 键名 snake_case；每项为 {value,label}；另附 units（常用计量单位）与
 * permission 分组（角色授权页数据源，与 GET /permissions 同构）。
 */
class EnumController extends Controller
{
    /**
     * 常用计量单位（material.unit 字典，前端下拉）。
     *
     * @var list<array{value: string, label: string}>
     */
    public const UNITS = [
        ['value' => 'PCS', 'label' => '个'],
        ['value' => 'SET', 'label' => '套'],
        ['value' => 'PIECE', 'label' => '件'],
        ['value' => 'BOX', 'label' => '箱'],
        ['value' => 'BAG', 'label' => '袋'],
        ['value' => 'ROLL', 'label' => '卷'],
        ['value' => 'PAIR', 'label' => '对'],
        ['value' => 'PACK', 'label' => '包'],
        ['value' => 'M', 'label' => '米'],
        ['value' => 'CM', 'label' => '厘米'],
        ['value' => 'M2', 'label' => '平方米'],
        ['value' => 'M3', 'label' => '立方米'],
        ['value' => 'KG', 'label' => '千克'],
        ['value' => 'G', 'label' => '克'],
        ['value' => 'T', 'label' => '吨'],
        ['value' => 'L', 'label' => '升'],
        ['value' => 'ML', 'label' => '毫升'],
    ];

    /**
     * 权限码中文名（供角色授权页展示；权限码唯一真相仍是 App\Enums\Permission）。
     *
     * @var array<string, string>
     */
    public const PERMISSION_LABELS = [
        PermissionCode::MATERIAL_VIEW => '物料查询',
        PermissionCode::MATERIAL_CREATE => '物料新建',
        PermissionCode::MATERIAL_UPDATE => '物料编辑',
        PermissionCode::MATERIAL_DELETE => '物料删除',
        PermissionCode::MATERIAL_QRCODE => '标签打印',
        PermissionCode::CATEGORY_CREATE => '分类新建',
        PermissionCode::CATEGORY_UPDATE => '分类编辑',
        PermissionCode::CATEGORY_DELETE => '分类删除',
        PermissionCode::WAREHOUSE_VIEW => '仓库查询',
        PermissionCode::WAREHOUSE_CREATE => '仓库新建',
        PermissionCode::WAREHOUSE_UPDATE => '仓库编辑',
        PermissionCode::WAREHOUSE_DELETE => '仓库删除',
        PermissionCode::SUPPLIER_VIEW => '供应商查询',
        PermissionCode::SUPPLIER_CREATE => '供应商新建',
        PermissionCode::SUPPLIER_UPDATE => '供应商编辑',
        PermissionCode::SUPPLIER_DELETE => '供应商删除',
        PermissionCode::INVENTORY_VIEW => '库存查询',
        PermissionCode::INVENTORY_ADJUST => '库存调整',
        PermissionCode::INBOUND_VIEW => '入库单查询',
        PermissionCode::INBOUND_CREATE => '入库单新建',
        PermissionCode::INBOUND_CONFIRM => '入库确认',
        PermissionCode::INBOUND_CANCEL => '入库作废',
        PermissionCode::OUTBOUND_VIEW => '领料单查询',
        PermissionCode::OUTBOUND_CREATE => '领料单新建',
        PermissionCode::OUTBOUND_SUBMIT => '领料提交',
        PermissionCode::OUTBOUND_APPROVE => '领料审批',
        PermissionCode::OUTBOUND_CONFIRM => '出库确认',
        PermissionCode::OUTBOUND_CANCEL => '领料作废',
        PermissionCode::RETURN_VIEW => '退库单查询',
        PermissionCode::RETURN_CREATE => '退库单新建',
        PermissionCode::RETURN_CONFIRM => '退库确认',
        PermissionCode::RETURN_CANCEL => '退库作废',
        PermissionCode::PROJECT_VIEW => '项目查询',
        PermissionCode::PROJECT_CREATE => '项目新建',
        PermissionCode::PROJECT_UPDATE => '项目编辑',
        PermissionCode::PROJECT_DELETE => '项目删除',
        PermissionCode::BOM_VIEW => 'BOM 查询',
        PermissionCode::BOM_DRAFT => 'BOM 新建',
        PermissionCode::BOM_EDIT => 'BOM 编辑',
        PermissionCode::BOM_PUBLISH => 'BOM 发布',
        PermissionCode::PURCHASE_VIEW => '采购单查询',
        PermissionCode::PURCHASE_CREATE => '采购单新建',
        PermissionCode::PURCHASE_RECEIVE => '到货登记',
        PermissionCode::REPORT_CONSUMPTION_VIEW => '消耗报表查看',
        PermissionCode::USER_VIEW => '用户查询',
        PermissionCode::USER_CREATE => '用户新建',
        PermissionCode::USER_UPDATE => '用户编辑',
        PermissionCode::USER_DELETE => '用户删除',
        PermissionCode::ROLE_VIEW => '角色查询',
        PermissionCode::ROLE_CREATE => '角色新建',
        PermissionCode::ROLE_UPDATE => '角色编辑',
        PermissionCode::ROLE_DELETE => '角色删除',
        PermissionCode::LOG_VIEW => '日志查看',
    ];

    /**
     * GET /enums：一次返回全部字典。
     */
    #[OA\Get(
        path: '/api/v1/enums',
        operationId: 'enumsIndex',
        summary: '获取枚举字典（前端下拉/标签数据）',
        tags: ['系统'],
        security: [['bearerAuth' => []]],
        responses: [
            new OA\Response(response: 200, description: '成功', content: new OA\JsonContent(example: ['code' => 0, 'msg' => 'ok', 'data' => ['discipline' => [['value' => 'ELEC', 'label' => '电气']], 'units' => [['value' => 'PCS', 'label' => '个']], 'permission' => [['group' => 'material', 'label' => '物料', 'permissions' => [['value' => 'material.view', 'label' => '物料查看']]]]]])),
            new OA\Response(response: 401, ref: '#/components/responses/Error40100'),
        ]
    )]
    public function index(): JsonResponse
    {
        return ApiResponse::success([
            'warehouse_type' => WarehouseType::options(),
            'manage_type' => ManageType::options(),
            'biz_type' => BizType::options(),
            'project_status' => ProjectStatus::options(),
            'discipline' => Discipline::options(),
            'bom_status' => BomStatus::options(),
            'bom_item_source' => BomItemSource::options(),
            'inbound_type' => InboundType::options(),
            'inbound_status' => InboundStatus::options(),
            'outbound_status' => OutboundStatus::options(),
            'return_status' => ReturnStatus::options(),
            'purchase_status' => PurchaseStatus::options(),
            'units' => self::UNITS,
            'permission' => self::permissionGroups(),
        ]);
    }

    /**
     * 分组权限树（GET /permissions 与 enums.permission 共用）。
     *
     * @return list<array{group: string, label: string, permissions: list<array{value: string, label: string}>}>
     */
    public static function permissionGroups(): array
    {
        $groups = [];

        foreach (PermissionCode::groups() as $group) {
            $permissions = [];

            foreach ($group['permissions'] as $code) {
                $permissions[] = [
                    'value' => $code,
                    'label' => self::PERMISSION_LABELS[$code] ?? $code,
                ];
            }

            $groups[] = [
                'group' => $group['group'],
                'label' => $group['label'],
                'permissions' => $permissions,
            ];
        }

        return $groups;
    }
}
