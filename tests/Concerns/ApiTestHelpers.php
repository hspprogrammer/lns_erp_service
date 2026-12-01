<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Feature 测试公共助手。
 *
 * 用法：
 *   $user = $this->actingAsRole('warehouse', [$warehouse->id]);
 *   $data = $this->apiPost('/api/v1/inbound-orders', [...]);
 */
trait ApiTestHelpers
{
    /**
     * 确保角色与权限已同步（幂等）。
     *
     * 注意：不能用 static 标记——RefreshDatabase 每个测试都会回滚，
     * 角色会随事务消失，再 assignRole() 就会抛 RoleDoesNotExist。
     * 这里每次都查一次库，缺了才补种（RolePermissionSeeder 本身幂等）。
     */
    protected function seedPermissions(): void
    {
        if (Role::query()->exists()) {
            return;
        }

        $this->seed(RolePermissionSeeder::class);

        // 清掉 spatie 的权限缓存，避免回滚后仍命中旧缓存
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * 创建并登录一个带角色 + 数据权限的用户。
     *
     * @param  list<int>  $warehouseIds
     */
    protected function actingAsRole(string $role, array $warehouseIds = [], array $attributes = []): User
    {
        $this->seedPermissions();

        /** @var User $user */
        $user = User::factory()->create($attributes);
        $user->assignRole($role);

        if ($warehouseIds !== []) {
            $user->warehouses()->sync($warehouseIds);
        }

        // Sanctum token 认证
        $this->actingAs($user, 'sanctum');

        return $user;
    }

    /**
     * 创建仓库并返回（默认启用原料仓）。
     */
    protected function makeWarehouse(array $attributes = []): Warehouse
    {
        return Warehouse::factory()->create($attributes);
    }

    /**
     * 断言业务成功（code=0）并返回 data。
     */
    protected function assertOkData(TestResponse $response): mixed
    {
        $response->assertOk();
        $json = $response->json();
        $this->assertSame(0, $json['code'] ?? null, '接口未返回 code=0：'.$response->getContent());

        return $json['data'] ?? null;
    }

    /**
     * 断言业务错误码。
     */
    protected function assertBusinessCode(int $code, TestResponse $response): mixed
    {
        $json = $response->json();
        $this->assertSame($code, $json['code'] ?? null, '错误码不符，期望 '.$code.'，实际响应：'.$response->getContent());

        return $json['data'] ?? null;
    }

    protected function apiGet(string $uri, array $query = []): TestResponse
    {
        return $this->getJson($this->withQuery($uri, $query));
    }

    protected function apiPost(string $uri, array $data = []): TestResponse
    {
        return $this->postJson($uri, $data);
    }

    protected function apiPut(string $uri, array $data = []): TestResponse
    {
        return $this->putJson($uri, $data);
    }

    protected function apiDelete(string $uri, array $data = []): TestResponse
    {
        return $this->deleteJson($uri, $data);
    }

    private function withQuery(string $uri, array $query): string
    {
        if ($query === []) {
            return $uri;
        }

        return $uri.(str_contains($uri, '?') ? '&' : '?').http_build_query($query);
    }
}
