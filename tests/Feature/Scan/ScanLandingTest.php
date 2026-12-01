<?php

declare(strict_types=1);

namespace Tests\Feature\Scan;

use App\Enums\BizType;
use App\Models\Inventory;
use App\Models\Material;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\ApiTestHelpers;
use Tests\TestCase;

/**
 * 扫码落地页（《开发要求》6.3 / 6.4，docs/CONVENTIONS.md 7.1 C 组）。
 *
 * 覆盖：未登录可见基础信息 + 全部启用仓库库存分布 + 最近 10 条流水、
 * 短码不存在 40400、登录后 actions 随功能权限与仓库数据权限变化。
 */
class ScanLandingTest extends TestCase
{
    use ApiTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_guest_sees_material_info_stock_distribution_and_ten_txns(): void
    {
        $material = Material::factory()->create([
            'code' => 'MAT-SCAN-001',
            'name' => '微型断路器',
            'spec' => 'C63 3P',
            'unit' => 'PCS',
        ]);

        [$w1, $w2, $w3, $disabled] = $this->makeWarehouses();
        $this->makeStock($material->id, $w1->id, '10.000', '2.000');
        $this->makeStock($material->id, $w2->id, '5.000', '0.000');
        $this->makeStock($material->id, $disabled->id, '99.000', '0.000');

        for ($i = 1; $i <= 12; $i++) {
            $this->makeTxn($material->id, $w1->id, $i);
        }

        $data = $this->assertOkData($this->getJson('/api/v1/scan/'.$material->qr_code));

        // 未登录：actions 为空、logged_in=false
        $this->assertFalse($data['logged_in']);
        $this->assertSame([], $data['actions']);

        // 物料基本信息 + 二维码 URL
        $this->assertSame($material->id, $data['material']['id']);
        $this->assertSame('MAT-SCAN-001', $data['material']['code']);
        $this->assertSame('微型断路器', $data['material']['name']);
        $this->assertSame('C63 3P', $data['material']['spec']);
        $this->assertSame('PCS', $data['material']['unit']);
        $this->assertSame('QTY', $data['material']['manage_type']);
        $this->assertSame('按数量', $data['material']['manage_type_label']);
        $this->assertSame(1, $data['material']['status']);
        $this->assertSame($material->qr_code, $data['material']['qr_code']);
        $this->assertSame('http://localhost/s/'.$material->qr_code, $data['material']['url']);
        $this->assertNotNull($data['material']['category_name']);

        // 库存分布：全部启用仓库（含 0 库存），停用仓库不返回；未登录 can_operate 全 false
        $this->assertCount(3, $data['inventories']);
        $this->assertSame(
            [$w1->code, $w2->code, $w3->code],
            array_column($data['inventories'], 'warehouse_code'),
        );
        $this->assertSame('10.000', $data['inventories'][0]['qty']);
        $this->assertSame('2.000', $data['inventories'][0]['locked_qty']);
        $this->assertSame('8.000', $data['inventories'][0]['available_qty']);
        $this->assertSame('0.000', $data['inventories'][2]['qty']);
        $this->assertSame([false, false, false], array_column($data['inventories'], 'can_operate'));
        $this->assertSame('15.000', $data['inventory_total']);

        // 最近 10 条流水，按时间倒序
        $this->assertCount(10, $data['txns']);
        $this->assertSame('ADJUST', $data['txns'][0]['biz_type']);
        $this->assertSame('库存调整', $data['txns'][0]['biz_type_label']);
        $this->assertSame('BX-12', $data['txns'][0]['biz_no']);
        $this->assertArrayHasKey('change_qty', $data['txns'][0]);
        $this->assertArrayHasKey('before_qty', $data['txns'][0]);
        $this->assertArrayHasKey('after_qty', $data['txns'][0]);
        $this->assertArrayHasKey('created_at', $data['txns'][0]);
        $this->assertSame($w1->name, $data['txns'][0]['warehouse_name']);
        $this->assertSame('BX-3', $data['txns'][9]['biz_no']);
    }

    public function test_unknown_short_code_returns_40400(): void
    {
        $this->assertBusinessCode(40400, $this->getJson('/api/v1/scan/ZZZZZZZZ'));
    }

    public function test_logged_in_user_gets_data_permission_flags_and_role_actions(): void
    {
        $user = $this->actingAsRole('warehouse');

        $material = Material::factory()->create();
        [$w1, $w2, $w3] = $this->makeWarehouses();
        $user->warehouses()->sync([$w1->id]);

        $this->makeStock($material->id, $w1->id, '10.000');
        $this->makeStock($material->id, $w2->id, '5.000');
        // w3 无库存且无权限 → 不返回

        // w1 三条、w2 两条、直发（warehouse_id 为 NULL）一条
        $this->makeTxn($material->id, $w1->id, 1);
        $this->makeTxn($material->id, $w1->id, 2);
        $this->makeTxn($material->id, $w1->id, 3);
        $this->makeTxn($material->id, $w2->id, 4);
        $this->makeTxn($material->id, $w2->id, 5);
        $this->makeTxn($material->id, null, 6, BizType::DIRECT_OUT);

        $data = $this->assertOkData($this->getJson('/api/v1/scan/'.$material->qr_code));

        $this->assertTrue($data['logged_in']);
        $this->assertSame($user->id, $data['auth']['user_id']);

        // 库存分布：可操作仓库 + 有库存的其它仓库（can_operate=false）
        $this->assertCount(2, $data['inventories']);
        $this->assertSame($w1->code, $data['inventories'][0]['warehouse_code']);
        $this->assertTrue($data['inventories'][0]['can_operate']);
        $this->assertSame($w2->code, $data['inventories'][1]['warehouse_code']);
        $this->assertFalse($data['inventories'][1]['can_operate']);

        // 流水按仓库数据权限过滤，但直发流水（无仓库）保留
        $this->assertCount(4, $data['txns']);
        $this->assertSame(
            ['BX-6', 'BX-3', 'BX-2', 'BX-1'],
            array_column($data['txns'], 'biz_no'),
        );

        // 仓库角色：有 inventory.view / return.create（且有可操作仓库），无 outbound.create
        $this->assertContains('inventory.view', $data['actions']);
        $this->assertContains('return.create', $data['actions']);
        $this->assertContains('inbound.create', $data['actions']);
        $this->assertContains('inventory.adjust', $data['actions']);
        $this->assertNotContains('outbound.create', $data['actions']);
        $this->assertNotContains('purchase.receive', $data['actions']);
    }

    public function test_actions_hide_warehouse_scoped_operations_without_warehouse_access(): void
    {
        $user = $this->actingAsRole('warehouse');
        $material = Material::factory()->create();
        $this->makeStock($material->id, Warehouse::factory()->rawType()->create()->id, '3.000');
        $user->warehouses()->sync([]);

        $data = $this->assertOkData($this->getJson('/api/v1/scan/'.$material->qr_code));

        $this->assertTrue($data['logged_in']);
        // 查看类动作保留，操作类动作（需要仓库数据权限）不下发
        $this->assertContains('inventory.view', $data['actions']);
        $this->assertNotContains('return.create', $data['actions']);
        $this->assertNotContains('inbound.create', $data['actions']);
        $this->assertNotContains('inventory.adjust', $data['actions']);
        // 该仓库有库存但用户无权操作：仍返回库存行，can_operate=false
        $this->assertCount(1, $data['inventories']);
        $this->assertFalse($data['inventories'][0]['can_operate']);
        $this->assertSame('3.000', $data['inventories'][0]['qty']);
    }

    public function test_actions_follow_role_permission_codes(): void
    {
        $user = $this->actingAsRole('elec_design');
        $warehouse = Warehouse::factory()->rawType()->create();
        $user->warehouses()->sync([$warehouse->id]);

        $material = Material::factory()->create();
        $this->makeStock($material->id, $warehouse->id, '3.000');

        $data = $this->assertOkData($this->getJson('/api/v1/scan/'.$material->qr_code));

        // 设计角色：可提领料申请、退库申请；无入库/调整权限
        $this->assertContains('outbound.create', $data['actions']);
        $this->assertContains('return.create', $data['actions']);
        $this->assertContains('inventory.view', $data['actions']);
        $this->assertNotContains('inbound.create', $data['actions']);
        $this->assertNotContains('inventory.adjust', $data['actions']);
        $this->assertTrue($data['inventories'][0]['can_operate']);
    }

    public function test_admin_sees_all_enabled_warehouses(): void
    {
        $this->actingAsRole('admin');

        $material = Material::factory()->create();
        [$w1, $w2, $w3] = $this->makeWarehouses();
        $this->makeStock($material->id, $w2->id, '7.000');

        $data = $this->assertOkData($this->getJson('/api/v1/scan/'.$material->qr_code));

        $this->assertCount(3, $data['inventories']);
        $this->assertSame([true, true, true], array_column($data['inventories'], 'can_operate'));
        $this->assertContains('outbound.create', $data['actions']);
        $this->assertContains('inventory.adjust', $data['actions']);
    }

    /**
     * @return array{0: Warehouse, 1: Warehouse, 2: Warehouse, 3: Warehouse}
     */
    private function makeWarehouses(): array
    {
        return [
            Warehouse::factory()->rawType()->create(['code' => 'WH-A', 'name' => '原料仓A']),
            Warehouse::factory()->semi()->create(['code' => 'WH-B', 'name' => '半成品仓B']),
            Warehouse::factory()->finished()->create(['code' => 'WH-C', 'name' => '成品仓C']),
            Warehouse::factory()->disabled()->create(['code' => 'WH-D', 'name' => '停用仓D']),
        ];
    }

    private function makeStock(int $materialId, int $warehouseId, string $qty, string $locked = '0.000'): void
    {
        Inventory::query()->create([
            'material_id' => $materialId,
            'warehouse_id' => $warehouseId,
            'location_id' => 0,
            'qty' => $qty,
            'locked_qty' => $locked,
            'version' => 0,
        ]);
    }

    private function makeTxn(int $materialId, ?int $warehouseId, int $seq, BizType $bizType = BizType::ADJUST): void
    {
        DB::table('inventory_txn')->insert([
            'biz_type' => $bizType->value,
            'biz_no' => 'BX-'.$seq,
            'material_id' => $materialId,
            'warehouse_id' => $warehouseId,
            'location_id' => 0,
            'change_qty' => '1.000',
            'before_qty' => '0.000',
            'after_qty' => '1.000',
            'operator_id' => User::factory()->create()->id,
            'created_at' => now()->subMinutes(100 - $seq),
            'updated_at' => now()->subMinutes(100 - $seq),
        ]);
    }
}
