<?php

declare(strict_types=1);

namespace Tests\Feature\Material;

use App\Models\Inventory;
use App\Models\Material;
use App\Models\MaterialCategory;
use App\Models\Warehouse;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ApiTestHelpers;
use Tests\TestCase;

/**
 * 物料 CRUD 测试：code 唯一 40001、短码生成、软删与引用拒绝、筛选分页、停用。
 */
class MaterialCrudTest extends TestCase
{
    use ApiTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->actingAsRole('admin');
    }

    public function test_store_creates_material_with_8_char_short_code(): void
    {
        $data = $this->assertOkData($this->apiPost('/api/v1/materials', [
            'code' => 'MAT-T-0001',
            'name' => '测试物料',
            'spec' => 'X-100',
            'unit' => 'PCS',
            'manage_type' => 'QTY',
            'safety_qty' => '5',
        ]));

        $this->assertMatchesRegularExpression('/^[A-Z2-9]{8}$/', (string) $data['qr_code'], '短码必须是 8 位 Base32（去 0/O/1/I）');
        $this->assertSame('MAT-T-0001', $data['code']);
        $this->assertDatabaseHas('material', ['code' => 'MAT-T-0001', 'qr_code' => $data['qr_code']]);
    }

    public function test_store_duplicate_code_40001(): void
    {
        $material = Material::factory()->create(['code' => 'MAT-DUP-01']);

        $response = $this->apiPost('/api/v1/materials', [
            'code' => 'MAT-DUP-01',
            'name' => '重复编码物料',
            'unit' => 'PCS',
            'manage_type' => 'QTY',
        ]);

        $response->assertStatus(422);
        $this->assertBusinessCode(40001, $response);
        $this->assertSame(1, Material::query()->where('code', $material->code)->count());
    }

    public function test_update_duplicate_code_40001(): void
    {
        $a = Material::factory()->create(['code' => 'MAT-A-0001']);
        $b = Material::factory()->create(['code' => 'MAT-B-0001']);

        $response = $this->apiPut("/api/v1/materials/{$a->id}", [
            'code' => $b->code,
            'name' => $a->name,
            'unit' => $a->unit,
            'manage_type' => 'QTY',
        ]);

        $response->assertStatus(422);
        $this->assertBusinessCode(40001, $response);
    }

    public function test_update_can_disable_without_delete(): void
    {
        $material = Material::factory()->create();

        $data = $this->assertOkData($this->apiPut("/api/v1/materials/{$material->id}", [
            'code' => $material->code,
            'name' => $material->name,
            'unit' => $material->unit,
            'manage_type' => 'QTY',
            'status' => 0,
        ]));

        $this->assertSame(0, $data['status']);
        $this->assertDatabaseHas('material', ['id' => $material->id, 'status' => 0, 'deleted_at' => null]);
    }

    public function test_destroy_soft_deletes_unreferenced_material(): void
    {
        $material = Material::factory()->create();

        $this->assertOkData($this->apiDelete("/api/v1/materials/{$material->id}"));

        $this->assertSoftDeleted('material', ['id' => $material->id]);
    }

    public function test_destroy_referenced_material_rejected_40900(): void
    {
        $material = Material::factory()->create();
        // 绕开 WarehouseFactory（共享文件 raw() 签名与基类冲突，待主控修复）
        $warehouse = Warehouse::query()->create([
            'code' => 'WH-T-'.strtoupper(substr(uniqid(), -8)),
            'name' => '测试仓库',
            'type' => 'RAW',
            'status' => 1,
        ]);

        Inventory::query()->create([
            'material_id' => $material->id,
            'warehouse_id' => $warehouse->id,
            'location_id' => 0,
            'qty' => '5.000',
            'locked_qty' => '0.000',
            'version' => 0,
        ]);

        $response = $this->apiDelete("/api/v1/materials/{$material->id}");

        $response->assertStatus(409);
        $this->assertBusinessCode(40900, $response);
        $this->assertDatabaseHas('material', ['id' => $material->id, 'deleted_at' => null]);
    }

    public function test_index_filters_by_keyword_category_and_status(): void
    {
        $category = MaterialCategory::factory()->create();
        $target = Material::factory()->create(['name' => '断路器 NXB-63', 'category_id' => $category->id, 'status' => 1]);
        Material::factory()->create(['name' => '接触器 CJX2', 'category_id' => $category->id, 'status' => 1]);
        Material::factory()->disabled()->create(['category_id' => $category->id]);
        Material::factory()->uncategorized()->create();

        // keyword 命中
        $data = $this->assertOkData($this->apiGet('/api/v1/materials', ['keyword' => 'NXB']));
        $this->assertSame(1, $data['total']);
        $this->assertSame((int) $target->id, $data['list'][0]['id']);

        // 分类 + 状态过滤（停用的不出现）
        $data = $this->assertOkData($this->apiGet('/api/v1/materials', [
            'category_id' => $category->id,
            'status' => 1,
        ]));
        $this->assertSame(2, $data['total']);

        // 分页结构
        $this->assertArrayHasKey('list', $data);
        $this->assertArrayHasKey('page', $data);
        $this->assertArrayHasKey('size', $data);
    }
}
