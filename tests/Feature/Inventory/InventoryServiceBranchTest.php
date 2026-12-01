<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Enums\BizType;
use App\Exceptions\BusinessException;
use App\Models\Inventory;
use App\Models\InventoryTxn;
use App\Models\Material;
use App\Models\Project;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InventoryService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ApiTestHelpers;
use Tests\TestCase;

/**
 * InventoryService 分支补强（《开发要求》10.2 ≥90%）：
 * 直接调用服务层，覆盖数量校验、无库存行、不足回滚、首次建行、不动库存的流水。
 */
class InventoryServiceBranchTest extends TestCase
{
    use ApiTestHelpers, RefreshDatabase;

    private InventoryService $service;

    private Warehouse $warehouse;

    private Material $material;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);

        $this->service = app(InventoryService::class);
        $this->warehouse = $this->makeWarehouse();
        $this->material = Material::factory()->create();
    }

    /**
     * 断言抛出指定错误码（可选消息包含）的业务异常。
     */
    private function expectBusiness(callable $callback, int $code, ?string $messageContains = null): BusinessException
    {
        try {
            $callback();
        } catch (BusinessException $e) {
            $this->assertSame($code, $e->errorCode->value, '实际消息：'.$e->getMessage());
            $this->assertSame($code, $e->getCode());

            if ($messageContains !== null) {
                $this->assertStringContainsString($messageContains, $e->getMessage());
            }

            return $e;
        }

        $this->fail("未抛出业务异常（期望 code={$code}）");
    }

    public function test_increase_rejects_zero_and_negative_qty(): void
    {
        $this->expectBusiness(fn () => $this->service->increase($this->material->id, $this->warehouse->id, '0'), 40001, '入库数量必须大于 0');
        $this->expectBusiness(fn () => $this->service->increase($this->material->id, $this->warehouse->id, -3), 40001, '入库数量必须大于 0');
        $this->expectBusiness(fn () => $this->service->increase($this->material->id, $this->warehouse->id, 0.0), 40001);

        $this->assertSame(0, InventoryTxn::query()->count());
        $this->assertSame(0, Inventory::query()->count());
    }

    public function test_decrease_rejects_zero_and_negative_qty(): void
    {
        $this->service->increase($this->material->id, $this->warehouse->id, '10');

        $this->expectBusiness(fn () => $this->service->decrease($this->material->id, $this->warehouse->id, '0'), 40001, '出库数量必须大于 0');
        $this->expectBusiness(fn () => $this->service->decrease($this->material->id, $this->warehouse->id, '-1'), 40001, '出库数量必须大于 0');

        $this->assertSame('10.000', Inventory::findByKeys($this->material->id, $this->warehouse->id)?->qty);
        $this->assertSame(1, InventoryTxn::query()->count());
    }

    public function test_adjust_rejects_zero_delta_and_invalid_warehouse(): void
    {
        $this->expectBusiness(fn () => $this->service->adjust($this->material->id, $this->warehouse->id, '0'), 40001, '调整数量不能为 0');
        $this->expectBusiness(fn () => $this->service->adjust($this->material->id, $this->warehouse->id, 0.0001), 40001, '调整数量不能为 0');

        // 数量为 0 判定在前，仓库非法判定在 write 内
        $this->expectBusiness(fn () => $this->service->adjust($this->material->id, 0, '5'), 40001, '库存变动必须指定有效仓库');
        $this->expectBusiness(fn () => $this->service->increase($this->material->id, -1, '5'), 40001, '库存变动必须指定有效仓库');

        $this->assertSame(0, Inventory::query()->count());
    }

    public function test_record_scrap_rejects_non_positive_qty(): void
    {
        $this->expectBusiness(fn () => $this->service->recordScrap($this->material->id, $this->warehouse->id, '0'), 40001, '报废数量必须大于 0');
        $this->expectBusiness(fn () => $this->service->recordScrap($this->material->id, $this->warehouse->id, '-2'), 40001, '报废数量必须大于 0');
    }

    public function test_record_scrap_writes_txn_without_touching_inventory(): void
    {
        $this->service->increase($this->material->id, $this->warehouse->id, '10');
        $txn = $this->service->recordScrap($this->material->id, $this->warehouse->id, '3', ['biz_no' => 'SC001']);

        $this->assertSame(BizType::SCRAP->value, $txn->biz_type->value);
        $this->assertSame('-3.000', $txn->change_qty);
        // 报废不动库存：before = after = 0
        $this->assertSame('0.000', $txn->before_qty);
        $this->assertSame('0.000', $txn->after_qty);
        $this->assertSame('10.000', Inventory::findByKeys($this->material->id, $this->warehouse->id)?->qty);
    }

    public function test_record_direct_out_requires_positive_qty_and_project(): void
    {
        $this->expectBusiness(fn () => $this->service->recordDirectOut($this->material->id, '0'), 40001, '直发数量必须大于 0');
        $this->expectBusiness(fn () => $this->service->recordDirectOut($this->material->id, '-1'), 40001, '直发数量必须大于 0');
        $this->expectBusiness(
            fn () => $this->service->recordDirectOut($this->material->id, '5'),
            40001,
            '直发流水必须关联项目',
        );
        $this->expectBusiness(
            fn () => $this->service->recordDirectOut($this->material->id, '5', ['project_id' => 0]),
            40001,
            '直发流水必须关联项目',
        );
    }

    public function test_record_direct_out_writes_txn_without_inventory_row(): void
    {
        $project = Project::factory()->create();

        $txn = $this->service->recordDirectOut($this->material->id, '4.250', [
            'project_id' => $project->id,
            'biz_no' => 'PO202611300001',
        ]);

        $this->assertSame(BizType::DIRECT_OUT->value, $txn->biz_type->value);
        $this->assertSame('-4.250', $txn->change_qty);
        $this->assertNull($txn->warehouse_id);
        $this->assertSame((int) $project->id, $txn->project_id);
        // 无登录用户时 operator_id 回退为 null
        $this->assertNull($txn->operator_id);
        $this->assertSame(0, Inventory::query()->where('material_id', $this->material->id)->count());
    }

    public function test_available_and_on_hand_return_zero_when_no_row(): void
    {
        $this->assertNull($this->service->findRow($this->material->id, $this->warehouse->id));
        $this->assertSame('0.000', $this->service->onHandQty($this->material->id, $this->warehouse->id));
        $this->assertSame('0.000', $this->service->availableQty($this->material->id, $this->warehouse->id));

        // location 维度独立：0 库位有货，9 库位仍为 0
        $this->service->increase($this->material->id, $this->warehouse->id, '8');
        $this->assertSame('0.000', $this->service->onHandQty($this->material->id, $this->warehouse->id, 9));
        $this->assertSame('0.000', $this->service->availableQty($this->material->id, $this->warehouse->id, 9));
        $this->assertSame('8.000', $this->service->onHandQty($this->material->id, $this->warehouse->id));
    }

    public function test_available_qty_subtracts_locked_qty(): void
    {
        $this->service->increase($this->material->id, $this->warehouse->id, '10');
        Inventory::findByKeys($this->material->id, $this->warehouse->id)?->forceFill(['locked_qty' => '4.000'])->save();

        $this->assertSame('6.000', $this->service->availableQty($this->material->id, $this->warehouse->id));
        $this->assertSame('10.000', $this->service->onHandQty($this->material->id, $this->warehouse->id));
    }

    public function test_assert_sufficient_message_format(): void
    {
        $this->service->increase($this->material->id, $this->warehouse->id, '10');

        // 充足：不抛异常
        $this->service->assertSufficient($this->material->id, $this->warehouse->id, '10');
        $this->service->assertSufficient($this->material->id, $this->warehouse->id, 4.5);

        // 传物料编码
        $e = $this->expectBusiness(
            fn () => $this->service->assertSufficient($this->material->id, $this->warehouse->id, '20', 'MAT-A01'),
            40900,
        );
        $this->assertSame('库存不足：MAT-A01 需要 20.000，当前 10.000', $e->getMessage());

        // 未传编码回退为 物料#{id}
        $e = $this->expectBusiness(
            fn () => $this->service->assertSufficient($this->material->id, $this->warehouse->id, '20'),
            40900,
        );
        $this->assertSame("库存不足：物料#{$this->material->id} 需要 20.000，当前 10.000", $e->getMessage());
    }

    public function test_insufficient_decrease_rolls_back_inventory_and_txn(): void
    {
        $this->service->increase($this->material->id, $this->warehouse->id, '10');
        $txnCount = InventoryTxn::query()->count();
        $txnMaxId = (int) InventoryTxn::query()->max('id');

        $e = $this->expectBusiness(
            fn () => $this->service->decrease($this->material->id, $this->warehouse->id, '20'),
            40900,
        );
        $this->assertSame(
            "库存不足：物料#{$this->material->id} 于仓库#{$this->warehouse->id} 现有 10.000，本次需要 20.000",
            $e->getMessage(),
        );

        // 事务回滚：既无新流水，库存也未变
        $this->assertSame($txnCount, InventoryTxn::query()->count());
        $this->assertSame($txnMaxId, (int) InventoryTxn::query()->max('id'));
        $this->assertSame('10.000', Inventory::findByKeys($this->material->id, $this->warehouse->id)?->qty);
        $this->assertDatabaseMissing('inventory_txn', ['biz_type' => 'OUT', 'material_id' => $this->material->id]);
    }

    public function test_insufficient_adjust_rolls_back(): void
    {
        $this->service->adjust($this->material->id, $this->warehouse->id, '5');
        $this->expectBusiness(fn () => $this->service->adjust($this->material->id, $this->warehouse->id, '-999'), 40900);

        $this->assertSame('5.000', Inventory::findByKeys($this->material->id, $this->warehouse->id)?->qty);
        $this->assertSame(1, InventoryTxn::query()->count());
    }

    public function test_lock_or_create_builds_inventory_row_on_first_increase(): void
    {
        $other = $this->makeWarehouse();
        $this->assertSame(0, Inventory::query()->count());

        $txn = $this->service->increase($this->material->id, $other->id, '5.500', ['remark' => '首批到货']);

        // 首次建行：before 0 → after 5.500，version 由 0 递增为 1
        $this->assertSame('0.000', $txn->before_qty);
        $this->assertSame('5.500', $txn->after_qty);
        $this->assertSame('首批到货', $txn->remark);

        $row = Inventory::findByKeys($this->material->id, $other->id);
        $this->assertNotNull($row);
        $this->assertSame('5.500', $row->qty);
        $this->assertSame('0.000', $row->locked_qty);
        $this->assertSame(1, $row->version);
        $this->assertSame(1, Inventory::query()->count());

        // 第二次不再建行，只累加并 version+1
        $this->service->increase($this->material->id, $other->id, '2');
        $this->assertSame('7.500', Inventory::findByKeys($this->material->id, $other->id)?->qty);
        $this->assertSame(2, Inventory::findByKeys($this->material->id, $other->id)?->version);
        $this->assertSame(1, Inventory::query()->count());
    }

    public function test_meta_biz_type_accepts_enum_and_location_id(): void
    {
        $txn = $this->service->increase($this->material->id, $this->warehouse->id, '7', [
            'biz_type' => BizType::TRANSFER,
            'location_id' => 9,
            'bom_version_id' => null,
        ]);

        $this->assertSame(BizType::TRANSFER->value, $txn->biz_type->value);
        $this->assertSame(9, $txn->location_id);
        $this->assertNotNull($this->service->findRow($this->material->id, $this->warehouse->id, 9));
        $this->assertNull($this->service->findRow($this->material->id, $this->warehouse->id, 0));
        $this->assertSame('7.000', $this->service->onHandQty($this->material->id, $this->warehouse->id, 9));
    }

    public function test_operator_id_defaults_to_authenticated_user_or_meta(): void
    {
        /** @var User $user */
        $user = $this->actingAsRole('warehouse', [$this->warehouse->id]);

        /** @var User $other */
        $other = User::factory()->create();

        $auto = $this->service->increase($this->material->id, $this->warehouse->id, '1');
        $this->assertSame((int) $user->id, $auto->operator_id);

        $manual = $this->service->increase($this->material->id, $this->warehouse->id, '1', ['operator_id' => $other->id]);
        $this->assertSame((int) $other->id, $manual->operator_id);
    }

    public function test_increase_decrease_round_trip_keeps_ledger_consistent(): void
    {
        $this->service->increase($this->material->id, $this->warehouse->id, '100');
        $out = $this->service->decrease($this->material->id, $this->warehouse->id, '40.125', ['biz_no' => 'OB001']);
        $back = $this->service->adjust($this->material->id, $this->warehouse->id, '0.875');

        $this->assertSame('-40.125', $out->change_qty);
        $this->assertSame('100.000', $out->before_qty);
        $this->assertSame('59.875', $out->after_qty);
        $this->assertSame('60.750', $back->after_qty);
        $this->assertSame('60.750', Inventory::findByKeys($this->material->id, $this->warehouse->id)?->qty);
        $this->assertSame(3, InventoryTxn::query()->count());
    }
}
