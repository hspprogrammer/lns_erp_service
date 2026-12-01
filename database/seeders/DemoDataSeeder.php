<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\BizType;
use App\Enums\BomItemSource;
use App\Enums\BomStatus;
use App\Enums\Discipline;
use App\Enums\InboundStatus;
use App\Enums\InboundType;
use App\Enums\ManageType;
use App\Enums\Permission as PermissionCode;
use App\Enums\ProjectStatus;
use App\Enums\WarehouseType;
use App\Models\BomItem;
use App\Models\BomVersion;
use App\Models\InboundOrder;
use App\Models\InboundOrderItem;
use App\Models\Inventory;
use App\Models\InventoryTxn;
use App\Models\Material;
use App\Models\MaterialCategory;
use App\Models\Project;
use App\Models\ProjectMaterialSummary;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\Qty;
use App\Support\ShortCode;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * 演示数据（《开发要求》1.2 一期范围 / 10.2 验收：物料建档 → 打码 → 建 BOM → 领料 → 退库 → 统计）。
 *
 * 内容：3 个仓库、物料分类树、20 个物料（含 8 位短码与安全库存）、4 个供应商、
 * 6 个测试用户（admin/pm01/wh01/elec01/mech01/pur01，密码统一 password）、2 个 RUNNING 项目（负责人为项目经理）、
 * 每项目电气+机械各一个 EFFECTIVE BOM（含采购直发行）、原料仓初始库存 + 对应入库单与流水。
 *
 * 幂等：全部 firstOrNew/firstOrCreate/updateOrCreate，可重复执行；
 * 库存只在"库存行不存在"时写入，同时补一条 PURCHASE_IN 流水，保证 SUM(change_qty)=inventory.qty（对账口径）。
 * 依赖：必须先执行 RolePermissionSeeder（用户要绑角色）。
 */
class DemoDataSeeder extends Seeder
{
    /**
     * 演示账号统一密码。
     */
    private const DEMO_PASSWORD = 'password';

    /**
     * 演示入库单号（固定值，保证重复 seed 不产生重复单据）。
     */
    private const DEMO_INBOUND_NO = 'IN-DEMO-0001';

    /**
     * 物料初始库存（原料仓），由 seedMaterials() 填充。
     *
     * @var array<string, string>
     */
    private array $initialStock = [];

    public function run(): void
    {
        $warehouses = $this->seedWarehouses();
        $categories = $this->seedCategories();
        $materials = $this->seedMaterials($categories);
        $suppliers = $this->seedSuppliers();
        $users = $this->seedUsers($warehouses);
        $projects = $this->seedProjects($users);

        $this->seedBoms($projects, $materials);
        $this->seedInitialInventory($materials, $warehouses['raw'], $suppliers[0], $users['admin']);
    }

    /**
     * 3 个仓库（《开发要求》4.1：原料 / 半成品 / 成品）。
     *
     * @return array<string, Warehouse>
     */
    private function seedWarehouses(): array
    {
        $rows = [
            'raw' => ['code' => 'WH-RAW', 'name' => '原料仓', 'type' => WarehouseType::RAW, 'remark' => '外购原料与标准件'],
            'semi' => ['code' => 'WH-SEMI', 'name' => '半成品仓', 'type' => WarehouseType::SEMI, 'remark' => '在制半成品'],
            'fin' => ['code' => 'WH-FIN', 'name' => '成品仓', 'type' => WarehouseType::FINISHED, 'remark' => '成品与整机'],
        ];

        $warehouses = [];

        foreach ($rows as $key => $row) {
            $warehouse = Warehouse::firstOrNew(['code' => $row['code']]);
            $warehouse->fill([
                'name' => $row['name'],
                'type' => $row['type']->value,
                'status' => 1,
                'remark' => $row['remark'],
            ]);
            $warehouse->save();

            $warehouses[$key] = $warehouse;
        }

        return $warehouses;
    }

    /**
     * 物料分类树（两级：电气件 / 机械件 / 标准件 / 耗材）。
     *
     * @return array<string, MaterialCategory>
     */
    private function seedCategories(): array
    {
        $tree = [
            ['name' => '电气件', 'sort' => 10, 'children' => ['断路器', '接触器与继电器', '线缆与连接器', '传感器与仪表']],
            ['name' => '机械件', 'sort' => 20, 'children' => ['轴承与传动', '紧固件', '钣金与结构件']],
            ['name' => '标准件', 'sort' => 30, 'children' => ['密封件', '气动元件']],
            ['name' => '耗材', 'sort' => 40, 'children' => []],
        ];

        $categories = [];

        foreach ($tree as $node) {
            $parent = MaterialCategory::firstOrCreate(
                ['name' => $node['name'], 'parent_id' => 0],
                ['sort' => $node['sort']],
            );
            $categories[$parent->name] = $parent;

            foreach ($node['children'] as $index => $childName) {
                $child = MaterialCategory::firstOrCreate(
                    ['name' => $childName, 'parent_id' => $parent->id],
                    ['sort' => $index + 1],
                );
                $categories[$childName] = $child;
            }
        }

        return $categories;
    }

    /**
     * 20 个物料：含 qr_code 短码（《开发要求》6.1）、safety_qty（低库存预警）、purchase_price（采购维护）。
     *
     * @param  array<string, MaterialCategory>  $categories
     * @return array<string, Material>
     */
    private function seedMaterials(array $categories): array
    {
        // code, name, spec, unit, 分类, 安全库存, 采购单价, 原料仓初始库存
        $rows = [
            ['ELEC-BRK-001', '微型断路器', 'C63 3P', 'PCS', '断路器', '10.000', '128.00', '120.000'],
            ['ELEC-BRK-002', '塑壳断路器', '250A 3P', 'PCS', '断路器', '5.000', '890.00', '24.000'],
            ['ELEC-CNT-001', '交流接触器', 'CJX2-3210 32A', 'PCS', '接触器与继电器', '8.000', '96.50', '80.000'],
            ['ELEC-RLY-001', '中间继电器', 'MY2N-J DC24V', 'PCS', '接触器与继电器', '20.000', '32.00', '200.000'],
            ['ELEC-CBL-001', '动力电缆', 'ZC-YJV 4×6mm²', 'M', '线缆与连接器', '200.000', '28.80', '2000.000'],
            ['ELEC-CBL-002', '控制电缆', 'KVV 12×1.5mm²', 'M', '线缆与连接器', '300.000', '12.60', '3000.000'],
            ['ELEC-CON-001', '航空插头', 'GX16-16 芯', 'PCS', '线缆与连接器', '30.000', '18.50', '150.000'],
            ['ELEC-SNS-001', '光电传感器', 'E3Z-D62 漫反射', 'PCS', '传感器与仪表', '15.000', '145.00', '60.000'],
            ['ELEC-SNS-002', '接近开关', 'LJ18A3-8-Z/BX M18 PNP', 'PCS', '传感器与仪表', '25.000', '26.00', '180.000'],
            ['ELEC-INS-001', '数字万用表', 'FLUKE-15B+', 'PCS', '传感器与仪表', '2.000', '480.00', '1.000'],
            ['MECH-BRG-001', '深沟球轴承', '6205-2RS', 'PCS', '轴承与传动', '40.000', '18.00', '300.000'],
            ['MECH-BRG-002', '直线导轨滑块', 'HGR20 500mm', 'SET', '轴承与传动', '6.000', '320.00', '30.000'],
            ['MECH-TRN-001', '同步带轮', '5M-20T 孔径 14', 'PCS', '轴承与传动', '12.000', '45.00', '96.000'],
            ['MECH-FST-001', '内六角螺栓', 'M8×30 8.8 级', 'BOX', '紧固件', '10.000', '65.00', '120.000'],
            ['MECH-FST-002', '平垫圈', 'M8 304 不锈钢', 'BOX', '紧固件', '10.000', '22.00', '150.000'],
            ['MECH-SHT-001', '电控柜钣金外壳', '600×400×200 定制', 'PCS', '钣金与结构件', '3.000', '1250.00', '0.000'],
            ['STD-SEL-001', 'O 型密封圈', 'φ20×2 丁腈橡胶', 'BOX', '密封件', '5.000', '35.00', '40.000'],
            ['STD-PNU-001', '标准气缸', 'SC63×150', 'PCS', '气动元件', '6.000', '260.00', '36.000'],
            ['STD-PNU-002', '电磁换向阀', '4V210-08 DC24V', 'PCS', '气动元件', '10.000', '78.00', '90.000'],
            ['CSM-TAP-001', '电工胶带', 'PVC 黑色 18mm×20m', 'ROLL', '耗材', '50.000', '6.50', '400.000'],
        ];

        $materials = [];

        foreach ($rows as [$code, $name, $spec, $unit, $category, $safetyQty, $price, $stock]) {
            $material = Material::firstOrNew(['code' => $code]);
            $material->fill([
                'name' => $name,
                'spec' => $spec,
                'unit' => $unit,
                'category_id' => isset($categories[$category]) ? $categories[$category]->id : null,
                'manage_type' => ManageType::QTY->value,
                'safety_qty' => $safetyQty,
                'purchase_price' => $price,
                'status' => 1,
                'remark' => null,
            ]);

            // 短码只在缺失时生成（重新 seed 不改变已打印的二维码）
            if (! is_string($material->qr_code) || $material->qr_code === '') {
                $material->qr_code = ShortCode::uniqueForMaterial();
            }

            $material->save();

            $materials[$code] = $material;
            $this->initialStock[$code] = $stock;
        }

        return $materials;
    }

    /**
     * 4 个供应商。
     *
     * @return list<Supplier>
     */
    private function seedSuppliers(): array
    {
        $rows = [
            ['SUP-0001', '华电电气有限公司', '张伟', '13800000001', '浙江省乐清市柳市镇电气产业园 1 号'],
            ['SUP-0002', '精工机械科技股份', '李强', '13800000002', '江苏省苏州市工业园区机械路 88 号'],
            ['SUP-0003', '标准件批发中心', '王芳', '13800000003', '广东省东莞市五金城 A 区 12 号'],
            ['SUP-0004', '远东电缆供应链', '陈明', '13800000004', '江苏省宜兴市电缆大道 66 号'],
        ];

        $suppliers = [];

        foreach ($rows as [$code, $name, $contact, $phone, $address]) {
            $supplier = Supplier::firstOrNew(['code' => $code]);
            $supplier->fill([
                'name' => $name,
                'contact' => $contact,
                'phone' => $phone,
                'address' => $address,
                'status' => 1,
            ]);
            $supplier->save();

            $suppliers[] = $supplier;
        }

        return $suppliers;
    }

    /**
     * 每个角色 1 个测试用户（密码统一 password），并给非 admin 用户绑定仓库数据权限（《开发要求》3.2）。
     *
     * @param  array<string, Warehouse>  $warehouses
     * @return array<string, User>
     */
    private function seedUsers(array $warehouses): array
    {
        $rows = [
            ['admin', '系统管理员', 'admin@lns.local', '13900000000', PermissionCode::ROLE_ADMIN, []],
            // PM 也绑定全部仓库：领料审批/查看单据同样受数据权限约束（《开发要求》3.2 统一走 accessibleWarehouseIds），
            // 未绑定仓库的 PM 审批时会 40301，生产部署时给 PM 账号配置相应仓库即可
            ['pm01', '项目经理-陈管', 'pm01@lns.local', '13900000005', PermissionCode::ROLE_PROJECT_MANAGER, ['raw', 'semi', 'fin']],
            ['wh01', '仓库管理员-王仓', 'wh01@lns.local', '13900000001', PermissionCode::ROLE_WAREHOUSE, ['raw', 'semi', 'fin']],
            ['elec01', '电气设计-李电', 'elec01@lns.local', '13900000002', PermissionCode::ROLE_ELEC_DESIGN, ['raw', 'semi']],
            ['mech01', '机械设计-张机', 'mech01@lns.local', '13900000003', PermissionCode::ROLE_MECH_DESIGN, ['raw', 'semi']],
            ['pur01', '采购-赵采', 'pur01@lns.local', '13900000004', PermissionCode::ROLE_PURCHASE, ['raw']],
        ];

        $users = [];

        foreach ($rows as [$username, $name, $email, $phone, $role, $warehouseKeys]) {
            $user = User::firstOrNew(['username' => $username]);
            $user->fill([
                'name' => $name,
                'email' => $email,
                'phone' => $phone,
                'status' => 1,
                'remark' => '演示账号，密码 password',
            ]);
            // password 有 hashed cast，传明文即可
            $user->password = self::DEMO_PASSWORD;
            $user->save();

            // 角色需先由 RolePermissionSeeder 建好
            $user->syncRoles([$role]);

            // admin 走"全部仓库"，不入 warehouse_user；其余角色按数据权限绑定
            if ($role !== PermissionCode::ROLE_ADMIN) {
                $user->warehouses()->sync(array_values(array_map(
                    fn (string $key): int => $warehouses[$key]->id,
                    $warehouseKeys,
                )));
            }

            $users[$username] = $user;
        }

        return $users;
    }

    /**
     * 2 个进行中项目。
     *
     * @param  array<string, User>  $users
     * @return array<string, Project>
     */
    private function seedProjects(array $users): array
    {
        $rows = [
            ['PRJ-2026-001', '智能装配线电气改造', 'pm01'],
            ['PRJ-2026-002', '物流分拣线机械设计', 'pm01'],
        ];

        $projects = [];

        foreach ($rows as [$code, $name, $ownerUsername]) {
            $project = Project::firstOrNew(['code' => $code]);
            $project->fill([
                'name' => $name,
                'owner_id' => $users[$ownerUsername]->id,
                'status' => ProjectStatus::RUNNING->value,
                'start_at' => now()->subMonths(2)->toDateString(),
                'end_at' => now()->addMonths(4)->toDateString(),
                'remark' => '演示项目',
            ]);
            $project->save();

            $projects[$code] = $project;
        }

        return $projects;
    }

    /**
     * 每个项目 ELEC + MECH 各一个 EFFECTIVE BOM 版本（每版 6~7 行，含 source=PURCHASE 直发行）。
     * 发布口径与 App\Jobs\RecalculateProjectPlanned 一致：同步 planned_qty 到汇总表。
     *
     * @param  array<string, Project>  $projects
     * @param  array<string, Material>  $materials
     */
    private function seedBoms(array $projects, array $materials): void
    {
        $warehouse = BomItemSource::WAREHOUSE->value;
        $purchase = BomItemSource::PURCHASE->value;

        $plans = [
            'PRJ-2026-001' => [
                Discipline::ELEC->value => [
                    ['ELEC-BRK-001', '12.000', $warehouse],
                    ['ELEC-CNT-001', '20.000', $warehouse],
                    ['ELEC-RLY-001', '40.000', $warehouse],
                    ['ELEC-CBL-001', '300.000', $warehouse],
                    ['ELEC-SNS-001', '16.000', $warehouse],
                    ['STD-PNU-002', '8.000', $purchase],
                    ['CSM-TAP-001', '50.000', $warehouse],
                ],
                Discipline::MECH->value => [
                    ['MECH-BRG-001', '40.000', $warehouse],
                    ['MECH-TRN-001', '12.000', $warehouse],
                    ['MECH-FST-001', '10.000', $warehouse],
                    ['MECH-FST-002', '10.000', $warehouse],
                    ['MECH-SHT-001', '3.000', $purchase],
                    ['STD-SEL-001', '5.000', $warehouse],
                    ['STD-PNU-001', '6.000', $warehouse],
                ],
            ],
            'PRJ-2026-002' => [
                Discipline::ELEC->value => [
                    ['ELEC-BRK-002', '6.000', $warehouse],
                    ['ELEC-CBL-002', '400.000', $warehouse],
                    ['ELEC-CON-001', '24.000', $warehouse],
                    ['ELEC-SNS-002', '30.000', $warehouse],
                    ['STD-PNU-002', '12.000', $warehouse],
                    ['ELEC-INS-001', '1.000', $purchase],
                ],
                Discipline::MECH->value => [
                    ['MECH-BRG-002', '8.000', $warehouse],
                    ['MECH-SHT-001', '4.000', $purchase],
                    ['MECH-FST-001', '20.000', $warehouse],
                    ['MECH-BRG-001', '20.000', $warehouse],
                    ['STD-PNU-001', '10.000', $warehouse],
                    ['STD-SEL-001', '8.000', $warehouse],
                ],
            ],
        ];

        foreach ($plans as $projectCode => $disciplines) {
            $project = $projects[$projectCode] ?? null;

            if ($project === null) {
                continue;
            }

            foreach ($disciplines as $discipline => $lines) {
                $version = BomVersion::firstOrCreate(
                    [
                        'project_id' => $project->id,
                        'discipline' => $discipline,
                        'version_no' => 1,
                    ],
                    [
                        'status' => BomStatus::EFFECTIVE->value,
                        'effective_at' => now(),
                        'created_by' => $project->owner_id,
                        'change_reason' => '初始化演示 BOM',
                    ],
                );

                foreach ($lines as [$materialCode, $qty, $source]) {
                    $material = $materials[$materialCode] ?? null;

                    if ($material === null) {
                        continue;
                    }

                    BomItem::updateOrCreate(
                        ['bom_version_id' => $version->id, 'material_id' => $material->id],
                        ['qty' => $qty, 'source' => $source, 'status' => 1, 'remark' => null],
                    );
                }
            }

            $this->syncPlannedQty($project);
        }
    }

    /**
     * 把当前 EFFECTIVE BOM 需求写入 project_material_summary.planned_qty（《开发要求》5.3 / 5.5）。
     * net_consumed 是生成列，只写 planned_qty。
     */
    private function syncPlannedQty(Project $project): void
    {
        $rows = DB::table('bom_item')
            ->join('bom_version', 'bom_version.id', '=', 'bom_item.bom_version_id')
            ->where('bom_version.project_id', $project->id)
            ->where('bom_version.status', BomStatus::EFFECTIVE->value)
            ->where('bom_item.status', 1)
            ->groupBy('bom_item.material_id')
            ->select('bom_item.material_id', DB::raw('SUM(bom_item.qty) AS total_qty'))
            ->get();

        foreach ($rows as $row) {
            ProjectMaterialSummary::updateOrCreate(
                ['project_id' => $project->id, 'material_id' => (int) $row->material_id],
                ['planned_qty' => Qty::normalize($row->total_qty)],
            );
        }
    }

    /**
     * 原料仓初始库存 + 一张已确认入库单 + 对应 PURCHASE_IN 流水。
     *
     * 双写原则（《开发要求》7.3 / 十一.1）：有库存必有流水，保证对账脚本一致；
     * 库存行已存在则整体跳过，避免重复 seed 造成流水重复累加。
     *
     * @param  array<string, Material>  $materials
     */
    private function seedInitialInventory(array $materials, Warehouse $warehouse, Supplier $supplier, User $operator): void
    {
        $pending = [];

        foreach ($materials as $code => $material) {
            $qty = Qty::normalize($this->initialStock[$code] ?? '0');

            if (Qty::lte($qty, '0')) {
                continue;
            }

            $exists = Inventory::query()
                ->where('material_id', $material->id)
                ->where('warehouse_id', $warehouse->id)
                ->where('location_id', 0)
                ->exists();

            if ($exists) {
                continue;
            }

            Inventory::query()->create([
                'material_id' => $material->id,
                'warehouse_id' => $warehouse->id,
                'location_id' => 0,
                'qty' => $qty,
                'locked_qty' => '0.000',
                'version' => 0,
            ]);

            $pending[$material->id] = $qty;
        }

        if ($pending === []) {
            return;
        }

        $order = InboundOrder::firstOrCreate(
            ['order_no' => self::DEMO_INBOUND_NO],
            [
                'type' => InboundType::PURCHASE->value,
                'warehouse_id' => $warehouse->id,
                'status' => InboundStatus::CONFIRMED->value,
                'supplier_id' => $supplier->id,
                'operator_id' => $operator->id,
                'confirmed_by' => $operator->id,
                'confirmed_at' => now(),
                'remark' => '演示数据：期初库存导入',
            ],
        );

        // 明细单价取物料采购价（演示用）
        $priceByMaterialId = [];
        foreach ($materials as $material) {
            $priceByMaterialId[$material->id] = $material->purchase_price;
        }

        foreach ($pending as $materialId => $qty) {
            InboundOrderItem::firstOrCreate(
                ['order_id' => $order->id, 'material_id' => $materialId],
                [
                    'qty' => $qty,
                    'unit_price' => $priceByMaterialId[$materialId] ?? null,
                    'location_id' => 0,
                    'remark' => null,
                ],
            );

            InventoryTxn::firstOrCreate(
                [
                    'biz_type' => BizType::PURCHASE_IN->value,
                    'biz_no' => $order->order_no,
                    'material_id' => $materialId,
                    'warehouse_id' => $warehouse->id,
                ],
                [
                    'location_id' => 0,
                    'change_qty' => $qty,
                    'before_qty' => '0.000',
                    'after_qty' => $qty,
                    'operator_id' => $operator->id,
                    'remark' => '演示数据：期初库存导入',
                ],
            );
        }
    }
}
