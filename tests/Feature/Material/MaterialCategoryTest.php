<?php

declare(strict_types=1);

namespace Tests\Feature\Material;

use App\Models\Material;
use App\Models\MaterialCategory;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ApiTestHelpers;
use Tests\TestCase;

/**
 * 物料分类接口测试（《开发要求》4.1）：树形出参、校验、环检测、引用拒删、功能权限。
 */
class MaterialCategoryTest extends TestCase
{
    use ApiTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_index_returns_roots_with_nested_children(): void
    {
        $this->actingAsRole('admin');

        $elec = MaterialCategory::factory()->create(['name' => '电气材料', 'sort' => 2]);
        MaterialCategory::factory()->create(['name' => '机械材料', 'sort' => 1]);
        $breaker = MaterialCategory::factory()->create(['name' => '断路器', 'parent_id' => $elec->id, 'sort' => 2]);
        MaterialCategory::factory()->create(['name' => '接触器', 'parent_id' => $elec->id, 'sort' => 1]);
        MaterialCategory::factory()->create(['name' => '小型断路器', 'parent_id' => $breaker->id, 'sort' => 1]);
        MaterialCategory::factory()->create(['name' => '已废弃分类', 'sort' => 3])->delete();

        $data = $this->assertOkData($this->apiGet('/api/v1/material-categories'));

        // 只返回顶级，按 sort/id 升序；子级嵌套在 children
        $this->assertSame(['机械材料', '电气材料'], array_column($data, 'name'));
        $this->assertSame(0, $data[0]['parent_id']);
        $this->assertSame([], $data[0]['children'], '无子分类返回空数组');
        $this->assertArrayHasKey('created_at', $data[0]);

        $this->assertSame(['接触器', '断路器'], array_column($data[1]['children'], 'name'));
        $this->assertSame((int) $elec->id, $data[1]['children'][1]['parent_id']);
        $this->assertSame(['小型断路器'], array_column($data[1]['children'][1]['children'], 'name'));

        $this->assertNotContains('已废弃分类', array_column($data, 'name'), '软删分类不入树');
    }

    public function test_store_creates_top_level_and_child_category(): void
    {
        $this->actingAsRole('admin');

        $response = $this->apiPost('/api/v1/material-categories', ['name' => '电气材料']);
        $root = $this->assertOkData($response);
        $this->assertSame('创建成功', $response->json('msg'));
        $this->assertSame(0, $root['parent_id'], '省略 parent_id 即顶级');
        $this->assertSame(0, $root['sort'], '省略 sort 默认 0');
        $this->assertSame('电气材料', $root['name']);
        $this->assertDatabaseHas('material_category', ['id' => $root['id'], 'parent_id' => 0, 'sort' => 0]);

        $child = $this->assertOkData($this->apiPost('/api/v1/material-categories', [
            'name' => '断路器',
            'parent_id' => $root['id'],
            'sort' => 5,
        ]));
        $this->assertSame((int) $root['id'], $child['parent_id']);
        $this->assertSame(5, $child['sort']);

        // 子级出现在父级 children 下
        $tree = $this->assertOkData($this->apiGet('/api/v1/material-categories'));
        $node = collect($tree)->firstWhere('id', (int) $root['id']);
        $this->assertSame(['断路器'], array_column($node['children'], 'name'));
    }

    public function test_store_validation_rules(): void
    {
        $this->actingAsRole('admin');
        $root = MaterialCategory::factory()->create();

        // name 必填
        $response = $this->apiPost('/api/v1/material-categories', ['sort' => 1]);
        $response->assertStatus(422);
        $this->assertBusinessCode(40001, $response);
        $this->assertSame('请输入分类名称', $response->json('msg'));
        $this->assertArrayHasKey('name', (array) $response->json('data.errors'));

        // name 超长（>64）
        $this->assertBusinessCode(40001, $this->apiPost('/api/v1/material-categories', [
            'name' => str_repeat('长', 65),
        ]));

        // 父分类不存在 / 非法
        $this->assertBusinessCode(40001, $this->apiPost('/api/v1/material-categories', [
            'name' => '孤儿分类',
            'parent_id' => 999999,
        ]));
        $this->assertBusinessCode(40001, $this->apiPost('/api/v1/material-categories', [
            'name' => '负父级',
            'parent_id' => -1,
        ]));

        // sort 越界
        $this->assertBusinessCode(40001, $this->apiPost('/api/v1/material-categories', ['name' => 'A', 'sort' => -1]));
        $this->assertBusinessCode(40001, $this->apiPost('/api/v1/material-categories', ['name' => 'A', 'sort' => 1000000]));

        $this->assertSame(1, MaterialCategory::query()->count(), '校验失败不应落库');
        $this->assertNotEquals('孤儿分类', MaterialCategory::query()->value('name'));
        $this->assertSame($root->name, MaterialCategory::query()->value('name'));
    }

    public function test_store_rejects_duplicate_name_under_same_parent(): void
    {
        $this->actingAsRole('admin');
        $root = MaterialCategory::factory()->create(['name' => '电气材料', 'parent_id' => 0]);

        // 同级（同 parent_id=0）重名被拒
        $response = $this->apiPost('/api/v1/material-categories', ['name' => '电气材料', 'parent_id' => 0]);
        $this->assertBusinessCode(40001, $response);
        $this->assertStringContainsString('同级下已存在同名分类', (string) $response->json('msg'));

        // 不同级同名仍然允许
        $this->assertOkData($this->apiPost('/api/v1/material-categories', ['name' => '电气材料', 'parent_id' => $root->id]));
        $this->assertSame(2, MaterialCategory::query()->count());
    }

    public function test_update_with_name_only_keeps_parent_and_sort(): void
    {
        $this->actingAsRole('admin');
        $root = MaterialCategory::factory()->create(['name' => '父类']);
        $child = MaterialCategory::factory()->create(['name' => '子类', 'parent_id' => $root->id, 'sort' => 7]);

        // 只传 name 不应把子分类提升为顶级、也不应清零 sort
        $data = $this->assertOkData($this->apiPut("/api/v1/material-categories/{$child->id}", ['name' => '子类改名']));
        $this->assertSame((int) $root->id, (int) $data['parent_id'], 'parent_id 不应被静默改为 0');
        $this->assertSame(7, (int) $data['sort'], 'sort 不应被静默清零');
        $this->assertSame('子类改名', $data['name']);
    }

    public function test_update_renames_and_moves_under_another_parent(): void
    {
        $this->actingAsRole('admin');
        $old = MaterialCategory::factory()->create(['name' => '旧父级']);
        $new = MaterialCategory::factory()->create(['name' => '新父级']);
        $node = MaterialCategory::factory()->create(['name' => '断路器', 'parent_id' => $old->id, 'sort' => 3]);

        $response = $this->apiPut("/api/v1/material-categories/{$node->id}", [
            'name' => '微型断路器',
            'parent_id' => $new->id,
            'sort' => 9,
        ]);
        $data = $this->assertOkData($response);
        $this->assertSame('更新成功', $response->json('msg'));
        $this->assertSame('微型断路器', $data['name']);
        $this->assertSame((int) $new->id, $data['parent_id']);
        $this->assertSame(9, $data['sort']);

        $tree = $this->assertOkData($this->apiGet('/api/v1/material-categories'));
        $this->assertSame([], array_column(collect($tree)->firstWhere('id', (int) $old->id)['children'], 'name'));
        $this->assertSame(['微型断路器'], array_column(collect($tree)->firstWhere('id', (int) $new->id)['children'], 'name'));
    }

    public function test_update_rejects_self_and_descendant_as_parent(): void
    {
        $this->actingAsRole('admin');
        $a = MaterialCategory::factory()->create(['name' => 'A 级']);
        $b = MaterialCategory::factory()->create(['name' => 'B 级', 'parent_id' => $a->id]);
        $c = MaterialCategory::factory()->create(['name' => 'C 级', 'parent_id' => $b->id]);

        // 父级 = 自身
        $response = $this->apiPut("/api/v1/material-categories/{$a->id}", ['name' => 'A 级', 'parent_id' => $a->id]);
        $response->assertStatus(409);
        $this->assertBusinessCode(40900, $response);
        $this->assertSame('父分类不能是自身', $response->json('msg'));

        // 父级 = 直接子级
        $this->assertBusinessCode(40900, $this->apiPut("/api/v1/material-categories/{$a->id}", [
            'name' => 'A 级', 'parent_id' => $b->id,
        ]));

        // 父级 = 孙级（多层环）
        $this->assertBusinessCode(40900, $this->apiPut("/api/v1/material-categories/{$a->id}", [
            'name' => 'A 级', 'parent_id' => $c->id,
        ]));

        $this->assertSame(0, (int) $a->fresh()->parent_id, '环检测失败不落库');
        $this->assertSame((int) $a->id, (int) $b->fresh()->parent_id);

        // 校验层：父级不存在 → 40001；不存在的分类 → 40400
        $this->assertBusinessCode(40001, $this->apiPut("/api/v1/material-categories/{$a->id}", [
            'name' => 'A 级', 'parent_id' => 999999,
        ]));
        $this->assertBusinessCode(40400, $this->apiPut('/api/v1/material-categories/999999', ['name' => '鬼魂分类']));
    }

    public function test_destroy_rejects_categories_with_children_or_materials(): void
    {
        $this->actingAsRole('admin');
        $parent = MaterialCategory::factory()->create(['name' => '有子分类']);
        MaterialCategory::factory()->create(['name' => '子分类', 'parent_id' => $parent->id]);
        $withMaterial = MaterialCategory::factory()->create(['name' => '挂有物料']);
        Material::factory()->create(['category_id' => $withMaterial->id]);

        $response = $this->apiDelete("/api/v1/material-categories/{$parent->id}");
        $response->assertStatus(409);
        $this->assertBusinessCode(40900, $response);
        $this->assertSame('该分类下还有子分类，不能删除', $response->json('msg'));
        $this->assertDatabaseHas('material_category', ['id' => $parent->id, 'deleted_at' => null]);

        $response = $this->apiDelete("/api/v1/material-categories/{$withMaterial->id}");
        $response->assertStatus(409);
        $this->assertBusinessCode(40900, $response);
        $this->assertSame('该分类下还有物料，不能删除', $response->json('msg'));

        $this->assertBusinessCode(40400, $this->apiDelete('/api/v1/material-categories/999999'));
    }

    public function test_destroy_soft_deletes_leaf_category(): void
    {
        $this->actingAsRole('admin');
        $leaf = MaterialCategory::factory()->create(['name' => '干净分类']);

        $response = $this->apiDelete("/api/v1/material-categories/{$leaf->id}");
        $this->assertOkData($response);
        $this->assertSame('删除成功', $response->json('msg'));

        $this->assertSoftDeleted('material_category', ['id' => $leaf->id]);
        $this->assertNotContains('干净分类', array_column($this->assertOkData($this->apiGet('/api/v1/material-categories')), 'name'));
        // 重复删除：软删后 whereKey 查不到 → 40400
        $this->assertBusinessCode(40400, $this->apiDelete("/api/v1/material-categories/{$leaf->id}"));
    }

    public function test_non_admin_roles_cannot_write_categories(): void
    {
        $warehouse = $this->actingAsRole('warehouse');
        $root = MaterialCategory::factory()->create();

        // warehouse 有 material.view：可读树
        $this->assertOkData($this->apiGet('/api/v1/material-categories'));

        // 但无 category.create / update / delete
        $response = $this->apiPost('/api/v1/material-categories', ['name' => '越权分类']);
        $response->assertStatus(403);
        $this->assertBusinessCode(40300, $response);

        $response = $this->apiPut("/api/v1/material-categories/{$root->id}", ['name' => '越权改名']);
        $response->assertStatus(403);
        $this->assertBusinessCode(40300, $response);

        $response = $this->apiDelete("/api/v1/material-categories/{$root->id}");
        $response->assertStatus(403);
        $this->assertBusinessCode(40300, $response);

        $this->assertSame(1, MaterialCategory::query()->count());
        $this->assertDatabaseHas('material_category', ['id' => $root->id, 'name' => $root->name, 'deleted_at' => null]);

        // purchase 同样无 category.*，且无 material.view 时读树也 40300
        $this->actingAsRole('purchase');
        $this->assertBusinessCode(40300, $this->apiPost('/api/v1/material-categories', ['name' => '采购建分类']));
    }
}
