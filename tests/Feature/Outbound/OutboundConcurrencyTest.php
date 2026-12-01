<?php

declare(strict_types=1);

namespace Tests\Feature\Outbound;

use App\Exceptions\BusinessException;
use App\Models\BomItem;
use App\Models\BomVersion;
use App\Models\Inventory;
use App\Models\InventoryTxn;
use App\Models\Material;
use App\Models\OutboundOrder;
use App\Models\Project;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InventoryService;
use App\Services\OutboundOrderService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ApiTestHelpers;
use Tests\TestCase;

/**
 * 并发扣减测试（§7.4：并发扣减只成功一单）。
 *
 * 采用约定允许的「顺序断言 + 行锁验证」：两张各需全部剩余库存的已审批领料单，
 * 第一单确认成功后库存归 0，第二单确认必须 40900（InventoryService 事务内
 * lockForUpdate 行锁 + 余额复检保证），且流水只有一笔、inventory 与流水对账一致。
 */
class OutboundConcurrencyTest extends TestCase
{
    use ApiTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_only_one_order_succeeds_when_stock_covers_single_order(): void
    {
        $warehouse = $this->makeWarehouse();
        $material = Material::factory()->create();
        $project = Project::factory()->running()->create();
        $bom = BomVersion::factory()->effective()->forProject($project)->create();
        BomItem::factory()->forVersion($bom)->forMaterial($material)->qty('1000')->create();

        // 期初库存 5，两张单各要领 5：只够一单
        app(InventoryService::class)->increase($material->id, $warehouse->id, '5');

        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $service = app(OutboundOrderService::class);
        $orderA = $this->makeApprovedOrder($service, $admin, $project, $bom, $warehouse, $material);
        $orderB = $this->makeApprovedOrder($service, $admin, $project, $bom, $warehouse, $material);

        // 第一单成功
        $service->confirm($orderA->id, $admin);

        // 第二单必须失败（行锁 + 余额复检）
        try {
            $service->confirm($orderB->id, $admin);
            $this->fail('第二单确认应当因库存不足被拒绝');
        } catch (BusinessException $e) {
            $this->assertSame(40900, $e->getCode());
            $this->assertStringContainsString('库存不足', $e->getMessage());
        }

        // 只成功一单：库存恰好为 0、只有一笔 OUT 流水、B 单仍为 APPROVED
        $inventory = Inventory::findByKeys($material->id, $warehouse->id);
        $this->assertSame('0.000', $inventory->qty);
        $this->assertSame(1, InventoryTxn::query()->where('biz_type', 'OUT')->count());
        $this->assertSame('APPROVED', $orderB->fresh()->status->value);
        $this->assertSame('CONFIRMED', $orderA->fresh()->status->value);

        // 行锁验证：每次成功扣减 version+1（期初 increase 1 次 + 确认扣减 1 次）
        $this->assertSame(2, (int) $inventory->version);

        // 确认后 inventory 与 inventory_txn 对账一致
        $this->artisan('inventory:reconcile')->assertExitCode(0);
    }

    public function test_interleaved_adjust_and_confirm_keeps_ledger_consistent(): void
    {
        $warehouse = $this->makeWarehouse();
        $material = Material::factory()->create();
        $project = Project::factory()->running()->create();
        $bom = BomVersion::factory()->effective()->forProject($project)->create();
        BomItem::factory()->forVersion($bom)->forMaterial($material)->qty('1000')->create();

        $service = app(InventoryService::class);
        $service->increase($material->id, $warehouse->id, '10');

        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $outbound = app(OutboundOrderService::class);
        $order = $this->makeApprovedOrder($outbound, $admin, $project, $bom, $warehouse, $material, '10');

        // 模拟并发窗口：确认前库存被调整扣走 → 确认必须失败且无双写
        $service->adjust($material->id, $warehouse->id, '-10', ['remark' => '并发调整']);

        try {
            $outbound->confirm($order->id, $admin);
            $this->fail('库存已被并发调整扣走，确认应当失败');
        } catch (BusinessException $e) {
            $this->assertSame(40900, $e->getCode());
        }

        $this->assertSame('0.000', Inventory::findByKeys($material->id, $warehouse->id)->qty);
        $this->assertSame(0, InventoryTxn::query()->where('biz_type', 'OUT')->count());
        $this->assertSame('APPROVED', $order->fresh()->status->value);
        $this->artisan('inventory:reconcile')->assertExitCode(0);
    }

    private function makeApprovedOrder(
        OutboundOrderService $service,
        User $user,
        Project $project,
        BomVersion $bom,
        Warehouse $warehouse,
        Material $material,
        string $qty = '5',
    ): OutboundOrder {
        $order = $service->store([
            'project_id' => $project->id,
            'warehouse_id' => $warehouse->id,
            'bom_version_id' => $bom->id,
            'items' => [['material_id' => $material->id, 'apply_qty' => $qty]],
        ], $user);
        $service->submit($order->id, $user);

        return $service->approve($order->id, $user, true);
    }
}
