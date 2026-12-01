<?php

declare(strict_types=1);

namespace Tests\Feature\ReturnOrder;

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
 * 退库单全流程测试（§7.3 / §7.4）：良品 RETURN(related_txn_id→原 OUT 流水)、报废 SCRAP 不动库存、
 * 累计退库不超累计出库（超量 40900）、重复确认 40900、跨仓库 40301、确认后对账一致。
 */
class ReturnOrderFlowTest extends TestCase
{
    use ApiTestHelpers, RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    /**
     * 构造：仓库 + 物料（库存 100）+ RUNNING 项目 + EFFECTIVE BOM + 一张已确认领料单。
     *
     * @return array{warehouse: Warehouse, material: Material, project: Project, bom: BomVersion, outbound: OutboundOrder}
     */
    private function makeContext(string $issuedQty = '10', string $stock = '100'): array
    {
        $warehouse = $this->makeWarehouse();
        $material = Material::factory()->create();
        $project = Project::factory()->running()->create();
        $bom = BomVersion::factory()->effective()->forProject($project)->create();
        BomItem::factory()->forVersion($bom)->forMaterial($material)->qty('1000')->create();

        app(InventoryService::class)->increase($material->id, $warehouse->id, $stock);

        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');

        $outboundService = app(OutboundOrderService::class);
        $outbound = $outboundService->store([
            'project_id' => $project->id,
            'warehouse_id' => $warehouse->id,
            'bom_version_id' => $bom->id,
            'items' => [['material_id' => $material->id, 'apply_qty' => $issuedQty]],
        ], $this->admin);
        $outboundService->submit($outbound->id, $this->admin);
        $outboundService->approve($outbound->id, $this->admin);
        $outbound = $outboundService->confirm($outbound->id, $this->admin);

        return compact('warehouse', 'material', 'project', 'bom') + ['outbound' => $outbound];
    }

    /**
     * @param  array<string, mixed>  $ctx
     * @return array<string, mixed>
     */
    private function returnPayload(array $ctx, string $good = '6', string $scrap = '2', array $overrides = []): array
    {
        return array_merge([
            'project_id' => $ctx['project']->id,
            'warehouse_id' => $ctx['warehouse']->id,
            'outbound_order_id' => $ctx['outbound']->id,
            'remark' => '测试退库',
            'items' => [
                ['material_id' => $ctx['material']->id, 'good_qty' => $good, 'scrap_qty' => $scrap],
            ],
        ], $overrides);
    }

    public function test_confirm_good_return_and_scrap(): void
    {
        $ctx = $this->makeContext('10', '100');
        $this->actingAsRole('warehouse', [$ctx['warehouse']->id]);

        $data = $this->assertOkData($this->apiPost('/api/v1/return-orders', $this->returnPayload($ctx)));
        $this->assertStringStartsWith('RT', $data['order_no']);
        $this->assertSame('DRAFT', $data['status']);
        $this->assertSame('8.000', $data['items'][0]['qty']); // qty = good + scrap
        $this->assertSame('8.000', $data['total_qty']);
        $id = $data['id'];

        $data = $this->assertOkData($this->apiPost("/api/v1/return-orders/{$id}/confirm"));
        $this->assertSame('CONFIRMED', $data['status']);

        // 良品 6 回库存：100 − 10 + 6 = 96
        $this->assertSame('96.000', Inventory::findByKeys($ctx['material']->id, $ctx['warehouse']->id)->qty);

        $outTxn = InventoryTxn::query()
            ->where('biz_type', 'OUT')->where('biz_no', $ctx['outbound']->order_no)
            ->where('material_id', $ctx['material']->id)->first();

        // 良品 RETURN 流水：change +6，related_txn_id 指向原 OUT 流水
        $returnTxn = InventoryTxn::query()->where('biz_type', 'RETURN')->where('biz_no', $data['order_no'])->first();
        $this->assertSame('6.000', $returnTxn->change_qty);
        $this->assertSame($outTxn->id, $returnTxn->related_txn_id);
        $this->assertSame($ctx['project']->id, $returnTxn->project_id);

        // 报废 SCRAP 流水：change −2，不动库存（before=after=0）
        $scrapTxn = InventoryTxn::query()->where('biz_type', 'SCRAP')->where('biz_no', $data['order_no'])->first();
        $this->assertSame('-2.000', $scrapTxn->change_qty);
        $this->assertSame('0.000', $scrapTxn->before_qty);
        $this->assertSame('0.000', $scrapTxn->after_qty);

        // sync 队列：消耗汇总已更新
        $this->assertDatabaseHas('project_material_summary', [
            'project_id' => $ctx['project']->id,
            'material_id' => $ctx['material']->id,
            'issued_qty' => '10.000',
            'returned_qty' => '6.000',
            'scrap_qty' => '2.000',
        ]);

        // 重复确认 → 40900，且不重复入库
        $this->assertBusinessCode(40900, $this->apiPost("/api/v1/return-orders/{$id}/confirm"));
        $this->assertSame('96.000', Inventory::findByKeys($ctx['material']->id, $ctx['warehouse']->id)->qty);

        // 确认后对账一致
        $this->artisan('inventory:reconcile')->assertExitCode(0);
    }

    public function test_over_return_rejected_40900(): void
    {
        $ctx = $this->makeContext('10', '100');
        $this->actingAsRole('warehouse', [$ctx['warehouse']->id]);

        // 第一次退 8（良 6 + 废 2）
        $first = $this->assertOkData($this->apiPost('/api/v1/return-orders', $this->returnPayload($ctx)));
        $this->assertOkData($this->apiPost("/api/v1/return-orders/{$first['id']}/confirm"));

        // 第二次再退 3 → 累计 11 > 累计出库 10 → 40900
        $second = $this->assertOkData($this->apiPost('/api/v1/return-orders', $this->returnPayload($ctx, '3', '0')));
        $response = $this->apiPost("/api/v1/return-orders/{$second['id']}/confirm");
        $this->assertBusinessCode(40900, $response);
        $this->assertStringContainsString('退库超量', $response->json('msg'));

        // 库存与流水无变化
        $this->assertSame('96.000', Inventory::findByKeys($ctx['material']->id, $ctx['warehouse']->id)->qty);
        $this->assertSame(1, InventoryTxn::query()->where('biz_type', 'RETURN')->count());
        $this->assertSame('DRAFT', $second['status']);

        // 恰好退满剩余额度（2）→ 允许
        $third = $this->assertOkData($this->apiPost('/api/v1/return-orders', $this->returnPayload($ctx, '2', '0')));
        $this->assertOkData($this->apiPost("/api/v1/return-orders/{$third['id']}/confirm"));
        $this->assertSame('98.000', Inventory::findByKeys($ctx['material']->id, $ctx['warehouse']->id)->qty);
    }

    public function test_single_return_exceeding_out_total_rejected(): void
    {
        $ctx = $this->makeContext('5', '100');
        $this->actingAsRole('warehouse', [$ctx['warehouse']->id]);

        $data = $this->assertOkData($this->apiPost('/api/v1/return-orders', $this->returnPayload($ctx, '6', '0')));
        $this->assertBusinessCode(40900, $this->apiPost("/api/v1/return-orders/{$data['id']}/confirm"));
    }

    public function test_unlinked_return_uses_latest_project_out_txn(): void
    {
        $ctx = $this->makeContext('4', '100');

        // 第二张领料单再领 6
        $service = app(OutboundOrderService::class);
        $second = $service->store([
            'project_id' => $ctx['project']->id,
            'warehouse_id' => $ctx['warehouse']->id,
            'bom_version_id' => $ctx['bom']->id,
            'items' => [['material_id' => $ctx['material']->id, 'apply_qty' => '6']],
        ], $this->admin);
        $service->submit($second->id, $this->admin);
        $service->approve($second->id, $this->admin);
        $second = $service->confirm($second->id, $this->admin);

        $this->actingAsRole('warehouse', [$ctx['warehouse']->id]);

        // 不关联领料单（遗留项 3）→ related_txn_id 取项目该物料最近一条 OUT
        $data = $this->assertOkData($this->apiPost('/api/v1/return-orders', $this->returnPayload($ctx, '2', '0', [
            'outbound_order_id' => null,
        ])));
        $this->assertOkData($this->apiPost("/api/v1/return-orders/{$data['id']}/confirm"));

        $latestOut = InventoryTxn::query()
            ->where('biz_type', 'OUT')->where('biz_no', $second->order_no)
            ->where('material_id', $ctx['material']->id)->first();
        $returnTxn = InventoryTxn::query()->where('biz_type', 'RETURN')->where('biz_no', $data['order_no'])->first();

        $this->assertSame($latestOut->id, $returnTxn->related_txn_id);
        // 100 − 4 − 6 + 2 = 92
        $this->assertSame('92.000', Inventory::findByKeys($ctx['material']->id, $ctx['warehouse']->id)->qty);
    }

    public function test_validation_and_source_outbound_rules(): void
    {
        $ctx = $this->makeContext('10', '100');
        $this->actingAsRole('warehouse', [$ctx['warehouse']->id]);

        // 良品 + 报废 = 0 → 40001
        $this->assertBusinessCode(40001, $this->apiPost('/api/v1/return-orders', $this->returnPayload($ctx, '0', '0')));

        // 关联未确认的领料单 → 40900
        $draftOut = app(OutboundOrderService::class)->store([
            'project_id' => $ctx['project']->id,
            'warehouse_id' => $ctx['warehouse']->id,
            'items' => [['material_id' => $ctx['material']->id, 'apply_qty' => '1']],
        ], $this->admin);
        $this->assertBusinessCode(40900, $this->apiPost('/api/v1/return-orders', $this->returnPayload($ctx, '1', '0', [
            'outbound_order_id' => $draftOut->id,
        ])));

        // 关联其他项目的领料单 → 40001
        $otherProject = Project::factory()->running()->create();
        $otherOut = app(OutboundOrderService::class)->store([
            'project_id' => $otherProject->id,
            'warehouse_id' => $ctx['warehouse']->id,
            'items' => [['material_id' => $ctx['material']->id, 'apply_qty' => '1']],
        ], $this->admin);
        $this->assertBusinessCode(40001, $this->apiPost('/api/v1/return-orders', $this->returnPayload($ctx, '1', '0', [
            'outbound_order_id' => $otherOut->id,
        ])));
    }

    public function test_cancel_and_illegal_transitions_40900(): void
    {
        $ctx = $this->makeContext('10', '100');
        $this->actingAsRole('warehouse', [$ctx['warehouse']->id]);

        $data = $this->assertOkData($this->apiPost('/api/v1/return-orders', $this->returnPayload($ctx)));
        $id = $data['id'];

        // 草稿可修改
        $payload = $this->returnPayload($ctx, '5', '1');
        $data = $this->assertOkData($this->apiPut("/api/v1/return-orders/{$id}", $payload));
        $this->assertSame('6.000', $data['items'][0]['qty']);

        // 取消 → CANCELLED；重复取消 / 确认已取消 → 40900
        $data = $this->assertOkData($this->apiPost("/api/v1/return-orders/{$id}/cancel", ['remark' => '不退了']));
        $this->assertSame('CANCELLED', $data['status']);
        $this->assertBusinessCode(40900, $this->apiPost("/api/v1/return-orders/{$id}/cancel"));
        $this->assertBusinessCode(40900, $this->apiPost("/api/v1/return-orders/{$id}/confirm"));
        $this->assertBusinessCode(40900, $this->apiPut("/api/v1/return-orders/{$id}", $payload));

        // 已确认不可取消
        $data2 = $this->assertOkData($this->apiPost('/api/v1/return-orders', $this->returnPayload($ctx, '2', '0')));
        $this->assertOkData($this->apiPost("/api/v1/return-orders/{$data2['id']}/confirm"));
        $this->assertBusinessCode(40900, $this->apiPost("/api/v1/return-orders/{$data2['id']}/cancel"));

        $this->assertSame('92.000', Inventory::findByKeys($ctx['material']->id, $ctx['warehouse']->id)->qty);
    }

    public function test_cross_warehouse_forbidden_40301_and_list_filters(): void
    {
        $ctx = $this->makeContext('10', '100');

        $data = $this->assertOkData((function () use ($ctx) {
            $this->actingAsRole('warehouse', [$ctx['warehouse']->id]);

            return $this->apiPost('/api/v1/return-orders', $this->returnPayload($ctx));
        })());
        $id = $data['id'];

        // 只授权其他仓库的用户
        $outsider = $this->actingAsRole('warehouse', [$this->makeWarehouse()->id]);
        $outsider->givePermissionTo(['return.view', 'return.confirm', 'return.create', 'return.cancel']);
        $this->actingAs($outsider, 'sanctum');

        $this->assertBusinessCode(40301, $this->apiGet("/api/v1/return-orders/{$id}"));
        $this->assertBusinessCode(40301, $this->apiPost("/api/v1/return-orders/{$id}/confirm"));
        $this->assertBusinessCode(40301, $this->apiPost('/api/v1/return-orders', $this->returnPayload($ctx)));

        // 列表不可见（accessibleWarehouseIds 过滤）
        $list = $this->assertOkData($this->apiGet('/api/v1/return-orders'));
        $this->assertSame(0, $list['total']);

        // 授权用户可见 + project_id / outbound_order_id / status 过滤
        $this->actingAsRole('warehouse', [$ctx['warehouse']->id]);
        $list = $this->assertOkData($this->apiGet('/api/v1/return-orders', ['project_id' => $ctx['project']->id]));
        $this->assertSame(1, $list['total']);
        $this->assertSame($ctx['project']->name, $list['list'][0]['project_name']);
        $this->assertArrayHasKey('warehouse_name', $list['list'][0]);
        $this->assertArrayHasKey('created_by_name', $list['list'][0]);
        $this->assertArrayHasKey('confirmed_by_name', $list['list'][0]);

        $list = $this->assertOkData($this->apiGet('/api/v1/return-orders', ['outbound_order_id' => $ctx['outbound']->id]));
        $this->assertSame(1, $list['total']);

        $list = $this->assertOkData($this->apiGet('/api/v1/return-orders', ['outbound_order_id' => $ctx['outbound']->id + 1000]));
        $this->assertSame(0, $list['total']);

        $list = $this->assertOkData($this->apiGet('/api/v1/return-orders', ['status' => 'CONFIRMED']));
        $this->assertSame(0, $list['total']);
    }
}
