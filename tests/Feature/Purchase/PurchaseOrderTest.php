<?php

declare(strict_types=1);

namespace Tests\Feature\Purchase;

use App\Enums\BomItemSource;
use App\Enums\PurchaseStatus;
use App\Models\Material;
use App\Models\Project;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Supplier;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ApiTestHelpers;
use Tests\TestCase;

/**
 * 采购单 CRUD 与状态机（《开发要求》4.4，docs/CONVENTIONS.md 4.2）。
 *
 * DRAFT → ORDERED → PARTIAL → RECEIVED；DRAFT/ORDERED 可 CANCELLED。
 */
class PurchaseOrderTest extends TestCase
{
    use ApiTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_purchase_role_can_create_draft_order_with_items(): void
    {
        $this->actingAsRole('purchase');

        $supplier = Supplier::factory()->create();
        $project = Project::factory()->create();
        $material = Material::factory()->create(['code' => 'MAT-PO-1', 'unit' => 'PCS']);

        $data = $this->assertOkData($this->apiPost('/api/v1/purchase-orders', [
            'supplier_id' => $supplier->id,
            'project_id' => $project->id,
            'expected_at' => '2026-12-31',
            'remark' => '首批采购',
            'items' => [
                ['material_id' => $material->id, 'qty' => '10.000', 'unit_price' => '12.345', 'source' => 'PURCHASE'],
            ],
        ]));

        $this->assertStringStartsWith('PO', $data['order_no']);
        $this->assertSame('DRAFT', $data['status']);
        $this->assertSame('草稿', $data['status_label']);
        $this->assertSame($supplier->name, $data['supplier_name']);
        $this->assertSame($project->name, $data['project_name']);
        $this->assertTrue($data['is_editable']);
        $this->assertFalse($data['can_receive']);
        $this->assertSame(1, $data['items_count']);
        $this->assertSame('10.000', $data['ordered_qty']);
        $this->assertSame('0.000', $data['received_qty']);
        $this->assertSame('10.000', $data['outstanding_qty']);

        $item = $data['items'][0];
        $this->assertSame('MAT-PO-1', $item['material_code']);
        $this->assertSame('PCS', $item['unit']);
        // 单价按 DECIMAL(14,2) 落库
        $this->assertSame('12.35', $item['unit_price']);
        $this->assertSame('123.50', $item['amount']);
        $this->assertSame('10.000', $item['unreceived_qty']);
        $this->assertSame(BomItemSource::PURCHASE->value, $item['source']);

        $this->assertDatabaseHas('purchase_order', ['order_no' => $data['order_no'], 'status' => 'DRAFT']);
    }

    public function test_draft_can_be_ordered_and_then_becomes_readonly(): void
    {
        $this->actingAsRole('purchase');

        $material = Material::factory()->create();
        $order = $this->makeOrder($material, PurchaseStatus::DRAFT);

        $data = $this->assertOkData($this->apiPut("/api/v1/purchase-orders/{$order->id}", [
            'status' => PurchaseStatus::ORDERED->value,
            'remark' => '已下单',
            'items' => [['material_id' => $material->id, 'qty' => '20.000']],
        ]));

        $this->assertSame('ORDERED', $data['status']);
        $this->assertNotNull($data['ordered_at']);
        $this->assertTrue($data['can_receive']);
        $this->assertFalse($data['is_editable']);
        $this->assertSame('20.000', $data['ordered_qty']);

        // 非草稿态不可再改
        $this->assertBusinessCode(40900, $this->apiPut("/api/v1/purchase-orders/{$order->id}", ['remark' => '再改一次']));

        // 也不能直接跳到 RECEIVED（校验层先拦截：状态只能是 DRAFT/ORDERED）
        $this->assertBusinessCode(40001, $this->apiPut("/api/v1/purchase-orders/{$order->id}", [
            'status' => PurchaseStatus::RECEIVED->value,
        ]));
    }

    public function test_cancel_rules_follow_state_machine(): void
    {
        $this->actingAsRole('purchase');

        $material = Material::factory()->create();
        $draft = $this->makeOrder($material, PurchaseStatus::DRAFT);
        $ordered = $this->makeOrder($material, PurchaseStatus::ORDERED);
        $partial = $this->makeOrder($material, PurchaseStatus::PARTIAL);

        $this->assertOkData($this->apiPost("/api/v1/purchase-orders/{$draft->id}/cancel", ['remark' => '需求取消']));
        $this->assertSame('CANCELLED', $draft->refresh()->status->value);

        $this->assertOkData($this->apiPost("/api/v1/purchase-orders/{$ordered->id}/cancel", []));
        $this->assertSame('CANCELLED', $ordered->refresh()->status->value);

        // 已发生到货不可取消
        $this->assertBusinessCode(40900, $this->apiPost("/api/v1/purchase-orders/{$partial->id}/cancel", []));
        $this->assertSame('PARTIAL', $partial->refresh()->status->value);
    }

    public function test_list_supports_all_documented_filters(): void
    {
        $this->actingAsRole('purchase');

        $supplierA = Supplier::factory()->create(['code' => 'SUP-A']);
        $supplierB = Supplier::factory()->create(['code' => 'SUP-B']);
        $projectA = Project::factory()->create();
        $material = Material::factory()->create();

        $match = $this->makeOrder($material, PurchaseStatus::ORDERED, ['supplier_id' => $supplierA->id, 'project_id' => $projectA->id]);
        $match->forceFill(['created_at' => '2026-05-10 09:00:00'])->save();

        $other = $this->makeOrder($material, PurchaseStatus::DRAFT, ['supplier_id' => $supplierB->id]);
        $other->forceFill(['created_at' => '2026-07-10 09:00:00'])->save();

        // keyword
        $data = $this->assertOkData($this->apiGet('/api/v1/purchase-orders', ['keyword' => $match->order_no]));
        $this->assertSame(1, $data['total']);
        $this->assertSame($match->order_no, $data['list'][0]['order_no']);

        // status
        $data = $this->assertOkData($this->apiGet('/api/v1/purchase-orders', ['status' => 'DRAFT']));
        $this->assertSame(1, $data['total']);
        $this->assertSame($other->order_no, $data['list'][0]['order_no']);

        // supplier_id + project_id
        $data = $this->assertOkData($this->apiGet('/api/v1/purchase-orders', [
            'supplier_id' => $supplierA->id,
            'project_id' => $projectA->id,
        ]));
        $this->assertSame(1, $data['total']);

        // 时间范围
        $data = $this->assertOkData($this->apiGet('/api/v1/purchase-orders', [
            'start_date' => '2026-05-01',
            'end_date' => '2026-05-31',
        ]));
        $this->assertSame(1, $data['total']);
        $this->assertSame($match->order_no, $data['list'][0]['order_no']);

        // 分页结构 + 列表行的冗余名称与行数
        $data = $this->assertOkData($this->apiGet('/api/v1/purchase-orders', ['page' => 1, 'size' => 1]));
        $this->assertSame(2, $data['total']);
        $this->assertSame(1, $data['size']);
        $this->assertArrayHasKey('supplier_name', $data['list'][0]);
        $this->assertArrayHasKey('created_by_name', $data['list'][0]);
        $this->assertSame(1, $data['list'][0]['items_count']);
    }

    public function test_show_returns_order_detail_with_items(): void
    {
        $this->actingAsRole('purchase');

        $material = Material::factory()->create(['code' => 'MAT-SHOW']);
        $order = $this->makeOrder($material, PurchaseStatus::PARTIAL);

        $data = $this->assertOkData($this->apiGet("/api/v1/purchase-orders/{$order->id}"));

        $this->assertSame($order->order_no, $data['order_no']);
        $this->assertSame('PARTIAL', $data['status']);
        $this->assertTrue($data['can_receive']);
        $this->assertFalse($data['can_cancel']);
        $this->assertSame('10.000', $data['ordered_qty']);
        $this->assertSame('4.000', $data['received_qty']);
        $this->assertSame('6.000', $data['outstanding_qty']);
        $this->assertSame('100.00', $data['amount']);
        $this->assertSame(1, $data['items_count']);
        $this->assertSame('MAT-SHOW', $data['items'][0]['material_code']);
        $this->assertSame('6.000', $data['items'][0]['unreceived_qty']);
    }

    public function test_unknown_order_returns_40400_and_role_without_permission_40300(): void
    {
        $this->actingAsRole('purchase');
        $this->assertBusinessCode(40400, $this->apiGet('/api/v1/purchase-orders/999999'));

        $this->actingAsRole('warehouse');
        $this->assertBusinessCode(40300, $this->apiGet('/api/v1/purchase-orders'));
    }

    private function makeOrder(Material $material, PurchaseStatus $status, array $attributes = []): PurchaseOrder
    {
        $order = PurchaseOrder::query()->create([
            'order_no' => 'PO-TEST-'.strtoupper(uniqid()),
            'supplier_id' => $attributes['supplier_id'] ?? Supplier::factory()->create()->id,
            'project_id' => $attributes['project_id'] ?? null,
            'status' => $status->value,
            'ordered_at' => $status === PurchaseStatus::DRAFT ? null : now()->toDateString(),
            'created_by' => null,
        ]);

        PurchaseOrderItem::query()->create([
            'order_id' => $order->id,
            'material_id' => $material->id,
            'qty' => '10.000',
            'received_qty' => $status === PurchaseStatus::PARTIAL ? '4.000' : '0.000',
            'unit_price' => '10.00',
            'source' => BomItemSource::WAREHOUSE->value,
        ]);

        return $order;
    }
}
