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
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InboundOrderService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\Concerns\ApiTestHelpers;
use Tests\TestCase;

/**
 * 采购到货登记（《开发要求》5.4，docs/CONVENTIONS.md 7.2 / 7.3）。
 *
 * 覆盖：直发计入 direct_qty 且不动 inventory、WAREHOUSE 走 A 组契约、
 * 超量到货被拒、越权仓库 40301、状态机推进 PARTIAL/RECEIVED。
 */
class PurchaseReceiveTest extends TestCase
{
    use ApiTestHelpers, RefreshDatabase;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_direct_receive_writes_direct_out_and_consumption_without_touching_inventory(): void
    {
        $this->actingAsRole('purchase');

        $project = Project::factory()->create();
        $material = Material::factory()->create();
        $order = $this->makeOrder($material, '10.000', PurchaseStatus::ORDERED, $project->id);

        $data = $this->assertOkData($this->apiPost("/api/v1/purchase-orders/{$order->id}/receive", [
            'mode' => 'DIRECT',
            'items' => [['material_id' => $material->id, 'qty' => '6.000']],
        ]));

        $this->assertSame('DIRECT', $data['mode']);
        $this->assertSame($project->id, $data['project_id']);
        $this->assertNull($data['inbound_order_id']);
        $this->assertSame('PARTIAL', $data['purchase_order']['status']);
        $this->assertSame('部分到货', $data['purchase_order']['status_label']);
        $this->assertSame('6.000', $data['purchase_order']['items'][0]['received_qty']);
        $this->assertSame('6.000', $data['purchase_order']['received_qty']);
        $this->assertSame('4.000', $data['received_items'][0]['unreceived_qty']);

        // 直发不动 inventory：一行库存都不产生
        $this->assertSame(0, Inventory::query()->count());

        $txn = InventoryTxn::query()->sole();
        $this->assertSame(BizType::DIRECT_OUT->value, $txn->biz_type->value);
        $this->assertSame('-6.000', $txn->change_qty);
        $this->assertSame('0.000', $txn->before_qty);
        $this->assertSame('0.000', $txn->after_qty);
        $this->assertNull($txn->warehouse_id);
        $this->assertSame($order->order_no, $txn->biz_no);
        $this->assertSame($project->id, $txn->project_id);

        // direct_qty 计入项目消耗（UpdateProjectConsumption 同步执行），净消耗不受影响
        $summary = ProjectMaterialSummary::query()
            ->where('project_id', $project->id)
            ->where('material_id', $material->id)
            ->sole();

        $this->assertSame('6.000', $summary->direct_qty);
        $this->assertSame('0.000', $summary->issued_qty);
        $this->assertSame('0.000', $summary->net_consumed);
        $this->assertSame('6.000', $summary->totalConsumed());

        // 剩余量到货 → 全部到货
        $data = $this->assertOkData($this->apiPost("/api/v1/purchase-orders/{$order->id}/receive", [
            'mode' => 'DIRECT',
            'items' => [['purchase_order_item_id' => $order->items()->first()->id, 'qty' => '4.000']],
        ]));

        $this->assertSame('RECEIVED', $data['purchase_order']['status']);
        $this->assertSame('10.000', $summary->refresh()->direct_qty);
        $this->assertSame('10.000', $summary->totalConsumed());
        $this->assertSame(0, Inventory::query()->count());
        $this->assertSame(2, InventoryTxn::query()->count());
    }

    public function test_direct_receive_falls_back_to_purchase_order_project(): void
    {
        $this->actingAsRole('purchase');

        $project = Project::factory()->create();
        $material = Material::factory()->create();
        $order = $this->makeOrder($material, '5.000', PurchaseStatus::ORDERED, $project->id);

        // 请求体不带 project_id → 回退采购单自身的 project_id
        $data = $this->assertOkData($this->apiPost("/api/v1/purchase-orders/{$order->id}/receive", [
            'mode' => 'DIRECT',
            'items' => [['material_id' => $material->id, 'qty' => '5.000']],
        ]));

        $this->assertSame($project->id, $data['project_id']);
        $this->assertSame($project->id, InventoryTxn::query()->sole()->project_id);
    }

    public function test_direct_receive_without_any_project_is_rejected(): void
    {
        $this->actingAsRole('purchase');

        $material = Material::factory()->create();
        $order = $this->makeOrder($material, '5.000', PurchaseStatus::ORDERED, null);

        $this->assertBusinessCode(40001, $this->apiPost("/api/v1/purchase-orders/{$order->id}/receive", [
            'mode' => 'DIRECT',
            'items' => [['material_id' => $material->id, 'qty' => '1.000']],
        ]));

        $this->assertSame(0, InventoryTxn::query()->count());
        $this->assertSame('0.000', $order->items()->first()->refresh()->received_qty);
    }

    public function test_direct_receive_is_rejected_when_feature_disabled(): void
    {
        $this->actingAsRole('purchase');
        config(['wms.features.direct_delivery' => false]);

        $project = Project::factory()->create();
        $material = Material::factory()->create();
        $order = $this->makeOrder($material, '5.000', PurchaseStatus::ORDERED, $project->id);

        $this->assertBusinessCode(40900, $this->apiPost("/api/v1/purchase-orders/{$order->id}/receive", [
            'mode' => 'DIRECT',
            'project_id' => $project->id,
            'items' => [['material_id' => $material->id, 'qty' => '1.000']],
        ]));

        $this->assertSame(0, InventoryTxn::query()->count());
    }

    public function test_warehouse_receive_calls_inbound_contract_and_accumulates_received_qty(): void
    {
        $user = $this->actingAsRole('purchase');
        $warehouse = Warehouse::factory()->rawType()->create();
        $user->warehouses()->sync([$warehouse->id]);

        $material = Material::factory()->create();
        $order = $this->makeOrder($material, '10.000', PurchaseStatus::ORDERED, null);

        $inbound = InboundOrder::query()->create([
            'order_no' => 'IN-TEST-0001',
            'type' => InboundType::PURCHASE->value,
            'warehouse_id' => $warehouse->id,
            'status' => InboundStatus::CONFIRMED->value,
            'supplier_id' => $order->supplier_id,
            'purchase_order_id' => $order->id,
            'operator_id' => $user->id,
            'confirmed_by' => $user->id,
            'confirmed_at' => now(),
        ]);

        // A 组契约按签名 mock（docs/CONVENTIONS.md 7.2），只断言 C 组传参与回写
        $mock = Mockery::mock(InboundOrderService::class);
        $mock->shouldReceive('createFromPurchase')
            ->once()
            ->with(
                Mockery::on(static fn ($po): bool => $po instanceof PurchaseOrder && (int) $po->id === (int) $order->id),
                Mockery::on(static function (array $lines) use ($material): bool {
                    return count($lines) === 1
                        && (int) $lines[0]['material_id'] === (int) $material->id
                        && $lines[0]['qty'] === '6.000'
                        && $lines[0]['unit_price'] === '9.90';
                }),
                $warehouse->id,
                Mockery::on(static fn ($u): bool => $u instanceof User && (int) $u->id === (int) $user->id),
            )
            ->andReturn($inbound);

        $this->app->instance(InboundOrderService::class, $mock);

        $data = $this->assertOkData($this->apiPost("/api/v1/purchase-orders/{$order->id}/receive", [
            'mode' => 'WAREHOUSE',
            'warehouse_id' => $warehouse->id,
            'items' => [['material_id' => $material->id, 'qty' => '6.000', 'unit_price' => '9.90']],
        ]));

        $this->assertSame('WAREHOUSE', $data['mode']);
        $this->assertSame($warehouse->id, $data['warehouse_id']);
        $this->assertSame($inbound->id, $data['inbound_order_id']);
        $this->assertSame('IN-TEST-0001', $data['inbound_order_no']);
        $this->assertSame('PARTIAL', $data['purchase_order']['status']);
        $this->assertSame('6.000', $data['purchase_order']['items'][0]['received_qty']);
        $this->assertSame('9.90', $data['purchase_order']['items'][0]['unit_price']);

        // 库存与流水由 A 组契约负责，C 组不越界写库存
        $this->assertSame(0, Inventory::query()->count());
        $this->assertSame(0, InventoryTxn::query()->count());
        $this->assertSame('6.000', $order->items()->first()->refresh()->received_qty);
    }

    public function test_over_receipt_is_rejected(): void
    {
        $this->actingAsRole('purchase');

        $warehouse = Warehouse::factory()->rawType()->create();
        $material = Material::factory()->create();
        $order = $this->makeOrder($material, '10.000', PurchaseStatus::ORDERED, null);

        // 单次超量
        $this->assertBusinessCode(40900, $this->apiPost("/api/v1/purchase-orders/{$order->id}/receive", [
            'mode' => 'WAREHOUSE',
            'warehouse_id' => $warehouse->id,
            'items' => [['material_id' => $material->id, 'qty' => '10.001']],
        ]));

        // 同一次请求内多行累计超量
        $this->assertBusinessCode(40900, $this->apiPost("/api/v1/purchase-orders/{$order->id}/receive", [
            'mode' => 'WAREHOUSE',
            'warehouse_id' => $warehouse->id,
            'items' => [
                ['material_id' => $material->id, 'qty' => '6.000'],
                ['material_id' => $material->id, 'qty' => '6.000'],
            ],
        ]));

        $this->assertSame('0.000', $order->items()->first()->refresh()->received_qty);
        $this->assertSame(PurchaseStatus::ORDERED->value, $order->refresh()->status->value);
    }

    public function test_receive_requires_ordered_status(): void
    {
        $this->actingAsRole('purchase');

        $warehouse = Warehouse::factory()->rawType()->create();
        $material = Material::factory()->create();
        $draft = $this->makeOrder($material, '10.000', PurchaseStatus::DRAFT, null);

        $this->assertBusinessCode(40900, $this->apiPost("/api/v1/purchase-orders/{$draft->id}/receive", [
            'mode' => 'WAREHOUSE',
            'warehouse_id' => $warehouse->id,
            'items' => [['material_id' => $material->id, 'qty' => '1.000']],
        ]));
    }

    public function test_receive_into_unauthorized_warehouse_returns_40301(): void
    {
        $user = $this->actingAsRole('purchase');

        $allowed = Warehouse::factory()->rawType()->create(['code' => 'WH-MINE']);
        $forbidden = Warehouse::factory()->rawType()->create(['code' => 'WH-OTHER']);
        $user->warehouses()->sync([$allowed->id]);

        $material = Material::factory()->create();
        $order = $this->makeOrder($material, '10.000', PurchaseStatus::ORDERED, null);

        $this->assertBusinessCode(40301, $this->apiPost("/api/v1/purchase-orders/{$order->id}/receive", [
            'mode' => 'WAREHOUSE',
            'warehouse_id' => $forbidden->id,
            'items' => [['material_id' => $material->id, 'qty' => '1.000']],
        ]));

        $this->assertSame('0.000', $order->items()->first()->refresh()->received_qty);
    }

    public function test_receive_item_must_belong_to_the_order(): void
    {
        $this->actingAsRole('purchase');

        $material = Material::factory()->create();
        $other = Material::factory()->create();
        $order = $this->makeOrder($material, '10.000', PurchaseStatus::ORDERED, null);

        $this->assertBusinessCode(40400, $this->apiPost("/api/v1/purchase-orders/{$order->id}/receive", [
            'mode' => 'DIRECT',
            'project_id' => Project::factory()->create()->id,
            'items' => [['material_id' => $other->id, 'qty' => '1.000']],
        ]));
    }

    private function makeOrder(Material $material, string $qty, PurchaseStatus $status, ?int $projectId): PurchaseOrder
    {
        $order = PurchaseOrder::query()->create([
            'order_no' => sprintf('PO-TEST-%04d', ++$this->seq),
            'supplier_id' => Supplier::factory()->create()->id,
            'project_id' => $projectId,
            'status' => $status->value,
            'ordered_at' => $status === PurchaseStatus::DRAFT ? null : now()->toDateString(),
        ]);

        PurchaseOrderItem::query()->create([
            'order_id' => $order->id,
            'material_id' => $material->id,
            'qty' => $qty,
            'received_qty' => '0.000',
            'unit_price' => '10.00',
            'source' => $projectId === null ? BomItemSource::WAREHOUSE->value : BomItemSource::PURCHASE->value,
        ]);

        return $order;
    }
}
