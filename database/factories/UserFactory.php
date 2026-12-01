<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Collection;

/**
 * 用户工厂（《开发要求》3.1 角色 / 3.2 数据权限）。
 *
 * 默认密码 password；username 唯一（登录账号，支持 username 或 email 登录）。
 * 说明：原骨架工厂里的 two_factor_* 字段在 users 迁移中并不存在，已移除（否则插入直接报错）。
 *
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * 默认密码（统一 password，测试与演示数据一致）。
     */
    protected static ?string $password = null;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'username' => fake()->unique()->userName(),
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'phone' => fake()->numerify('13#########'),
            'email_verified_at' => now(),
            // hashed cast 会自动加密，这里传明文即可
            'password' => static::$password ??= 'password',
            'status' => 1,
            'remark' => null,
        ];
    }

    /**
     * 指定账号名（seed / 测试登录用）。
     */
    public function username(string $username): static
    {
        return $this->state(fn (): array => ['username' => $username]);
    }

    /**
     * 停用账号（登录应被拒）。
     */
    public function disabled(): static
    {
        return $this->state(fn (): array => ['status' => 0]);
    }

    /**
     * 无邮箱（users.email 可空）。
     */
    public function withoutEmail(): static
    {
        return $this->state(fn (): array => ['email' => null]);
    }

    /**
     * 绑定角色（需先跑 RolePermissionSeeder，否则 spatie 找不到角色会抛异常）。
     */
    public function role(string $role): static
    {
        return $this->afterCreating(fn (User $user): mixed => $user->assignRole($role));
    }

    /**
     * 绑定仓库数据权限（《开发要求》3.2 warehouse_user）。
     *
     * @param  int|list<int>|Collection<int, Warehouse>|list<Warehouse>  $warehouses
     */
    public function withWarehouses(int|array|Collection $warehouses): static
    {
        return $this->afterCreating(function (User $user) use ($warehouses): void {
            $ids = match (true) {
                is_int($warehouses) => [$warehouses],
                $warehouses instanceof Collection => $warehouses->map(fn ($w) => $w instanceof Warehouse ? $w->id : (int) $w)->all(),
                default => array_map(fn ($w) => $w instanceof Warehouse ? (int) $w->id : (int) $w, $warehouses),
            };

            $user->warehouses()->syncWithoutDetaching(array_values(array_filter(array_map('intval', $ids))));
        });
    }
}
