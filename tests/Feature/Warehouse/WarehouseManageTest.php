<?php

declare(strict_types=1);

namespace Tests\Feature\Warehouse;

use App\Models\InboundOrder;
use App\Models\Inventory;
use App\Models\Material;
use App\Models\OutboundOrder;
use App\Models\Project;
use App\Models\ReturnOrder;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ApiTestHelpers;
use Tests\TestCase;

/**
 * 仓库管理补强（《开发要求》4.1 / 3.2）：详情、更新（改名/停用/校验）、
 * 引用拒删、options 与 index 的数据权限差异。
 */
class WarehouseManageTest extends TestCase
{
    use ApiTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_show_returns_detail_and_denies_out_of_scope(): void
    {
        $w1 = $this->makeWarehouse(['code' => 'WH-S1', 'name' => '一号原料仓', 'type' => 'RAW']);
        $w2 = $this->makeWarehouse(['code' => 'WH-S2', 'type' => 'SEMI']);

        $this->actingAsRole('admin');
        $data = $this->assertOkData($this->apiGet("/api/v1/warehouses/{$w1->id}"));
        foreach (['id', 'code', 'name', 'type', 'status', 'remark', 'created_at', 'updated_at', 'type_label'] as $field) {
            $this->assertArrayHasKey($field, $data);
        }
        $this->assertSame('一号原料仓', $data['name']);
        $this->assertSame('原料仓', $data['type_label']);
        $this->assertSame(1, $data['status']);

        // 授权用户可读自己仓库，越权仓库 40301
        $this->actingAsRole('warehouse', [(int) $w1->id]);
        $this->assertSame('WH-S1', $this->assertOkData($this->apiGet("/api/v1/warehouses/{$w1->id}"))['code']);
        $response = $this->apiGet("/api/v1/warehouses/{$w2->id}");
        $response->assertStatus(403);
        $this->assertBusinessCode(40301, $response);
        $this->assertStringContainsString('无权访问仓库', $response->json('msg'));

        // 不存在的仓库：先查存在再判数据权限 → 40400
        $this->actingAsRole('admin');
        $this->assertBusinessCode(40400, $this->apiGet('/api/v1/warehouses/999999'));
    }

    public function test_admin_update_rename_and_disable(): void
    {
        $this->actingAsRole('admin');
        $warehouse = $this->makeWarehouse(['code' => 'WH-U1', 'name' => '旧名称', 'type' => 'RAW']);

        $response = $this->apiPut("/api/v1/warehouses/{$warehouse->id}", [
            'code' => 'WH-U1',
            'name' => '新名称半成品仓',
            'type' => 'SEMI',
            'status' => 0,
            'remark' => '改造中',
        ]);
        $data = $this->assertOkData($response);
        $this->assertSame('更新成功', $response->json('msg'));
        $this->assertSame('新名称半成品仓', $data['name']);
        $this->assertSame('SEMI', $data['type']);
        $this->assertSame('半成品仓', $data['type_label']);
        $this->assertSame(0, $data['status']);
        $this->assertDatabaseHas('warehouse', ['id' => $warehouse->id, 'name' => '新名称半成品仓', 'type' => 'SEMI', 'status' => 0]);
        $this->assertFalse($warehouse->fresh()->isEnabled());

        // 停用后仍受数据权限管辖（列表按 status 过滤，options 不再返回）
        $this->assertSame(1, $this->assertOkData($this->apiGet('/api/v1/warehouses', ['keyword' => 'WH-U1', 'status' => 0]))['total']);
        $this->assertSame(0, $this->assertOkData($this->apiGet('/api/v1/warehouses', ['keyword' => 'WH-U1', 'status' => 1]))['total']);
    }

    public function test_update_validation_rules(): void
    {
        $this->actingAsRole('admin');
        $a = $this->makeWarehouse(['code' => 'WH-V1']);
        $this->makeWarehouse(['code' => 'WH-V2']);

        // code 与他人重复
        $response = $this->apiPut("/api/v1/warehouses/{$a->id}", ['code' => 'WH-V2', 'name' => '撞码', 'type' => 'RAW']);
        $response->assertStatus(422);
        $this->assertBusinessCode(40001, $response);
        $this->assertSame('仓库编码已存在', $response->json('msg'));

        // 自身 code 不算重复
        $this->assertOkData($this->apiPut("/api/v1/warehouses/{$a->id}", ['code' => 'WH-V1', 'name' => '合法改名', 'type' => 'RAW']));

        // 类型非法 / 必填缺失 / status 传 null 保持原值
        $response = $this->apiPut("/api/v1/warehouses/{$a->id}", ['code' => 'WH-V1', 'name' => '非法类型', 'type' => 'COLD']);
        $this->assertBusinessCode(40001, $response);
        $this->assertSame('仓库类型不合法', $response->json('msg'));

        $this->assertBusinessCode(40001, $this->apiPut("/api/v1/warehouses/{$a->id}", ['code' => 'WH-V1', 'type' => 'RAW']));
        $this->assertBusinessCode(40001, $this->apiPut("/api/v1/warehouses/{$a->id}", ['code' => 'WH-V1', 'name' => 'x', 'type' => 'RAW', 'status' => 7]));
        // 不存在的仓库：先查存在再判数据权限 → 40400
        $this->assertBusinessCode(40400, $this->apiPut('/api/v1/warehouses/999999', ['code' => 'WH-GHOST', 'name' => '不存在', 'type' => 'RAW']));

        $data = $this->assertOkData($this->apiPut("/api/v1/warehouses/{$a->id}", [
            'code' => 'WH-V1', 'name' => '合法改名', 'type' => 'FINISHED', 'status' => null,
        ]));
        $this->assertSame(1, $data['status'], 'status=null 视为未修改');
        $this->assertSame('FINISHED', $data['type']);
        $this->assertDatabaseMissing('warehouse', ['code' => 'WH-GHOST']);
    }

    public function test_update_permission_and_data_scope(): void
    {
        $w1 = $this->makeWarehouse(['code' => 'WH-A1']);
        $w2 = $this->makeWarehouse(['code' => 'WH-A2']);
        $payload = ['code' => 'WH-A2', 'name' => '越权改名', 'type' => 'RAW'];

        // 无 warehouse.update 功能权限 → 40300
        $this->actingAsRole('warehouse', [(int) $w2->id]);
        $response = $this->apiPut("/api/v1/warehouses/{$w2->id}", $payload);
        $response->assertStatus(403);
        $this->assertBusinessCode(40300, $response);

        // 有 warehouse.update 但目标仓库越权 → 40301（控制器 assertCanAccessWarehouse）
        $user = $this->actingAsRole('warehouse', [(int) $w1->id]);
        $user->givePermissionTo('warehouse.update');
        $response = $this->apiPut("/api/v1/warehouses/{$w2->id}", $payload);
        $response->assertStatus(403);
        $this->assertBusinessCode(40301, $response);
        $this->assertDatabaseHas('warehouse', ['id' => $w2->id, 'name' => $w2->name]);

        // 请求体 warehouse_id 越权：warehouse.access 中间件先拦（目标仓库本身有权）
        $response = $this->apiPut("/api/v1/warehouses/{$w1->id}", [
            'code' => 'WH-A1', 'name' => '带越权体', 'type' => 'RAW', 'warehouse_id' => $w2->id,
        ]);
        $response->assertStatus(403);
        $this->assertBusinessCode(40301, $response);
        $this->assertDatabaseHas('warehouse', ['id' => $w1->id, 'name' => $w1->name]);
    }

    public function test_destroy_rejects_referenced_warehouse(): void
    {
        $admin = $this->actingAsRole('admin');
        $warehouse = $this->makeWarehouse(['code' => 'WH-REF']);
        $project = Project::factory()->create();
        $material = Material::factory()->create();

        InboundOrder::query()->create(['order_no' => 'IN-WH-'.strtoupper(substr(uniqid(), -8)), 'warehouse_id' => $warehouse->id]);
        $response = $this->apiDelete("/api/v1/warehouses/{$warehouse->id}");
        $response->assertStatus(409);
        $this->assertBusinessCode(40900, $response);
        $this->assertStringContainsString('入库单', $response->json('msg'));

        OutboundOrder::query()->create([
            'order_no' => 'OB-WH-'.strtoupper(substr(uniqid(), -8)), 'project_id' => $project->id,
            'warehouse_id' => $warehouse->id, 'status' => 'DRAFT', 'applicant_id' => $admin->id,
        ]);
        $this->assertBusinessCode(40900, $this->apiDelete("/api/v1/warehouses/{$warehouse->id}"));
        $this->assertStringContainsString('领料单', $this->apiDelete("/api/v1/warehouses/{$warehouse->id}")->json('msg'));

        ReturnOrder::query()->create([
            'order_no' => 'RT-WH-'.strtoupper(substr(uniqid(), -8)), 'project_id' => $project->id,
            'warehouse_id' => $warehouse->id, 'status' => 'DRAFT', 'operator_id' => $admin->id,
        ]);
        Inventory::query()->create([
            'material_id' => $material->id, 'warehouse_id' => $warehouse->id,
            'location_id' => 0, 'qty' => '1.000', 'locked_qty' => '0.000', 'version' => 0,
        ]);
        $response = $this->apiDelete("/api/v1/warehouses/{$warehouse->id}");
        $this->assertBusinessCode(40900, $response);
        foreach (['库存记录', '入库单', '领料单', '退库单'] as $reference) {
            $this->assertStringContainsString($reference, $response->json('msg'));
        }
        $this->assertDatabaseHas('warehouse', ['id' => $warehouse->id, 'deleted_at' => null]);
    }

    public function test_destroy_soft_deletes_and_detaches_users(): void
    {
        $admin = $this->actingAsRole('admin');
        $warehouse = $this->makeWarehouse(['code' => 'WH-FREE']);
        $warehouse->users()->sync([$admin->id]);
        $this->assertDatabaseHas('warehouse_user', ['warehouse_id' => $warehouse->id, 'user_id' => $admin->id]);

        $response = $this->apiDelete("/api/v1/warehouses/{$warehouse->id}");
        $this->assertOkData($response);
        $this->assertSame('删除成功', $response->json('msg'));

        $this->assertSoftDeleted('warehouse', ['id' => $warehouse->id]);
        $this->assertDatabaseMissing('warehouse_user', ['warehouse_id' => $warehouse->id]);
        // 软删后按 not-found 处理（40400）：控制器先 findOrFail（默认排除软删）再判数据权限
        $this->assertBusinessCode(40400, $this->apiGet("/api/v1/warehouses/{$warehouse->id}"));

        // 无 warehouse.delete 权限 / 越权仓库
        $other = $this->makeWarehouse(['code' => 'WH-FREE2']);
        $user = $this->actingAsRole('warehouse', [(int) $warehouse->id]);
        $this->assertBusinessCode(40300, $this->apiDelete("/api/v1/warehouses/{$warehouse->id}"));
        $user->givePermissionTo('warehouse.delete');
        $this->assertBusinessCode(40301, $this->apiDelete("/api/v1/warehouses/{$other->id}"));
        $this->assertDatabaseHas('warehouse', ['id' => $other->id, 'deleted_at' => null]);
    }

    public function test_options_ignores_data_scope_while_index_does_not(): void
    {
        $w1 = $this->makeWarehouse(['code' => 'WH-O1', 'type' => 'RAW']);
        $w2 = $this->makeWarehouse(['code' => 'WH-O2', 'type' => 'SEMI']);
        $w3 = $this->makeWarehouse(['code' => 'WH-O3', 'type' => 'FINISHED']);
        $w3->forceFill(['status' => 0])->save();

        // 有 user.update 但未绑定全部仓库：options 全量启用，index 只剩已授权
        /** @var User $user */
        $user = $this->actingAsRole('warehouse', [(int) $w1->id]);
        $user->givePermissionTo('user.update');

        $scoped = $this->assertOkData($this->apiGet('/api/v1/warehouses'));
        $this->assertSame([(int) $w1->id], array_column($scoped['list'], 'id'));

        $options = $this->assertOkData($this->apiGet('/api/v1/warehouses/options'));
        $this->assertEqualsCanonicalizing([(int) $w1->id, (int) $w2->id], array_column($options, 'id'));
        $this->assertNotContains((int) $w3->id, array_column($options, 'id'), '停用仓库不进 options');
        $this->assertSame(['id', 'code', 'name', 'type'], array_keys($options[0]));
        $this->assertSame(['WH-O1', 'WH-O2'], array_column($options, 'code'), '按 code 升序');
        $this->assertArrayNotHasKey('status', $options[0]);
        $this->assertArrayNotHasKey('remark', $options[0]);

        // options 路由必须早于 {id}，否则被当作 id 处理
        $this->actingAsRole('admin');
        $adminOptions = $this->assertOkData($this->apiGet('/api/v1/warehouses/options'));
        $this->assertEqualsCanonicalizing([(int) $w1->id, (int) $w2->id], array_column($adminOptions, 'id'));
        $this->assertSame('WH-O1', $adminOptions[0]['code'], 'options 未被 {id} 路由吞掉');

        // 无 user.update → 40300
        $this->actingAsRole('warehouse', [(int) $w1->id]);
        $response = $this->apiGet('/api/v1/warehouses/options');
        $response->assertStatus(403);
        $this->assertBusinessCode(40300, $response);
    }

    public function test_store_and_model_scopes(): void
    {
        $this->actingAsRole('admin');

        $data = $this->assertOkData($this->apiPost('/api/v1/warehouses', [
            'code' => 'WH-NEW', 'name' => '新建成品仓', 'type' => 'FINISHED', 'remark' => '测试',
        ]));
        $this->assertSame(1, $data['status'], '省略 status 默认启用');
        $this->assertSame('成品仓', $data['type_label']);
        $this->assertSame('新建成品仓', $this->assertOkData($this->apiGet("/api/v1/warehouses/{$data['id']}"))['name']);

        // 列表筛选 + 模型 scope 口径一致
        $this->assertSame(1, $this->assertOkData($this->apiGet('/api/v1/warehouses', ['type' => 'FINISHED', 'keyword' => 'WH-NEW']))['total']);
        $this->assertSame(0, $this->assertOkData($this->apiGet('/api/v1/warehouses', ['type' => 'RAW']))['total']);
        $this->assertSame(1, Warehouse::query()->enabled()->where('code', 'WH-NEW')->count());
        $this->assertSame(0, Warehouse::query()->disabled()->where('code', 'WH-NEW')->count());

        // code 重复 / 校验
        $this->assertBusinessCode(40001, $this->apiPost('/api/v1/warehouses', ['code' => 'WH-NEW', 'name' => '重复编码', 'type' => 'RAW']));
        $this->assertBusinessCode(40001, $this->apiPost('/api/v1/warehouses', ['code' => 'WH-X', 'type' => 'RAW']));
        $this->assertBusinessCode(40001, $this->apiPost('/api/v1/warehouses', ['code' => 'WH-X', 'name' => '非法类型', 'type' => 'COLD']));
        $this->assertDatabaseMissing('warehouse', ['code' => 'WH-X']);
    }
}
