<?php

declare(strict_types=1);

namespace Tests\Feature\Supplier;

use App\Models\InboundOrder;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ApiTestHelpers;
use Tests\TestCase;

/**
 * 供应商接口测试（《开发要求》4.4）：筛选分页、code 唯一、停用、被单据引用拒删、功能权限。
 * 供应商无仓库维度，不做数据权限过滤。
 */
class SupplierTest extends TestCase
{
    use ApiTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_index_filters_by_keyword_and_status(): void
    {
        $this->actingAsRole('purchase');

        $a = Supplier::factory()->create(['code' => 'SUP-K1', 'name' => '甲电气有限公司', 'contact' => '张三', 'status' => 1]);
        $b = Supplier::factory()->create(['code' => 'SUP-K2', 'name' => '乙机械厂', 'contact' => '李四', 'status' => 1]);
        Supplier::factory()->create(['code' => 'SUP-K3', 'name' => '丙贸易', 'contact' => '王五', 'status' => 0]);
        Supplier::factory()->create(['code' => 'SUP-K4', 'name' => '丁物流'])->delete();

        // keyword 命中编码 / 名称 / 联系人
        foreach (['SUP-K1', '甲电气', '张三'] as $keyword) {
            $data = $this->assertOkData($this->apiGet('/api/v1/suppliers', ['keyword' => $keyword]));
            $this->assertSame(1, $data['total'], "关键字 {$keyword} 应命中 1 条");
            $this->assertSame((int) $a->id, (int) $data['list'][0]['id']);
        }

        $data = $this->assertOkData($this->apiGet('/api/v1/suppliers', ['keyword' => 'SUP-K']));
        $this->assertSame(3, $data['total'], '软删供应商不出现在列表');

        // status 过滤
        $data = $this->assertOkData($this->apiGet('/api/v1/suppliers', ['status' => 0]));
        $this->assertSame(1, $data['total']);
        $this->assertSame('SUP-K3', $data['list'][0]['code']);

        $this->assertSame(2, $this->assertOkData($this->apiGet('/api/v1/suppliers', ['status' => 1]))['total']);

        // 出参形态（SupplierResource 字段）
        $row = $this->assertOkData($this->apiGet('/api/v1/suppliers', ['keyword' => 'SUP-K2']))['list'][0];
        foreach (['id', 'code', 'name', 'contact', 'phone', 'address', 'status', 'remark', 'created_at', 'updated_at'] as $field) {
            $this->assertArrayHasKey($field, $row);
        }
        $this->assertSame(1, $row['status']);
        $this->assertSame((int) $b->id, $row['id']);
    }

    public function test_index_pagination_and_validation(): void
    {
        $this->actingAsRole('purchase');
        for ($i = 1; $i <= 5; $i++) {
            Supplier::factory()->create(['code' => sprintf('SUP-P%02d', $i), 'name' => "分页供应商{$i}"]);
        }

        $data = $this->assertOkData($this->apiGet('/api/v1/suppliers', ['keyword' => 'SUP-P', 'size' => 2, 'page' => 1]));
        $this->assertSame(['list', 'total', 'page', 'size'], array_keys($data));
        $this->assertSame(5, $data['total']);
        $this->assertSame(1, $data['page']);
        $this->assertSame(2, $data['size']);
        $this->assertSame(['SUP-P05', 'SUP-P04'], array_column($data['list'], 'code'), '按 id 倒序');

        $data = $this->assertOkData($this->apiGet('/api/v1/suppliers', ['keyword' => 'SUP-P', 'size' => 2, 'page' => 3]));
        $this->assertSame(['SUP-P01'], array_column($data['list'], 'code'));

        // 校验
        $this->assertBusinessCode(40001, $this->apiGet('/api/v1/suppliers', ['size' => 201]));
        $this->assertBusinessCode(40001, $this->apiGet('/api/v1/suppliers', ['page' => 0]));
        $this->assertBusinessCode(40001, $this->apiGet('/api/v1/suppliers', ['status' => 2]));
        $response = $this->apiGet('/api/v1/suppliers', ['keyword' => str_repeat('x', 65)]);
        $this->assertBusinessCode(40001, $response);
        $this->assertArrayHasKey('keyword', (array) $response->json('data.errors'));
    }

    public function test_store_creates_supplier_with_defaults(): void
    {
        $this->actingAsRole('purchase');

        $response = $this->apiPost('/api/v1/suppliers', ['code' => 'SUP-N1', 'name' => '新供应商']);
        $data = $this->assertOkData($response);
        $this->assertSame('创建成功', $response->json('msg'));
        $this->assertSame(1, $data['status'], '省略 status 默认启用');
        $this->assertNull($data['contact']);
        $this->assertNull($data['remark']);
        $this->assertDatabaseHas('supplier', ['id' => $data['id'], 'code' => 'SUP-N1', 'status' => 1]);

        $full = $this->assertOkData($this->apiPost('/api/v1/suppliers', [
            'code' => 'SUP-N2',
            'name' => '全字段供应商',
            'contact' => '赵六',
            'phone' => '13800001111',
            'address' => '上海市浦东新区',
            'status' => 0,
            'remark' => '试用',
        ]));
        $this->assertSame(0, $full['status']);
        $this->assertSame('赵六', $full['contact']);
        $this->assertFalse(Supplier::query()->findOrFail($full['id'])->isEnabled());
        $this->assertSame(1, Supplier::query()->disabled()->where('code', 'SUP-N2')->count());
        $this->assertSame(1, Supplier::query()->enabled()->where('code', 'SUP-N1')->count());
    }

    public function test_store_validation_and_duplicate_code(): void
    {
        $this->actingAsRole('purchase');
        Supplier::factory()->create(['code' => 'SUP-DUP']);

        // 必填
        $response = $this->apiPost('/api/v1/suppliers', ['name' => '缺编码']);
        $response->assertStatus(422);
        $this->assertBusinessCode(40001, $response);
        $this->assertSame('请输入供应商编码', $response->json('msg'));
        $this->assertArrayHasKey('code', (array) $response->json('data.errors'));

        $this->assertBusinessCode(40001, $this->apiPost('/api/v1/suppliers', ['code' => 'SUP-X1']));
        $this->assertSame('请输入供应商名称', $this->apiPost('/api/v1/suppliers', ['code' => 'SUP-X1'])->json('msg'));

        // code 重复 40001
        $response = $this->apiPost('/api/v1/suppliers', ['code' => 'SUP-DUP', 'name' => '重复编码']);
        $response->assertStatus(422);
        $this->assertBusinessCode(40001, $response);
        $this->assertSame('供应商编码已存在', $response->json('msg'));

        // 长度 / 枚举越界
        $this->assertBusinessCode(40001, $this->apiPost('/api/v1/suppliers', ['code' => str_repeat('C', 33), 'name' => '编码超长']));
        $this->assertBusinessCode(40001, $this->apiPost('/api/v1/suppliers', ['code' => 'SUP-L1', 'name' => str_repeat('名', 129)]));
        $this->assertBusinessCode(40001, $this->apiPost('/api/v1/suppliers', ['code' => 'SUP-L2', 'name' => '状态非法', 'status' => 5]));
        $this->assertBusinessCode(40001, $this->apiPost('/api/v1/suppliers', ['code' => 'SUP-L3', 'name' => '备注超长', 'remark' => str_repeat('r', 256)]));

        $this->assertSame(1, Supplier::query()->count(), '校验失败不落库');
    }

    public function test_update_and_disable_supplier(): void
    {
        $this->actingAsRole('purchase');
        $supplier = Supplier::factory()->create(['code' => 'SUP-U1', 'name' => '旧名称', 'status' => 1]);
        Supplier::factory()->create(['code' => 'SUP-U2']);

        $response = $this->apiPut("/api/v1/suppliers/{$supplier->id}", [
            'code' => 'SUP-U1',
            'name' => '新名称有限公司',
            'contact' => '钱七',
            'phone' => '13900002222',
            'address' => '北京市海淀区',
            'remark' => '已核实',
        ]);
        $data = $this->assertOkData($response);
        $this->assertSame('更新成功', $response->json('msg'));
        $this->assertSame('新名称有限公司', $data['name']);
        $this->assertSame(1, $data['status'], '未传 status 保持原值');
        $this->assertDatabaseHas('supplier', ['id' => $supplier->id, 'name' => '新名称有限公司', 'contact' => '钱七']);

        // status 传 null 视为未修改（避免 NOT NULL 列写 null）
        $data = $this->assertOkData($this->apiPut("/api/v1/suppliers/{$supplier->id}", [
            'code' => 'SUP-U1', 'name' => '新名称有限公司', 'status' => null,
        ]));
        $this->assertSame(1, $data['status']);

        // 停用
        $data = $this->assertOkData($this->apiPut("/api/v1/suppliers/{$supplier->id}", [
            'code' => 'SUP-U1', 'name' => '新名称有限公司', 'status' => 0,
        ]));
        $this->assertSame(0, $data['status']);
        $this->assertFalse($supplier->fresh()->isEnabled());
        $this->assertSame(1, $this->assertOkData($this->apiGet('/api/v1/suppliers', ['keyword' => 'SUP-U1', 'status' => 0]))['total']);

        // code 与他人重复 / 非法入参 / 不存在的供应商
        $this->assertBusinessCode(40001, $this->apiPut("/api/v1/suppliers/{$supplier->id}", ['code' => 'SUP-U2', 'name' => '撞码']));
        $this->assertBusinessCode(40001, $this->apiPut("/api/v1/suppliers/{$supplier->id}", ['name' => '缺编码']));
        $this->assertBusinessCode(40400, $this->apiPut('/api/v1/suppliers/999999', ['code' => 'SUP-GHOST', 'name' => '不存在']));
        $this->assertDatabaseMissing('supplier', ['code' => 'SUP-GHOST']);
    }

    public function test_destroy_rejects_referenced_supplier(): void
    {
        $this->actingAsRole('purchase');
        $supplier = Supplier::factory()->create(['code' => 'SUP-REF']);
        $other = Supplier::factory()->create(['code' => 'SUP-FREE']);
        $warehouse = $this->makeWarehouse();

        PurchaseOrder::query()->create(['order_no' => 'PO-SUP-'.strtoupper(substr(uniqid(), -8)), 'supplier_id' => $supplier->id, 'status' => 'DRAFT']);
        InboundOrder::query()->create(['order_no' => 'IN-SUP-'.strtoupper(substr(uniqid(), -8)), 'supplier_id' => $supplier->id, 'warehouse_id' => $warehouse->id, 'status' => 'DRAFT']);

        $response = $this->apiDelete("/api/v1/suppliers/{$supplier->id}");
        $response->assertStatus(409);
        $this->assertBusinessCode(40900, $response);
        $this->assertSame('供应商[SUP-REF]已被采购单、入库单引用，不能删除；如不再合作请停用', $response->json('msg'));
        $this->assertDatabaseHas('supplier', ['id' => $supplier->id, 'deleted_at' => null]);

        // 仅入库单引用
        $inboundOnly = Supplier::factory()->create(['code' => 'SUP-IN']);
        InboundOrder::query()->create(['order_no' => 'IN-SOLO-'.strtoupper(substr(uniqid(), -8)), 'supplier_id' => $inboundOnly->id, 'warehouse_id' => $warehouse->id]);
        $this->assertBusinessCode(40900, $this->apiDelete("/api/v1/suppliers/{$inboundOnly->id}"));
        $this->assertStringContainsString('入库单', $this->apiDelete("/api/v1/suppliers/{$inboundOnly->id}")->json('msg'));

        // 无引用可软删
        $response = $this->apiDelete("/api/v1/suppliers/{$other->id}");
        $this->assertOkData($response);
        $this->assertSame('删除成功', $response->json('msg'));
        $this->assertSoftDeleted('supplier', ['id' => $other->id]);

        $this->assertBusinessCode(40400, $this->apiDelete('/api/v1/suppliers/999999'));
    }

    public function test_soft_deleted_supplier_code_is_still_reserved(): void
    {
        $this->actingAsRole('purchase');
        $supplier = Supplier::factory()->create(['code' => 'SUP-GONE', 'name' => '已终止合作']);
        $this->assertOkData($this->apiDelete("/api/v1/suppliers/{$supplier->id}"));

        // 现实现：Rule::unique 不排除软删行 + DB 唯一索引也含软删行 → 编码永久占用
        $response = $this->apiPost('/api/v1/suppliers', ['code' => 'SUP-GONE', 'name' => '新供应商复用编码']);
        $response->assertStatus(422);
        $this->assertBusinessCode(40001, $response);
        $this->assertSame('供应商编码已存在', $response->json('msg'));
    }

    public function test_permission_boundaries(): void
    {
        $supplier = Supplier::factory()->create(['code' => 'SUP-PERM']);

        // 无 supplier.* 的角色：读写全部 40300
        $this->actingAsRole('warehouse');
        $response = $this->apiGet('/api/v1/suppliers');
        $response->assertStatus(403);
        $this->assertBusinessCode(40300, $response);
        $this->assertBusinessCode(40300, $this->apiPost('/api/v1/suppliers', ['code' => 'SUP-NOPE', 'name' => '仓管建供应商']));
        $this->assertBusinessCode(40300, $this->apiPut("/api/v1/suppliers/{$supplier->id}", ['code' => 'SUP-PERM', 'name' => '仓管改名']));
        $this->assertBusinessCode(40300, $this->apiDelete("/api/v1/suppliers/{$supplier->id}"));

        $this->actingAsRole('elec_design');
        $this->assertBusinessCode(40300, $this->apiGet('/api/v1/suppliers'));

        // purchase 有 supplier.delete 但没有 material.create：仍不能建物料
        $this->actingAsRole('purchase');
        $this->assertBusinessCode(40300, $this->apiPost('/api/v1/materials', ['code' => 'MAT-NOPE', 'name' => '采购建物料']));
        $this->assertOkData($this->apiGet('/api/v1/suppliers'));

        // admin 全量
        $this->actingAsRole('admin');
        $this->assertOkData($this->apiGet('/api/v1/suppliers'));
        $this->assertOkData($this->apiPost('/api/v1/suppliers', ['code' => 'SUP-ADMIN', 'name' => '管理员新建']));

        $this->assertDatabaseHas('supplier', ['id' => $supplier->id, 'name' => $supplier->name, 'deleted_at' => null]);
        $this->assertDatabaseMissing('material', ['code' => 'MAT-NOPE']);
    }
}
