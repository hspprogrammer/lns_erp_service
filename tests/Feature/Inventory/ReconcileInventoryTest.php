<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Models\Inventory;
use App\Models\Material;
use App\Models\Warehouse;
use App\Services\InventoryService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\ApiTestHelpers;
use Tests\TestCase;

/**
 * 对账命令测试（§7.3 / §7.4）：口径 AFFECTING_BIZ_TYPES、差异退出码非 0、--fix、--warehouse、
 * 以及「单据确认后 inventory 与 inventory_txn 对账一致」。
 */
class ReconcileInventoryTest extends TestCase
{
    use ApiTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_reconcile_consistent_exit_zero(): void
    {
        $w = $this->makeWarehouse();
        $m = Material::factory()->create();
        $service = app(InventoryService::class);
        $service->increase($m->id, $w->id, '80');
        $service->decrease($m->id, $w->id, '30');

        $this->artisan('inventory:reconcile')
            ->expectsOutputToContain('一致')
            ->assertExitCode(0);
    }

    public function test_reconcile_detects_diff_exit_nonzero_and_fix(): void
    {
        $w = $this->makeWarehouse();
        $m = Material::factory()->create();
        app(InventoryService::class)->increase($m->id, $w->id, '80');

        // 人为打破双写：只改冗余汇总，不写流水
        DB::table('inventory')
            ->where('material_id', $m->id)
            ->where('warehouse_id', $w->id)
            ->update(['qty' => '999.000']);

        $this->artisan('inventory:reconcile')
            ->expectsOutputToContain($m->code)
            ->assertExitCode(1);

        // --fix：以流水为准修复，仍报告差异（退出码非 0）
        $this->artisan('inventory:reconcile', ['--fix' => true])
            ->expectsOutputToContain('修复')
            ->assertExitCode(1);

        $this->assertSame('80.000', Inventory::findByKeys($m->id, $w->id)->qty);

        // 修复后对账一致
        $this->artisan('inventory:reconcile')->assertExitCode(0);
    }

    public function test_reconcile_ignores_non_affecting_types_and_warehouse_option(): void
    {
        $w1 = $this->makeWarehouse();
        $w2 = $this->makeWarehouse();
        $m = Material::factory()->create();
        $service = app(InventoryService::class);
        $service->increase($m->id, $w1->id, '10');
        $service->increase($m->id, $w2->id, '20');

        // SCRAP / DIRECT_OUT 不参与对账：打破 w1 后按仓库过滤只查 w2 → 仍一致
        DB::table('inventory')->where('warehouse_id', $w1->id)->update(['qty' => '999.000']);

        $this->artisan('inventory:reconcile', ['--warehouse' => (string) $w2->id])->assertExitCode(0);
        $this->artisan('inventory:reconcile', ['--warehouse' => (string) $w1->id])->assertExitCode(1);

        // 报废流水不影响对账口径
        DB::table('inventory')->where('warehouse_id', $w1->id)->update(['qty' => '10.000']);
        $service->recordScrap($m->id, $w1->id, '4', ['project_id' => null]);
        $this->artisan('inventory:reconcile')->assertExitCode(0);
    }

    public function test_reconcile_endpoint_returns_diff_list(): void
    {
        $w = $this->makeWarehouse();
        $m = Material::factory()->create();
        app(InventoryService::class)->increase($m->id, $w->id, '5');
        DB::table('inventory')->where('warehouse_id', $w->id)->update(['qty' => '6.000']);

        $this->actingAsRole('admin');

        $data = $this->assertOkData($this->apiGet('/api/v1/inventory/reconcile'));
        $this->assertSame(1, $data['diff_count']);
        $this->assertSame('6.000', $data['diffs'][0]['inventory_qty']);
        $this->assertSame('5.000', $data['diffs'][0]['txn_qty']);
        $this->assertSame('1.000', $data['diffs'][0]['diff_qty']);
        $this->assertSame($m->code, $data['diffs'][0]['material_code']);
    }
}
