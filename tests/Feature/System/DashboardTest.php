<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Models\InboundOrder;
use App\Models\Inventory;
use App\Models\InventoryTxn;
use App\Models\Material;
use App\Models\OutboundOrder;
use App\Models\Project;
use App\Models\ReturnOrder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ApiTestHelpers;
use Tests\TestCase;

/**
 * 首页待办冒烟测试：字段契约（前端已按此对接）与近 7 天趋势口径。
 */
class DashboardTest extends TestCase
{
    use ApiTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_summary_returns_pending_low_stock_trend_and_my_projects(): void
    {
        $admin = $this->actingAsRole('admin');
        $warehouse = $this->makeWarehouse();
        $material = Material::factory()->safetyQty(10)->create();

        $project = Project::query()->create([
            'code' => 'PRJ-DASH-1',
            'name' => '看板项目',
            'owner_id' => $admin->id,
            'status' => 'RUNNING',
        ]);

        InboundOrder::query()->create([
            'order_no' => 'IN20261130001', 'type' => 'PURCHASE',
            'warehouse_id' => $warehouse->id, 'status' => 'DRAFT',
        ]);
        OutboundOrder::query()->create([
            'order_no' => 'OB20261130001', 'project_id' => $project->id,
            'warehouse_id' => $warehouse->id, 'status' => 'SUBMITTED', 'applicant_id' => $admin->id,
        ]);
        ReturnOrder::query()->create([
            'order_no' => 'RT20261130001', 'project_id' => $project->id,
            'warehouse_id' => $warehouse->id, 'status' => 'DRAFT', 'operator_id' => $admin->id,
        ]);

        Inventory::query()->create([
            'material_id' => $material->id, 'warehouse_id' => $warehouse->id,
            'location_id' => 0, 'qty' => '5.000', 'locked_qty' => '0.000', 'version' => 0,
        ]);

        InventoryTxn::query()->create([
            'biz_type' => 'PURCHASE_IN', 'material_id' => $material->id,
            'warehouse_id' => $warehouse->id, 'change_qty' => '100.000',
        ]);
        InventoryTxn::query()->create([
            'biz_type' => 'OUT', 'material_id' => $material->id, 'warehouse_id' => $warehouse->id,
            'project_id' => $project->id, 'change_qty' => '-30.000',
        ]);
        InventoryTxn::query()->create([
            'biz_type' => 'DIRECT_OUT', 'material_id' => $material->id, 'warehouse_id' => null,
            'project_id' => $project->id, 'change_qty' => '-5.000',
        ]);

        $data = $this->assertOkData($this->apiGet('/api/v1/dashboard/summary'));

        // 待办计数
        $this->assertSame(1, $data['pending_outbound_count']);
        $this->assertSame(1, $data['pending_inbound_count']);
        $this->assertSame(1, $data['pending_return_count']);

        // 低库存（qty 5 < safety_qty 10）
        $this->assertSame(1, $data['low_stock_count']);
        $row = $data['low_stock_list'][0];
        $this->assertSame((int) $material->id, $row['material_id']);
        $this->assertSame($material->code, $row['material_code']);
        $this->assertSame($warehouse->name, $row['warehouse_name']);
        $this->assertSame('5.000', $row['qty']);
        $this->assertSame('10.000', $row['safety_qty']);

        // 近 7 天趋势：今天 in=100 / out=30 / direct=5（DIRECT_OUT 不计入 in/out）
        $this->assertCount(7, $data['trend']);
        $today = $data['trend'][6];
        $this->assertSame(now()->toDateString(), $today['date']);
        $this->assertSame('100.000', $today['in_qty']);
        $this->assertSame('30.000', $today['out_qty']);
        $this->assertSame('5.000', $today['direct_qty']);

        // 我负责的活跃项目
        $this->assertCount(1, $data['my_projects']);
        $this->assertSame('PRJ-DASH-1', $data['my_projects'][0]['code']);
        $this->assertSame('RUNNING', $data['my_projects'][0]['status']);
        $this->assertSame('进行中', $data['my_projects'][0]['status_label']);
    }

    public function test_summary_scoped_by_accessible_warehouses(): void
    {
        $w1 = $this->makeWarehouse();
        $w2 = $this->makeWarehouse();
        $this->actingAsRole('warehouse', [(int) $w1->id]);

        InboundOrder::query()->create([
            'order_no' => 'IN20261130002', 'type' => 'PURCHASE',
            'warehouse_id' => $w2->id, 'status' => 'DRAFT',
        ]);

        $data = $this->assertOkData($this->apiGet('/api/v1/dashboard/summary'));

        // w2 的待确认入库单不在 w1 用户口径内
        $this->assertSame(0, $data['pending_inbound_count']);
    }
}
