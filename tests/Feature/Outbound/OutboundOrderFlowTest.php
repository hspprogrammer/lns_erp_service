<?php

declare(strict_types=1);

namespace Tests\Feature\Outbound;

use App\Enums\ProjectStatus;
use App\Jobs\UpdateProjectConsumption;
use App\Models\BomItem;
use App\Models\BomVersion;
use App\Models\Inventory;
use App\Models\InventoryTxn;
use App\Models\Material;
use App\Models\Project;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InventoryService;
use App\Services\ReturnOrderService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\ApiTestHelpers;
use Tests\TestCase;

/**
 * 领料出库单全流程测试（§7.3 / §7.4）：状态机、exceed/allow_exceed 放行、
 * 确认逐行 decrease(OUT) + 消耗 Job、库存不足 40900、重复确认 40900、跨仓库 40301、对账一致。
 */
class OutboundOrderFlowTest extends TestCase
{
    use ApiTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    /**
     * @return array{warehouse: Warehouse, material: Material, project: Project, bom: BomVersion}
     */
    private function makeContext(string $bomQty = '10', string $stock = '100'): array
    {
        $warehouse = $this->makeWarehouse();
        $material = Material::factory()->create();
        $project = Project::factory()->running()->create();
        $bom = BomVersion::factory()->effective()->forProject($project)->create();
        BomItem::factory()->forVersion($bom)->forMaterial($material)->qty($bomQty)->create();
        app(InventoryService::class)->increase($material->id, $warehouse->id, $stock);

        return ['warehouse' => $warehouse, 'material' => $material, 'project' => $project, 'bom' => $bom];
    }

    /**
     * @param  array<string, mixed>  $ctx
     * @return array<string, mixed>
     */
    private function storePayload(array $ctx, string $applyQty = '4', array $overrides = []): array
    {
        return array_merge([
            'project_id' => $ctx['project']->id,
            'warehouse_id' => $ctx['warehouse']->id,
            'bom_version_id' => $ctx['bom']->id,
            'remark' => '测试领料',
            'items' => [
                ['material_id' => $ctx['material']->id, 'apply_qty' => $applyQty],
            ],
        ], $overrides);
    }

    /**
     * 走完整审批链创建一张指定状态的领料单，返回单据 data。
     *
     * @param  array<string, mixed>  $ctx
     * @return array<string, mixed>
     */
    private function makeOrderAtStatus(string $status, array $ctx, string $applyQty = '4'): array
    {
        $this->actingAsRole('admin');
        $data = $this->assertOkData($this->apiPost('/api/v1/outbound-orders', $this->storePayload($ctx, $applyQty)));

        if ($status === 'DRAFT') {
            return $data;
        }

        $data = $this->assertOkData($this->apiPost("/api/v1/outbound-orders/{$data['id']}/submit"));
        if ($status === 'SUBMITTED') {
            return $data;
        }

        $data = $this->assertOkData($this->apiPost("/api/v1/outbound-orders/{$data['id']}/approve", ['allow_exceed' => true]));
        if ($status === 'APPROVED') {
            return $data;
        }

        return $this->assertOkData($this->apiPost("/api/v1/outbound-orders/{$data['id']}/confirm"));
    }

    public function test_full_flow_draft_submit_approve_confirm(): void
    {
        $ctx = $this->makeContext('10', '100');

        // 设计角色创建并提交
        $this->actingAsRole('elec_design', [$ctx['warehouse']->id]);
        $data = $this->assertOkData($this->apiPost('/api/v1/outbound-orders', $this->storePayload($ctx)));
        $this->assertStringStartsWith('OB', $data['order_no']);
        $this->assertSame('DRAFT', $data['status']);
        $this->assertSame(0, $data['items'][0]['exceed']);
        $this->assertNotNull($data['items'][0]['bom_item_id']);
        $this->assertSame($ctx['bom']->id, $data['bom_version_id']);
        $id = $data['id'];

        $data = $this->assertOkData($this->apiPost("/api/v1/outbound-orders/{$id}/submit"));
        $this->assertSame('SUBMITTED', $data['status']);
        $this->assertNotNull($data['submitted_at']);

        // admin 审批（outbound.approve 仅 admin 持有）
        $admin = $this->actingAsRole('admin');
        $data = $this->assertOkData($this->apiPost("/api/v1/outbound-orders/{$id}/approve"));
        $this->assertSame('APPROVED', $data['status']);
        $this->assertSame($admin->id, $data['approver_id']);

        // 仓库确认出库
        $this->actingAsRole('warehouse', [$ctx['warehouse']->id]);
        $data = $this->assertOkData($this->apiPost("/api/v1/outbound-orders/{$id}/confirm"));
        $this->assertSame('CONFIRMED', $data['status']);
        $this->assertSame('4.000', $data['items'][0]['actual_qty']);

        // 库存扣减 + OUT 流水（biz_no=order_no、project_id、bom_version_id）
        $this->assertSame('96.000', Inventory::findByKeys($ctx['material']->id, $ctx['warehouse']->id)->qty);
        $txn = InventoryTxn::query()->where('biz_no', $data['order_no'])->first();
        $this->assertSame('OUT', $txn->biz_type->value);
        $this->assertSame('-4.000', $txn->change_qty);
        $this->assertSame($ctx['project']->id, $txn->project_id);
        $this->assertSame($ctx['bom']->id, $txn->bom_version_id);

        // sync 队列下消耗汇总已落库
        $this->assertDatabaseHas('project_material_summary', [
            'project_id' => $ctx['project']->id,
            'material_id' => $ctx['material']->id,
            'issued_qty' => '4.000',
        ]);

        // 确认后对账一致
        $this->artisan('inventory:reconcile')->assertExitCode(0);
    }

    public function test_confirm_dispatches_consumption_job_after_commit(): void
    {
        Queue::fake();
        $ctx = $this->makeContext('10', '100');
        $data = $this->makeOrderAtStatus('APPROVED', $ctx, '4');

        $this->actingAsRole('admin');
        $this->assertOkData($this->apiPost("/api/v1/outbound-orders/{$data['id']}/confirm"));

        Queue::assertPushed(UpdateProjectConsumption::class, function (UpdateProjectConsumption $job) use ($ctx): bool {
            return $job->projectId === $ctx['project']->id
                && ($job->deltas[$ctx['material']->id]['issued'] ?? null) === '4.000'
                && $job->afterCommit === true;
        });
    }

    public function test_illegal_transitions_40900(): void
    {
        $ctx = $this->makeContext();
        $draft = $this->makeOrderAtStatus('DRAFT', $ctx);
        $this->actingAsRole('admin');

        // 草稿不可直接审批 / 确认 / 驳回
        $this->assertBusinessCode(40900, $this->apiPost("/api/v1/outbound-orders/{$draft['id']}/approve", ['allow_exceed' => true]));
        $this->assertBusinessCode(40900, $this->apiPost("/api/v1/outbound-orders/{$draft['id']}/confirm"));
        $this->assertBusinessCode(40900, $this->apiPost("/api/v1/outbound-orders/{$draft['id']}/reject"));

        $submitted = $this->makeOrderAtStatus('SUBMITTED', $ctx);
        // 待审批不可确认 / 重复提交
        $this->assertBusinessCode(40900, $this->apiPost("/api/v1/outbound-orders/{$submitted['id']}/confirm"));
        $this->assertBusinessCode(40900, $this->apiPost("/api/v1/outbound-orders/{$submitted['id']}/submit"));

        $confirmed = $this->makeOrderAtStatus('CONFIRMED', $ctx);
        // 已确认：提交/审批/确认/取消全部非法
        $this->assertBusinessCode(40900, $this->apiPost("/api/v1/outbound-orders/{$confirmed['id']}/submit"));
        $this->assertBusinessCode(40900, $this->apiPost("/api/v1/outbound-orders/{$confirmed['id']}/approve", ['allow_exceed' => true]));
        $this->assertBusinessCode(40900, $this->apiPost("/api/v1/outbound-orders/{$confirmed['id']}/confirm")); // 重复确认幂等
        $this->assertBusinessCode(40900, $this->apiPost("/api/v1/outbound-orders/{$confirmed['id']}/cancel"));
        $this->assertBusinessCode(40900, $this->apiPut("/api/v1/outbound-orders/{$confirmed['id']}", [
            'warehouse_id' => $ctx['warehouse']->id,
            'items' => [['material_id' => $ctx['material']->id, 'apply_qty' => '1']],
        ]));

        // 重复确认未多扣库存：100 − 4（仅 CONFIRMED 单扣减，draft/submitted 不扣）
        $this->assertSame('96.000', Inventory::findByKeys($ctx['material']->id, $ctx['warehouse']->id)->qty);
    }

    public function test_reject_returns_to_draft(): void
    {
        $ctx = $this->makeContext();
        $submitted = $this->makeOrderAtStatus('SUBMITTED', $ctx);
        $this->actingAsRole('admin');

        $data = $this->assertOkData($this->apiPost("/api/v1/outbound-orders/{$submitted['id']}/reject", ['remark' => '数量存疑']));
        $this->assertSame('DRAFT', $data['status']);

        // 驳回后可再次提交
        $this->assertOkData($this->apiPost("/api/v1/outbound-orders/{$submitted['id']}/submit"));
    }

    public function test_exceed_requires_allow_exceed_on_approve(): void
    {
        $ctx = $this->makeContext('10', '100');
        $this->actingAsRole('admin');

        // apply 15 > 剩余可领 10 → exceed=1
        $data = $this->assertOkData($this->apiPost('/api/v1/outbound-orders', $this->storePayload($ctx, '15')));
        $this->assertSame(1, $data['items'][0]['exceed']);
        $this->assertTrue($data['has_exceed']);
        $id = $data['id'];

        $this->assertOkData($this->apiPost("/api/v1/outbound-orders/{$id}/submit"));

        // 未放行 → 40900
        $response = $this->apiPost("/api/v1/outbound-orders/{$id}/approve");
        $this->assertBusinessCode(40900, $response);
        $this->assertStringContainsString('超出剩余可领', $response->json('msg'));

        // allow_exceed=true 放行
        $data = $this->assertOkData($this->apiPost("/api/v1/outbound-orders/{$id}/approve", ['allow_exceed' => true]));
        $this->assertSame('APPROVED', $data['status']);
        $this->assertSame(1, $data['allow_exceed']);

        $this->assertOkData($this->apiPost("/api/v1/outbound-orders/{$id}/confirm"));
        $this->assertSame('85.000', Inventory::findByKeys($ctx['material']->id, $ctx['warehouse']->id)->qty);
    }

    public function test_remaining_considers_confirmed_issues_and_returns(): void
    {
        $ctx = $this->makeContext('10', '100');
        $this->actingAsRole('admin');

        // 第一单确认领 4 → 剩余可领 6
        $first = $this->makeOrderAtStatus('CONFIRMED', $ctx, '4');

        $data = $this->assertOkData($this->apiPost('/api/v1/outbound-orders', $this->storePayload($ctx, '6')));
        $this->assertSame(0, $data['items'][0]['exceed']);

        // 再领 7 > 6 → exceed=1
        $data = $this->assertOkData($this->apiPost('/api/v1/outbound-orders', $this->storePayload($ctx, '7')));
        $this->assertSame(1, $data['items'][0]['exceed']);

        // 退库 2（良品）→ 剩余可领回到 8
        $returnSvc = app(ReturnOrderService::class);
        $return = $returnSvc->store([
            'project_id' => $ctx['project']->id,
            'warehouse_id' => $ctx['warehouse']->id,
            'outbound_order_id' => $first['id'],
            'items' => [['material_id' => $ctx['material']->id, 'good_qty' => '2', 'scrap_qty' => '0']],
        ], User::find($this->actingAsRole('admin')->id));
        $returnSvc->confirm($return->id, User::find($return->operator_id));

        $data = $this->assertOkData($this->apiPost('/api/v1/outbound-orders', $this->storePayload($ctx, '8')));
        $this->assertSame(0, $data['items'][0]['exceed']);
        $data = $this->assertOkData($this->apiPost('/api/v1/outbound-orders', $this->storePayload($ctx, '8.001')));
        $this->assertSame(1, $data['items'][0]['exceed']);
    }

    public function test_confirm_insufficient_stock_40900_and_no_side_effect(): void
    {
        $ctx = $this->makeContext('500', '100'); // BOM 需求足够大，exceed=0，但库存只有 100
        $data = $this->makeOrderAtStatus('APPROVED', $ctx, '200');

        $this->actingAsRole('admin');
        $response = $this->apiPost("/api/v1/outbound-orders/{$data['id']}/confirm");
        $this->assertBusinessCode(40900, $response);
        $this->assertStringContainsString('库存不足', $response->json('msg'));

        // 状态未变、库存未扣、无 OUT 流水、actual_qty 未回填
        $this->assertSame('APPROVED', $data['status']);
        $this->assertSame('100.000', Inventory::findByKeys($ctx['material']->id, $ctx['warehouse']->id)->qty);
        $this->assertSame(0, InventoryTxn::query()->where('biz_type', 'OUT')->count());
        $this->assertDatabaseMissing('outbound_order', ['id' => $data['id'], 'status' => 'CONFIRMED']);
    }

    public function test_confirm_with_actual_qty_override(): void
    {
        $ctx = $this->makeContext('10', '100');
        $data = $this->makeOrderAtStatus('APPROVED', $ctx, '4');
        $itemId = $data['items'][0]['id'];

        $this->actingAsRole('admin');
        $confirmed = $this->assertOkData($this->apiPost("/api/v1/outbound-orders/{$data['id']}/confirm", [
            'items' => [['id' => $itemId, 'actual_qty' => '3']],
        ]));

        $this->assertSame('3.000', $confirmed['items'][0]['actual_qty']);
        $this->assertSame('97.000', Inventory::findByKeys($ctx['material']->id, $ctx['warehouse']->id)->qty);
        $this->assertDatabaseHas('project_material_summary', [
            'project_id' => $ctx['project']->id,
            'material_id' => $ctx['material']->id,
            'issued_qty' => '3.000',
        ]);
    }

    public function test_closed_project_cannot_create_outbound(): void
    {
        $ctx = $this->makeContext();
        $ctx['project']->update(['status' => ProjectStatus::CLOSED->value]);

        $this->actingAsRole('admin');
        $this->assertBusinessCode(40900, $this->apiPost('/api/v1/outbound-orders', $this->storePayload($ctx)));
    }

    public function test_cross_warehouse_forbidden_40301(): void
    {
        $ctx = $this->makeContext();
        $data = $this->makeOrderAtStatus('SUBMITTED', $ctx);

        // 只授权了另一个仓库的用户
        $outsider = $this->actingAsRole('warehouse', [$this->makeWarehouse()->id]);
        $outsider->givePermissionTo(['outbound.view', 'outbound.confirm', 'outbound.cancel', 'outbound.submit', 'outbound.create']);

        $this->actingAs($outsider, 'sanctum');
        $this->assertBusinessCode(40301, $this->apiGet("/api/v1/outbound-orders/{$data['id']}"));
        $this->assertBusinessCode(40301, $this->apiPost("/api/v1/outbound-orders/{$data['id']}/submit"));
        $this->assertBusinessCode(40301, $this->apiPost("/api/v1/outbound-orders/{$data['id']}/confirm"));

        // 创建到无权限仓库 → 中间件 40301
        $this->assertBusinessCode(40301, $this->apiPost('/api/v1/outbound-orders', $this->storePayload($ctx)));

        // 列表不可见
        $list = $this->assertOkData($this->apiGet('/api/v1/outbound-orders'));
        $this->assertSame(0, $list['total']);
    }

    public function test_cancel_before_confirm(): void
    {
        $ctx = $this->makeContext();
        $approved = $this->makeOrderAtStatus('APPROVED', $ctx);

        $this->actingAsRole('admin');
        $data = $this->assertOkData($this->apiPost("/api/v1/outbound-orders/{$approved['id']}/cancel"));
        $this->assertSame('CANCELLED', $data['status']);

        // 已取消不可再流转
        $this->assertBusinessCode(40900, $this->apiPost("/api/v1/outbound-orders/{$approved['id']}/confirm"));
        $this->assertBusinessCode(40900, $this->apiPost("/api/v1/outbound-orders/{$approved['id']}/cancel"));
        $this->assertSame('100.000', Inventory::findByKeys($ctx['material']->id, $ctx['warehouse']->id)->qty);
    }
}
