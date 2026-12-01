<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| 仓管系统（WMS）业务配置
|--------------------------------------------------------------------------
| 遗留项默认值见 docs/CONVENTIONS.md 3（《开发要求》10.3）：业务方如需调整，
| 只改 .env / 本文件，不改代码。
*/

return [

    /*
    | 二维码落地页（《开发要求》6.1）：{qr_base_url}{qr_path_prefix}{shortCode}
    | 例：https://wms.example.com/s/2AB3CD4E
    */
    'qr_base_url' => env('WMS_QR_BASE_URL', env('APP_URL')),
    'qr_path_prefix' => env('WMS_QR_PATH_PREFIX', '/s/'),
    'qr_short_code_length' => (int) env('WMS_QR_SHORT_CODE_LENGTH', 8),

    /*
    | 标签打印规格（《开发要求》6.2）：40×30mm
    */
    'label' => [
        'width_mm' => (int) env('WMS_LABEL_WIDTH_MM', 40),
        'height_mm' => (int) env('WMS_LABEL_HEIGHT_MM', 30),
        // 单次批量打印上限，防止一次请求生成过多 PDF
        'max_batch' => (int) env('WMS_LABEL_MAX_BATCH', 200),
    ],

    /*
    | 单号前缀（App\Support\OrderNoGenerator）
    | 格式：前缀 + Ymd + 4 位当日序号，如 OB202611300001
    */
    'order_no_prefixes' => [
        'inbound' => env('WMS_ORDER_NO_INBOUND', 'IN'),          // 入库单
        'return_inbound' => env('WMS_ORDER_NO_RETURN_IN', 'RN'), // 退库入库单
        'outbound' => env('WMS_ORDER_NO_OUTBOUND', 'OB'),        // 领料出库单
        'return' => env('WMS_ORDER_NO_RETURN', 'RT'),            // 退库单
        'purchase' => env('WMS_ORDER_NO_PURCHASE', 'PO'),        // 采购单
    ],

    /*
    | 低库存预警（《开发要求》8.1 首页待办）：qty <= material.safety_qty 且 safety_qty > 0
    */
    'low_stock_enabled' => (bool) env('WMS_LOW_STOCK_ENABLED', true),

    /*
    | 领料审批（遗留项 2）：一期单级审批，硬编码状态机；
    | 超 BOM 领用需审批人放行（outbound_order.allow_exceed = 1）
    */
    'approval' => [
        'levels' => (int) env('WMS_APPROVAL_LEVELS', 1),
        'allow_exceed_needs_approver' => (bool) env('WMS_ALLOW_EXCEED_NEEDS_APPROVER', true),
    ],

    /*
    | 一期功能开关（docs/CONVENTIONS.md 3 遗留项决策）
    */
    'features' => [
        'batch_serial' => (bool) env('WMS_FEATURE_BATCH_SERIAL', false),          // 遗留项 1：批次/序列号台账
        'location' => (bool) env('WMS_FEATURE_LOCATION', false),                  // 遗留项 4：库位
        'return_requires_outbound' => (bool) env('WMS_RETURN_REQUIRES_OUTBOUND', false), // 遗留项 3：退库强制关联领料单
        'direct_delivery' => (bool) env('WMS_FEATURE_DIRECT_DELIVERY', true),     // 遗留项 5：采购直发
        'bom_by_discipline' => (bool) env('WMS_FEATURE_BOM_DISCIPLINE', true),    // 遗留项 6：BOM 按专业拆分
    ],

    /*
    | 接口版本（路由前缀 /api/v1）
    */
    'api_version' => env('WMS_API_VERSION', 'v1'),

    /*
    | 分页默认值（与 App\Http\Requests\BaseApiRequest::pagination 一致）
    */
    'pagination' => [
        'default_size' => (int) env('WMS_PAGE_SIZE', 20),
        'max_size' => (int) env('WMS_PAGE_MAX_SIZE', 200),
    ],
];
