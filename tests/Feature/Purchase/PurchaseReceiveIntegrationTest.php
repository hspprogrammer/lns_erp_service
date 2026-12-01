<?php

declare(strict_types=1);

namespace Tests\Feature\Purchase;

use App\Enums\BizType;
use App\Enums\BomItemSource;
use App\Enums\InboundStatus;
use App\Enums\InboundType;
use App\Enums\PurchaseStatus;
use App\Models\InboundOrder;
use App\Models\Inventory;
use App\Models\InventoryTxn;
use App\Models\Material;
use App\Models\Project;
use App\Models\ProjectMaterialSummary;
use App\Models\PurchaseOrderItem;
use App\Models\Supplier;
use App\Models\Warehouse;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ApiTestHelpers;
use Tests\TestCase;

/**
 * 采购到货真链路集成测试（docs/CONVENTIONS.md 7.2 / 7.3）：不 mock。
 *
 * WAREHOUSE：建供应商(API) → 建采购单(API) → PUT 下单 → 到货部分/补齐，
 * 断言自动入库单 CONFIRMED、inventory 增量、PURCHASE_IN 流水链连续、received_qty 累计、
 * 状态 PARTIAL → RECEIVED，最后 inventory:reconcile --warehouse 对账通过。
 * DIRECT：直发不动 inventory、DIRECT_OUT 流水 warehouse_id 为 NULL、direct_qty 同步累计。
 */
class PurchaseReceiveIntegrationTest extends TestCase
{
    use ApiTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_warehouse_receive_real_chain_partial_then_received(): void
    {
        $warehouse = Warehouse::factory()->rawType()->create();
        $this->actingAsRole('purchase', [$warehouse->id]);

        // 供应商走 API（purchase 角色持 supplier.create）
        $supplier = $this->assertOkData($this->apiPost('/api/v1/suppliers', [
            'code' => 'SUP-IT-001',
            'name' => '集成测试供应商',
        ]));

        $matA = Material::factory()->create();
        $matB = Material::factory()->create();

        // 采购单：2 行物料，source=WAREHOUSE，默认 DRAFT
        $order = $this->assertOkData($this->apiPost('/api/v1/purchase-orders', [
            'supplier_id' => $supplier['id'],
            'items' => [
                ['material_id' => $matA->id, 'qty' => '10', 'unit_price' => '9.90', 'source' => BomItemSource::WAREHOUSE->value],
                ['material_id' => $matB->id, 'qty' => '10', 'unit_price' => '5.00', 'source' => BomItemSource::WAREHOUSE->value],
            ],
        ]));
        $this->assertSame('DRAFT', $order['status']);
        $orderId = $order['id'];

        // 下单：DRAFT → ORDERED
        $order = $this->assertOkData($this->apiPut("/api/v1/purchase-orders/{$orderId}", [
            'status' => PurchaseStatus::ORDERED->value,
        ]));
        $this->assertSame('ORDERED', $order['status']);

        // 第一次到货：物料 A 部分到货 6/10
        $data = $this->assertOkData($this->apiPost("/api/v1/purchase-orders/{$orderId}/receive", [
            'mode' => 'WAREHOUSE',
            'warehouse_id' => $warehouse->id,
            'items' => [['material_id' => $matA->id, 'qty' => '6.000']],
        ]));
        $this->assertSame('PARTIAL', $data['purchase_order']['status']);
        $this->assertSame($warehouse->id, $data['warehouse_id']);

        // 自动生成入库单：CONFIRMED、type=PURCHASE、purchase_order_id 关联正确
        $inbound = InboundOrder::query()->findOrFail($data['inbound_order_id']);
        $this->assertSame(InboundStatus::CONFIRMED->value, $inbound->status->value);
        $this->assertSame(InboundType::PURCHASE->value, $inbound->type->value);
        $this->assertSame($orderId, (int) $inbound->purchase_order_id);
        $this->assertSame($warehouse->id, (int) $inbound->warehouse_id);
        $this->assertSame((int) $supplier['id'], (int) $inbound->supplier_id);
        $this->assertNotNull($inbound->confirmed_at);

        // inventory.qty 增加量正确：A=6，B 未到货无行
        $this->assertSame('6.000', Inventory::findByKeys($matA->id, $warehouse->id)->qty);
        $this->assertNull(Inventory::findByKeys($matB->id, $warehouse->id));

        // PURCHASE_IN 流水：biz_no=入库单号，before/after 正确
        $txn = InventoryTxn::query()->where('biz_no', $inbound->order_no)->sole();
        $this->assertSame(BizType::PURCHASE_IN->value, $txn->biz_type->value);
        $this->assertSame('0.000', $txn->before_qty);
        $this->assertSame('6.000', $txn->after_qty);
        $this->assertSame('6.000', $txn->change_qty);

        // received_qty 累计：A=6，B=0；采购单 PARTIAL
        $this->assertSame('6.000', $this->itemReceivedQty($orderId, $matA->id));
        $this->assertSame('0.000', $this->itemReceivedQty($orderId, $matB->id));
        $this->assertDatabaseHas('purchase_order', ['id' => $orderId, 'status' => PurchaseStatus::PARTIAL->value]);

        // 第二次到货：A 补齐 4 + B 全到 10 → RECEIVED
        $data = $this->assertOkData($this->apiPost("/api/v1/purchase-orders/{$orderId}/receive", [
            'mode' => 'WAREHOUSE',
            'warehouse_id' => $warehouse->id,
            'items' => [
                ['material_id' => $matA->id, 'qty' => '4.000'],
                ['material_id' => $matB->id, 'qty' => '10.000'],
            ],
        ]));
        $this->assertSame('RECEIVED', $data['purchase_order']['status']);
        $this->assertSame('20.000', $data['purchase_order']['received_qty']);
        $this->assertDatabaseHas('purchase_order', ['id' => $orderId, 'status' => PurchaseStatus::RECEIVED->value]);

        // 库存终值与流水链连续性（上一条 after == 下一条 before）
        $this->assertSame('10.000', Inventory::findByKeys($matA->id, $warehouse->id)->qty);
        $this->assertSame('10.000', Inventory::findByKeys($matB->id, $warehouse->id)->qty);
        $this->assertTxnChainContinuous($matA->id, $warehouse->id, ['6.000', '10.000']);
        $this->assertTxnChainContinuous($matB->id, $warehouse->id, ['10.000']);

        // received_qty 终值
        $this->assertSame('10.000', $this->itemReceivedQty($orderId, $matA->id));
        $this->assertSame('10.000', $this->itemReceivedQty($orderId, $matB->id));

        // 两次到货各生成一张入库单
        $this->assertSame(2, InboundOrder::query()->where('purchase_order_id', $orderId)->count());

        // 对账通过（PURCHASE_IN 属 AFFECTING_BIZ_TYPES，流水求和 == inventory.qty）
        $this->artisan('inventory:reconcile', ['--warehouse' => (string) $warehouse->id])->assertExitCode(0);
    }

    public function test_direct_receive_real_chain_skips_inventory_and_accumulates_direct_qty(): void
    {
        $this->actingAsRole('purchase');

        $project = Project::factory()->create();
        $material = Material::factory()->create();
        $supplier = Supplier::factory()->create();

        $order = $this->assertOkData($this->apiPost('/api/v1/purchase-orders', [
            'supplier_id' => $supplier->id,
            'project_id' => $project->id,
            'items' => [['material_id' => $material->id, 'qty' => '8', 'unit_price' => '3.50', 'source' => BomItemSource::PURCHASE->value]],
        ]));
        $orderId = $order['id'];

        $order = $this->assertOkData($this->apiPut("/api/v1/purchase-orders/{$orderId}", [
            'status' => PurchaseStatus::ORDERED->value,
        ]));
        $this->assertSame('ORDERED', $order['status']);

        // 第一次直发 5/8
        $data = $this->assertOkData($this->apiPost("/api/v1/purchase-orders/{$orderId}/receive", [
            'mode' => 'DIRECT',
            'items' => [['material_id' => $material->id, 'qty' => '5.000']],
        ]));
        $this->assertSame('DIRECT', $data['mode']);
        $this->assertSame($project->id, $data['project_id']);
        $this->assertNull($data['inbound_order_id']);
        $this->assertSame('PARTIAL', $data['purchase_order']['status']);

        // 直发不动 inventory：全程无库存行
        $this->assertSame(0, Inventory::query()->count());

        // DIRECT_OUT 流水：warehouse_id 为 NULL，计入项目
        $txn = InventoryTxn::query()->where('biz_no', $order['order_no'])->sole();
        $this->assertSame(BizType::DIRECT_OUT->value, $txn->biz_type->value);
        $this->assertNull($txn->warehouse_id);
        $this->assertSame($project->id, $txn->project_id);
        $this->assertSame('-5.000', $txn->change_qty);
        $this->assertSame('0.000', $txn->before_qty);
        $this->assertSame('0.000', $txn->after_qty);

        // sync 队列下 direct_qty 同步累计
        $summary = ProjectMaterialSummary::query()
            ->where('project_id', $project->id)
            ->where('material_id', $material->id)
            ->sole();
        $this->assertSame('5.000', $summary->direct_qty);
        $this->assertSame('0.000', $summary->issued_qty);

        // 补齐 3/8 → RECEIVED，direct_qty 增至 8
        $data = $this->assertOkData($this->apiPost("/api/v1/purchase-orders/{$orderId}/receive", [
            'mode' => 'DIRECT',
            'items' => [['material_id' => $material->id, 'qty' => '3.000']],
        ]));
        $this->assertSame('RECEIVED', $data['purchase_order']['status']);
        $this->assertSame('8.000', $this->itemReceivedQty($orderId, $material->id));
        $this->assertSame('8.000', $summary->refresh()->direct_qty);
        $this->assertSame('8.000', $summary->totalConsumed());
        $this->assertSame(0, Inventory::query()->count());
        $this->assertSame(2, InventoryTxn::query()->where('biz_type', BizType::DIRECT_OUT->value)->count());

        // 无影响库存的流水，对账仍应通过
        $this->artisan('inventory:reconcile')->assertExitCode(0);
    }

    private function itemReceivedQty(int $orderId, int $materialId): string
    {
        /** @var PurchaseOrderItem $item */
        $item = PurchaseOrderItem::query()
            ->where('order_id', $orderId)
            ->where('material_id', $materialId)
            ->sole();

        return $item->received_qty;
    }

    /**
     * 断言某物料在某仓库的 PURCHASE_IN 流水链连续（上一条 after == 下一条 before）。
     *
     * @param  list<string>  $expectedAfter
     */
    private function assertTxnChainContinuous(int $materialId, int $warehouseId, array $expectedAfter): void
    {
        $txns = InventoryTxn::query()
            ->where('material_id', $materialId)
            ->where('warehouse_id', $warehouseId)
            ->orderBy('id')
            ->get();

        $this->assertSame($expectedAfter, $txns->pluck('after_qty')->all());
        $this->assertSame('0.000', $txns->first()->before_qty);

        $previousAfter = null;

        foreach ($txns as $txn) {
            $this->assertSame(BizType::PURCHASE_IN->value, $txn->biz_type->value);

            if ($previousAfter !== null) {
                $this->assertSame($previousAfter, $txn->before_qty, '流水 before/after 不连续');
            }

            $previousAfter = $txn->after_qty;
        }
    }
}
