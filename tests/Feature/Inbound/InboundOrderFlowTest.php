<?php

declare(strict_types=1);

namespace Tests\Feature\Inbound;

use App\Enums\InboundStatus;
use App\Models\InboundOrder;
use App\Models\Inventory;
use App\Models\InventoryTxn;
use App\Models\Material;
use App\Models\Project;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ApiTestHelpers;
use Tests\TestCase;

/**
 * 入库单全流程测试（§7.3 / §7.4）：状态机 DRAFT→CONFIRMED|CANCELLED、
 * PURCHASE/RETURN_IN/ADJUST_IN 对应 biz_type、重复确认 40900、跨仓库 40301、确认后对账一致。
 */
class InboundOrderFlowTest extends TestCase
{
    use ApiTestHelpers, RefreshDatabase;

    private Warehouse $warehouse;

    private Material $material;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);

        $this->warehouse = $this->makeWarehouse();
        $this->material = Material::factory()->create();
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'type' => 'PURCHASE',
            'warehouse_id' => $this->warehouse->id,
            'supplier_id' => Supplier::factory()->create()->id,
            'remark' => '测试入库',
            'items' => [
                ['material_id' => $this->material->id, 'qty' => '10', 'unit_price' => '5.50'],
            ],
        ], $overrides);
    }

    private function makeOrderInOtherWarehouse(): InboundOrder
    {
        $other = $this->makeWarehouse();

        return InboundOrder::query()->create([
            'order_no' => 'IN-TEST-'.uniqid(),
            'type' => 'PURCHASE',
            'warehouse_id' => $other->id,
            'status' => InboundStatus::DRAFT->value,
            'operator_id' => User::factory()->create()->id,
        ]);
    }

    public function test_store_creates_draft_with_generated_order_no(): void
    {
        $this->actingAsRole('warehouse', [$this->warehouse->id]);

        $data = $this->assertOkData($this->apiPost('/api/v1/inbound-orders', $this->payload()));

        $this->assertStringStartsWith('IN', $data['order_no']);
        $this->assertSame('DRAFT', $data['status']);
        $this->assertSame('草稿', $data['status_label']);
        $this->assertSame('10.000', $data['items'][0]['qty']);
        $this->assertSame('55.00', $data['items'][0]['amount']);
        $this->assertSame('10.000', $data['total_qty']);
        // 草稿不动库存
        $this->assertNull(Inventory::findByKeys($this->material->id, $this->warehouse->id));
    }

    public function test_update_draft_replaces_items(): void
    {
        $this->actingAsRole('warehouse', [$this->warehouse->id]);
        $id = $this->assertOkData($this->apiPost('/api/v1/inbound-orders', $this->payload()))['id'];

        $payload = $this->payload();
        $payload['items'] = [['material_id' => $this->material->id, 'qty' => '25.5']];
        $data = $this->assertOkData($this->apiPut("/api/v1/inbound-orders/{$id}", $payload));

        $this->assertCount(1, $data['items']);
        $this->assertSame('25.500', $data['items'][0]['qty']);
    }

    public function test_confirm_purchase_writes_inventory_and_purchase_in_txn(): void
    {
        $this->actingAsRole('warehouse', [$this->warehouse->id]);
        $created = $this->assertOkData($this->apiPost('/api/v1/inbound-orders', $this->payload()));

        $data = $this->assertOkData($this->apiPost("/api/v1/inbound-orders/{$created['id']}/confirm"));

        $this->assertSame('CONFIRMED', $data['status']);
        $this->assertSame('10.000', Inventory::findByKeys($this->material->id, $this->warehouse->id)->qty);

        $txn = InventoryTxn::query()->where('biz_no', $created['order_no'])->first();
        $this->assertNotNull($txn);
        $this->assertSame('PURCHASE_IN', $txn->biz_type->value);
        $this->assertSame('10.000', $txn->change_qty);
        $this->assertSame('0.000', $txn->before_qty);
        $this->assertSame('10.000', $txn->after_qty);

        // 确认后 inventory 与 inventory_txn 对账一致
        $this->artisan('inventory:reconcile')->assertExitCode(0);
    }

    public function test_confirm_is_idempotent_repeated_confirm_40900(): void
    {
        $this->actingAsRole('warehouse', [$this->warehouse->id]);
        $id = $this->assertOkData($this->apiPost('/api/v1/inbound-orders', $this->payload()))['id'];

        $this->assertOkData($this->apiPost("/api/v1/inbound-orders/{$id}/confirm"));
        $this->assertBusinessCode(40900, $this->apiPost("/api/v1/inbound-orders/{$id}/confirm"));

        // 库存未被重复累加
        $this->assertSame('10.000', Inventory::findByKeys($this->material->id, $this->warehouse->id)->qty);
        $this->assertSame(1, InventoryTxn::query()->where('biz_type', 'PURCHASE_IN')->count());
    }

    public function test_return_in_maps_to_return_biz_type_and_requires_project(): void
    {
        $this->actingAsRole('warehouse', [$this->warehouse->id]);

        // 退库入库未关联项目 → 40001（中文校验消息）
        $response = $this->apiPost('/api/v1/inbound-orders', $this->payload(['type' => 'RETURN_IN']));
        $this->assertBusinessCode(40001, $response);
        $this->assertSame('退库入库必须关联项目', $response->json('msg'));

        $project = Project::factory()->create();
        $data = $this->assertOkData($this->apiPost('/api/v1/inbound-orders', $this->payload([
            'type' => 'RETURN_IN',
            'project_id' => $project->id,
        ])));
        $this->assertStringStartsWith('RN', $data['order_no']);

        $this->assertOkData($this->apiPost("/api/v1/inbound-orders/{$data['id']}/confirm"));

        $txn = InventoryTxn::query()->where('biz_no', $data['order_no'])->first();
        $this->assertSame('RETURN', $txn->biz_type->value);
        $this->assertSame($project->id, $txn->project_id);
    }

    public function test_adjust_in_maps_to_adjust_biz_type(): void
    {
        $this->actingAsRole('warehouse', [$this->warehouse->id]);
        $data = $this->assertOkData($this->apiPost('/api/v1/inbound-orders', $this->payload(['type' => 'ADJUST_IN'])));
        $this->assertOkData($this->apiPost("/api/v1/inbound-orders/{$data['id']}/confirm"));

        $this->assertSame('ADJUST', InventoryTxn::query()->where('biz_no', $data['order_no'])->first()->biz_type->value);
    }

    public function test_state_machine_illegal_transitions_40900(): void
    {
        $this->actingAsRole('warehouse', [$this->warehouse->id]);
        $id = $this->assertOkData($this->apiPost('/api/v1/inbound-orders', $this->payload()))['id'];

        // 草稿可作废
        $data = $this->assertOkData($this->apiPost("/api/v1/inbound-orders/{$id}/cancel", ['remark' => '录错']));
        $this->assertSame('CANCELLED', $data['status']);

        // 已作废：确认/作废/修改都是非法流转
        $this->assertBusinessCode(40900, $this->apiPost("/api/v1/inbound-orders/{$id}/confirm"));
        $this->assertBusinessCode(40900, $this->apiPost("/api/v1/inbound-orders/{$id}/cancel"));
        $this->assertBusinessCode(40900, $this->apiPut("/api/v1/inbound-orders/{$id}", $this->payload()));

        // 已确认：不可作废、不可修改
        $id2 = $this->assertOkData($this->apiPost('/api/v1/inbound-orders', $this->payload()))['id'];
        $this->assertOkData($this->apiPost("/api/v1/inbound-orders/{$id2}/confirm"));
        $this->assertBusinessCode(40900, $this->apiPost("/api/v1/inbound-orders/{$id2}/cancel"));
        $this->assertBusinessCode(40900, $this->apiPut("/api/v1/inbound-orders/{$id2}", $this->payload()));
    }

    public function test_store_validation_chinese_messages(): void
    {
        $this->actingAsRole('warehouse', [$this->warehouse->id]);

        $response = $this->apiPost('/api/v1/inbound-orders', ['type' => 'PURCHASE', 'warehouse_id' => $this->warehouse->id, 'items' => []]);
        $this->assertBusinessCode(40001, $response);
        $this->assertSame('入库明细不能为空', $response->json('msg'));

        $response = $this->apiPost('/api/v1/inbound-orders', $this->payload([
            'items' => [['material_id' => $this->material->id, 'qty' => '0']],
        ]));
        $this->assertBusinessCode(40001, $response);
        $this->assertSame('入库数量必须大于 0', $response->json('msg'));
    }

    public function test_cross_warehouse_forbidden_40301(): void
    {
        $this->actingAsRole('warehouse', [$this->warehouse->id]);
        $foreign = $this->makeOrderInOtherWarehouse();

        // 列表不可见（accessibleWarehouseIds 过滤）
        $data = $this->assertOkData($this->apiGet('/api/v1/inbound-orders'));
        $this->assertSame(0, $data['total']);

        // 详情 / 确认 / 作废 → 40301
        $this->assertBusinessCode(40301, $this->apiGet("/api/v1/inbound-orders/{$foreign->id}"));
        $this->assertBusinessCode(40301, $this->apiPost("/api/v1/inbound-orders/{$foreign->id}/confirm"));
        $this->assertBusinessCode(40301, $this->apiPost("/api/v1/inbound-orders/{$foreign->id}/cancel"));

        // 创建到无权限仓库 → warehouse.access 中间件 40301
        $this->assertBusinessCode(40301, $this->apiPost('/api/v1/inbound-orders', $this->payload([
            'warehouse_id' => $foreign->warehouse_id,
        ])));
    }

    public function test_index_filters(): void
    {
        $this->actingAsRole('warehouse', [$this->warehouse->id]);
        $a = $this->assertOkData($this->apiPost('/api/v1/inbound-orders', $this->payload()));
        $this->assertOkData($this->apiPost('/api/v1/inbound-orders', $this->payload(['type' => 'ADJUST_IN'])));

        $data = $this->assertOkData($this->apiGet('/api/v1/inbound-orders', ['status' => 'DRAFT']));
        $this->assertSame(2, $data['total']);

        $data = $this->assertOkData($this->apiGet('/api/v1/inbound-orders', ['type' => 'ADJUST_IN']));
        $this->assertSame(1, $data['total']);

        $data = $this->assertOkData($this->apiGet('/api/v1/inbound-orders', ['keyword' => $a['order_no']]));
        $this->assertSame(1, $data['total']);
        $this->assertSame($a['order_no'], $data['list'][0]['order_no']);
    }
}
