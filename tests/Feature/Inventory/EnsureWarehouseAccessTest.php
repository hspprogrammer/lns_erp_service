<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Models\Material;
use App\Models\Warehouse;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Models\Permission as SpatiePermission;
use Spatie\Permission\Models\Role;
use Tests\Concerns\ApiTestHelpers;
use Tests\TestCase;

/**
 * 数据权限中间件 warehouse.access 分支补强（40100 / 40301 / admin 放行 / 各取值来源）。
 */
class EnsureWarehouseAccessTest extends TestCase
{
    use ApiTestHelpers, RefreshDatabase;

    private Warehouse $allowed;

    private Warehouse $forbidden;

    private Material $material;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);

        $this->allowed = $this->makeWarehouse();
        $this->forbidden = $this->makeWarehouse();
        $this->material = Material::factory()->create();
    }

    public function test_guest_request_with_warehouse_id_is_unauthenticated_40100(): void
    {
        $response = $this->postJson('/api/v1/inventory/adjust', [
            'warehouse_id' => $this->allowed->id,
            'material_id' => $this->material->id,
            'delta' => '5',
        ]);

        $response->assertStatus(401);
        $this->assertBusinessCode(40100, $response);
    }

    public function test_body_warehouse_id_out_of_scope_40301(): void
    {
        $this->actingAsRole('warehouse', [$this->allowed->id]);

        $response = $this->apiPost('/api/v1/inventory/adjust', [
            'warehouse_id' => $this->forbidden->id,
            'material_id' => $this->material->id,
            'delta' => '5',
        ]);

        $response->assertStatus(403);
        $this->assertBusinessCode(40301, $response);
        $this->assertSame("无权访问仓库[{$this->forbidden->id}]的数据", $response->json('msg'));
    }

    public function test_warehouse_ids_array_with_out_of_scope_element_40301(): void
    {
        $this->actingAsRole('warehouse', [$this->allowed->id]);

        // 单个 warehouse_id 合法，但 warehouse_ids 数组里混入越权仓库
        $response = $this->apiPost('/api/v1/inventory/adjust', [
            'warehouse_id' => $this->allowed->id,
            'warehouse_ids' => [$this->allowed->id, $this->forbidden->id],
            'material_id' => $this->material->id,
            'delta' => '5',
        ]);

        $this->assertBusinessCode(40301, $response);
        $this->assertSame("无权访问仓库[{$this->forbidden->id}]的数据", $response->json('msg'));
    }

    public function test_warehouse_ids_array_all_allowed_passes(): void
    {
        $this->actingAsRole('warehouse', [$this->allowed->id]);

        $response = $this->apiPost('/api/v1/inventory/adjust', [
            'warehouse_id' => $this->allowed->id,
            'warehouse_ids' => [(string) $this->allowed->id],
            'material_id' => $this->material->id,
            'delta' => '1',
        ]);

        $this->assertOkData($response);
    }

    public function test_admin_passes_any_warehouse(): void
    {
        $this->actingAsRole('admin');

        // admin 无 warehouse_user 绑定，但可访问任意仓库
        $this->assertSame([], $this->actingAsRole('admin')->warehouses()->pluck('warehouse.id')->all());

        $response = $this->apiPost('/api/v1/inventory/adjust', [
            'warehouse_id' => $this->forbidden->id,
            'material_id' => $this->material->id,
            'delta' => '2.5',
            'remark' => '管理员直调',
        ]);

        $data = $this->assertOkData($response);
        $this->assertSame((int) $this->forbidden->id, (int) $data['warehouse_id']);
        $this->assertSame('2.500', $data['after_qty']);
    }

    public function test_route_param_warehouse_id_out_of_scope_40301(): void
    {
        $this->registerProbeRoutes();
        $this->actingAsRole('warehouse', [$this->allowed->id]);

        // 路由参数形式 {warehouse_id}
        $response = $this->getJson("/api/v1/_probe/warehouse-id/{$this->forbidden->id}");
        $this->assertBusinessCode(40301, $response);

        // 路由参数形式 {warehouse}
        $response = $this->getJson("/api/v1/_probe/warehouse/{$this->forbidden->id}");
        $this->assertBusinessCode(40301, $response);

        // 合法仓库放行
        $this->assertOkData($this->getJson("/api/v1/_probe/warehouse-id/{$this->allowed->id}"));
    }

    public function test_route_param_probe_without_login_40100(): void
    {
        $this->registerProbeRoutes();

        // 探针路由只挂 warehouse.access：命中中间件的未登录分支
        $response = $this->getJson("/api/v1/_probe/open/{$this->allowed->id}");
        $response->assertStatus(401);
        $this->assertBusinessCode(40100, $response);
    }

    public function test_non_numeric_warehouse_params_are_ignored(): void
    {
        $this->registerProbeRoutes();
        $this->actingAsRole('warehouse', [$this->allowed->id]);

        // 非数字 / 数组 / 0 值不参与校验，请求放行到处理器
        $this->assertOkData($this->getJson('/api/v1/_probe/warehouse-id/abc'));

        $response = $this->postJson('/api/v1/_probe/warehouse-id/0', [
            'warehouse_ids' => [0, 'abc', ['x' => 1], $this->allowed->id],
        ]);
        $this->assertOkData($response);
    }

    public function test_update_warehouse_route_param_out_of_scope_40301(): void
    {
        // 有 warehouse.update 功能权限、但未被授权该仓库的账号
        $this->actingAsScopedWarehouseAdmin([$this->allowed->id]);

        $response = $this->apiPut("/api/v1/warehouses/{$this->forbidden->id}", [
            'code' => $this->forbidden->code,
            'name' => '越权改名',
            'type' => 'RAW',
            'status' => 1,
        ]);

        $response->assertStatus(403);
        $this->assertBusinessCode(40301, $response);
        $this->assertNotSame('越权改名', (string) Warehouse::query()->find($this->forbidden->id)?->name);

        $response = $this->apiDelete("/api/v1/warehouses/{$this->forbidden->id}");
        $this->assertBusinessCode(40301, $response);
        $this->assertDatabaseHas('warehouse', ['id' => $this->forbidden->id, 'deleted_at' => null]);

        // 授权范围内的仓库可正常更新
        $this->assertOkData($this->apiPut("/api/v1/warehouses/{$this->allowed->id}", [
            'code' => $this->allowed->code,
            'name' => '改成功了',
            'type' => 'RAW',
            'status' => 1,
        ]));
        $this->assertSame('改成功了', Warehouse::query()->find($this->allowed->id)?->name);
    }

    /**
     * 仅挂 warehouse.access 的探针路由（覆盖路由参数与未登录分支）。
     */
    private function registerProbeRoutes(): void
    {
        $handler = fn (Request $request) => ['code' => 0, 'msg' => 'ok', 'data' => 'passed'];

        Route::middleware(['auth:sanctum', 'warehouse.access'])->get('/api/v1/_probe/warehouse-id/{warehouse_id}', $handler);
        Route::middleware(['auth:sanctum', 'warehouse.access'])->post('/api/v1/_probe/warehouse-id/{warehouse_id}', $handler);
        Route::middleware(['auth:sanctum', 'warehouse.access'])->get('/api/v1/_probe/warehouse/{warehouse}', $handler);
        Route::middleware('warehouse.access')->get('/api/v1/_probe/open/{warehouse_id}', $handler);
    }

    /**
     * @param  list<int>  $warehouseIds
     */
    private function actingAsScopedWarehouseAdmin(array $warehouseIds): void
    {
        /** @var Role $role */
        $role = Role::query()->firstOrCreate(['name' => 'qa_warehouse_admin', 'guard_name' => 'web']);
        $codes = ['warehouse.view', 'warehouse.update', 'warehouse.delete', 'inventory.view', 'inventory.adjust'];
        $role->syncPermissions(
            SpatiePermission::query()->where('guard_name', 'web')->whereIn('name', $codes)->get()
        );

        $user = $this->actingAsRole('warehouse', $warehouseIds);
        $user->syncRoles([$role->name]);

        // 该账号不是 admin（无绕过数据权限）
        $this->assertFalse($user->isAdmin());
    }
}
