<?php

declare(strict_types=1);

namespace Tests\Feature\Bom;

use App\Enums\BizType;
use App\Enums\BomItemSource;
use App\Enums\BomStatus;
use App\Enums\Discipline;
use App\Enums\OutboundStatus;
use App\Models\BomItem;
use App\Models\BomVersion;
use App\Models\Material;
use App\Models\OutboundOrder;
use App\Models\OutboundOrderItem;
use App\Models\Project;
use App\Models\Warehouse;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\ApiTestHelpers;
use Tests\TestCase;

/**
 * 已发生领料的 BOM 行不可物理删除（《开发要求》5.3 / docs/CONVENTIONS.md 7.3）。
 *
 * 后端按 outbound_order_item.bom_item_id、outbound_order_item+outbound_order、
 * inventory_txn(biz_type=OUT) 三处校验，并给出含物料编码的明确错误。
 */
class BomItemProtectionTest extends TestCase
{
    use ApiTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_issued_line_cannot_be_removed_but_can_be_cancelled(): void
    {
        $this->actingAsRole('elec_design');

        $project = Project::factory()->create();
        $issued = Material::factory()->create(['code' => 'MAT-ISSUED']);
        $free = Material::factory()->create(['code' => 'MAT-FREE']);

        $effective = $this->makeVersion($project, 1, BomStatus::EFFECTIVE);
        $effectiveItem = $this->makeItem($effective, $issued, '10.000');
        $this->makeItem($effective, $free, '4.000');

        // 复制成 v2 草稿后发生领料（引用 v1 的行）
        $draft = $this->makeVersion($project, 2, BomStatus::DRAFT);
        $draftIssued = $this->makeItem($draft, $issued, '10.000');
        $draftFree = $this->makeItem($draft, $free, '4.000');

        $this->makeOutbound($project, $effective, $effectiveItem, $issued, '6.000');

        // 1) 整体提交时去掉已领料行 → 40900，且错误信息含物料编码
        $response = $this->apiPut("/api/v1/bom/versions/{$draft->id}", [
            'change_reason' => '尝试删除已领料行',
            'items' => [
                ['material_id' => $free->id, 'qty' => '4.000', 'source' => 'WAREHOUSE', 'status' => 1],
            ],
        ]);

        $this->assertBusinessCode(40900, $response);
        $this->assertStringContainsString('MAT-ISSUED', (string) $response->json('msg'));
        $this->assertSame($draftIssued->id, $response->json('data.bom_item_id'));

        // 事务回滚：两行都还在
        $this->assertDatabaseHas('bom_item', ['id' => $draftIssued->id]);
        $this->assertDatabaseHas('bom_item', ['id' => $draftFree->id]);

        // 2) 改为 status=0（取消）允许
        $this->assertOkData($this->apiPut("/api/v1/bom/versions/{$draft->id}", [
            'change_reason' => '取消已领料行',
            'items' => [
                ['material_id' => $issued->id, 'qty' => '0.000', 'source' => 'WAREHOUSE', 'status' => 0],
                ['material_id' => $free->id, 'qty' => '4.000', 'source' => 'WAREHOUSE', 'status' => 1],
            ],
        ]));

        $this->assertSame(0, (int) $draftIssued->refresh()->status);

        // 3) 只改数量也允许
        $this->assertOkData($this->apiPut("/api/v1/bom/versions/{$draft->id}", [
            'change_reason' => '调整数量',
            'items' => [
                ['material_id' => $issued->id, 'qty' => '18.000', 'source' => 'WAREHOUSE', 'status' => 1],
                ['material_id' => $free->id, 'qty' => '4.000', 'source' => 'WAREHOUSE', 'status' => 1],
            ],
        ]));

        $this->assertSame('18.000', $draftIssued->refresh()->qty);
    }

    public function test_outbound_txn_alone_also_blocks_deletion(): void
    {
        $this->actingAsRole('elec_design');

        $project = Project::factory()->create();
        $material = Material::factory()->create(['code' => 'MAT-TXN']);

        $effective = $this->makeVersion($project, 1, BomStatus::EFFECTIVE);
        $this->makeItem($effective, $material, '5.000');
        $draft = $this->makeVersion($project, 2, BomStatus::DRAFT);
        $this->makeItem($draft, $material, '5.000');

        // 只有 OUT 流水（无领料单明细）
        DB::table('inventory_txn')->insert([
            'biz_type' => BizType::OUT->value,
            'biz_no' => 'OB202601010001',
            'material_id' => $material->id,
            'warehouse_id' => null,
            'location_id' => 0,
            'change_qty' => '-2.000',
            'before_qty' => '2.000',
            'after_qty' => '0.000',
            'project_id' => $project->id,
            'bom_version_id' => $effective->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertBusinessCode(40900, $this->apiPut("/api/v1/bom/versions/{$draft->id}", [
            'change_reason' => '删除已出库物料',
            'items' => [],
        ]));

        $this->assertDatabaseHas('bom_item', ['bom_version_id' => $draft->id, 'material_id' => $material->id]);
    }

    public function test_cancelled_outbound_order_does_not_block_deletion(): void
    {
        $this->actingAsRole('elec_design');

        $project = Project::factory()->create();
        $material = Material::factory()->create(['code' => 'MAT-CANCELLED']);

        $effective = $this->makeVersion($project, 1, BomStatus::EFFECTIVE);
        $item = $this->makeItem($effective, $material, '5.000');
        $draft = $this->makeVersion($project, 2, BomStatus::DRAFT);
        $this->makeItem($draft, $material, '5.000');

        $this->makeOutbound($project, $effective, $item, $material, '3.000', OutboundStatus::CANCELLED);

        $this->assertOkData($this->apiPut("/api/v1/bom/versions/{$draft->id}", [
            'change_reason' => '删除未领料行',
            'items' => [],
        ]));

        $this->assertDatabaseMissing('bom_item', ['bom_version_id' => $draft->id, 'material_id' => $material->id]);
    }

    private function makeVersion(Project $project, int $versionNo, BomStatus $status): BomVersion
    {
        return BomVersion::factory()->forProject($project)->create([
            'discipline' => Discipline::ELEC->value,
            'version_no' => $versionNo,
            'status' => $status->value,
            'effective_at' => $status === BomStatus::EFFECTIVE ? now() : null,
        ]);
    }

    private function makeItem(BomVersion $version, Material $material, string $qty): BomItem
    {
        return BomItem::factory()->forVersion($version)->forMaterial($material)->create([
            'qty' => $qty,
            'source' => BomItemSource::WAREHOUSE->value,
            'status' => 1,
        ]);
    }

    private function makeOutbound(
        Project $project,
        BomVersion $version,
        BomItem $bomItem,
        Material $material,
        string $qty,
        OutboundStatus $status = OutboundStatus::CONFIRMED,
    ): OutboundOrder {
        $warehouse = Warehouse::factory()->rawType()->create();

        $order = OutboundOrder::query()->create([
            'order_no' => 'OB-TEST-'.$version->id.'-'.$bomItem->id,
            'project_id' => $project->id,
            'bom_version_id' => $version->id,
            'warehouse_id' => $warehouse->id,
            'status' => $status->value,
        ]);

        OutboundOrderItem::query()->create([
            'order_id' => $order->id,
            'material_id' => $material->id,
            'bom_item_id' => $bomItem->id,
            'apply_qty' => $qty,
            'actual_qty' => $status === OutboundStatus::CONFIRMED ? $qty : null,
            'exceed' => 0,
            'location_id' => 0,
        ]);

        return $order;
    }
}
