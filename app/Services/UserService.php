<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ErrorCode;
use App\Enums\Permission as PermissionCode;
use App\Exceptions\BusinessException;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Guard;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * 用户与角色管理服务（《开发要求》3.1 / 3.2 / 9.2，B 组）。
 *
 * - 角色分配走 spatie（syncRoles），数据权限走 warehouse_user（sync）；
 * - 保护规则：不能删除自己；不能删除 admin 角色 / admin 用户；
 *   不能修改自己的角色与状态（防自锁）；admin 角色权限不可裁剪（恒为全量）。
 */
class UserService
{
    // ---------- 用户 ----------

    /**
     * 用户分页：keyword（账号/姓名/手机/邮箱）、status、role。
     *
     * @param  array{keyword?: string|null, status?: int|string|null, role?: string|null, page: int, size: int}  $filters
     * @return LengthAwarePaginator<int, User>
     */
    public function paginate(array $filters): LengthAwarePaginator
    {
        $query = User::query()->with(['roles', 'warehouses']);

        $keyword = trim((string) ($filters['keyword'] ?? ''));
        if ($keyword !== '') {
            $like = '%'.$keyword.'%';
            $query->where(function ($q) use ($like): void {
                $q->where('username', 'like', $like)
                    ->orWhere('name', 'like', $like)
                    ->orWhere('phone', 'like', $like)
                    ->orWhere('email', 'like', $like);
            });
        }

        if (isset($filters['status']) && $filters['status'] !== '' && $filters['status'] !== null) {
            $query->where('status', (int) $filters['status']);
        }

        $role = trim((string) ($filters['role'] ?? ''));
        if ($role !== '') {
            $query->role($role);
        }

        return $query->orderByDesc('id')->paginate($filters['size'], ['*'], 'page', $filters['page']);
    }

    /**
     * 新建用户 + 角色 + 数据权限仓库。
     *
     * @param  array<string, mixed>  $data  含 roles / warehouse_ids
     */
    public function create(array $data): User
    {
        return DB::transaction(function () use ($data): User {
            /** @var User $user */
            $user = User::query()->create([
                'username' => $data['username'],
                'name' => $data['name'],
                'email' => $data['email'] ?? null,
                'phone' => $data['phone'] ?? null,
                'password' => $data['password'],
                'status' => (int) ($data['status'] ?? 1),
                'remark' => $data['remark'] ?? null,
            ]);

            $user->syncRoles($data['roles'] ?? []);
            $user->warehouses()->sync($data['warehouse_ids'] ?? []);

            return $user->load('roles');
        });
    }

    /**
     * 更新用户（username/password 不在此改；roles / warehouse_ids 传了才同步）。
     *
     * @param  array<string, mixed>  $data
     */
    public function update(User $user, array $data, User $actor): User
    {
        $isSelf = (int) $user->id === (int) $actor->id;

        if ($isSelf && (array_key_exists('roles', $data) || array_key_exists('status', $data))) {
            throw new BusinessException('不能修改自己的角色或启用状态，请由其他管理员操作', ErrorCode::BUSINESS_CONFLICT);
        }

        return DB::transaction(function () use ($user, $data, $actor): User {
            $user->fill([
                'name' => $data['name'] ?? $user->name,
                'email' => array_key_exists('email', $data) ? $data['email'] : $user->email,
                'phone' => array_key_exists('phone', $data) ? $data['phone'] : $user->phone,
                'remark' => array_key_exists('remark', $data) ? $data['remark'] : $user->remark,
            ]);

            if (! ((int) $user->id === (int) $actor->id)) {
                $user->status = (int) ($data['status'] ?? $user->status);
            }

            $user->save();

            // 停用即吊销 Token：否则已签发的 Bearer Token 在过期前仍可继续访问（安全缺口）。
            // 兜底见 App\Http\Middleware\EnsureUserActive。
            if (! $user->isActive()) {
                $user->tokens()->delete();
            }

            if (array_key_exists('roles', $data)) {
                $user->syncRoles($data['roles'] ?? []);
            }

            if (array_key_exists('warehouse_ids', $data)) {
                $user->warehouses()->sync($data['warehouse_ids'] ?? []);
            }

            return $user->refresh()->load('roles');
        });
    }

    /**
     * 删除用户（软删）：禁止删自己、禁止删 admin 用户；同时吊销其全部 token。
     */
    public function delete(User $user, User $actor): void
    {
        if ((int) $user->id === (int) $actor->id) {
            throw new BusinessException('不能删除当前登录的自己', ErrorCode::BUSINESS_CONFLICT);
        }

        if ($user->hasRole(User::ROLE_ADMIN)) {
            throw new BusinessException('管理员用户不允许删除，可先调整其角色或停用', ErrorCode::BUSINESS_CONFLICT);
        }

        $user->tokens()->delete();
        $user->delete();
    }

    /**
     * 管理员重置密码。
     */
    public function resetPassword(User $user, string $password): void
    {
        $user->forceFill(['password' => $password])->save();
        // 密码已重置，吊销旧 token 强制重新登录
        $user->tokens()->delete();
    }

    /**
     * 同步用户数据权限仓库（PUT /users/{id}/warehouses）。
     *
     * @param  list<int>  $warehouseIds
     * @return list<int>
     */
    public function syncWarehouses(User $user, array $warehouseIds): array
    {
        $user->warehouses()->sync($warehouseIds);

        return $user->warehouses()->orderBy('warehouse.id')->pluck('warehouse.id')->map(fn ($id) => (int) $id)->all();
    }

    // ---------- 角色 ----------

    /**
     * 全部角色（含权限码与用户数）。
     *
     * @return Collection<int, Role>
     */
    public function allRoles(): Collection
    {
        return Role::query()->with('permissions')->withCount('users')->orderBy('id')->get();
    }

    /**
     * 新建角色并同步权限（权限码合法性由 FormRequest Rule::in(Permission::all()) 校验）。
     *
     * @param  array{name: string, permissions?: list<string>, remark?: string|null}  $data
     */
    public function createRole(array $data): Role
    {
        $role = Role::query()->create([
            'name' => $data['name'],
            'guard_name' => $this->guardName(),
        ]);

        $role->syncPermissions($this->resolvePermissions($data['permissions'] ?? []));
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $role->load('permissions');
    }

    /**
     * 更新角色：admin 角色不可修改；不能重命名自己持有的角色。
     *
     * @param  array{name?: string, permissions?: list<string>}  $data
     */
    public function updateRole(Role $role, array $data, User $actor): Role
    {
        if ($role->name === PermissionCode::ROLE_ADMIN) {
            throw new BusinessException('内置 admin 角色不可修改', ErrorCode::BUSINESS_CONFLICT);
        }

        $newName = isset($data['name']) ? (string) $data['name'] : $role->name;

        if ($newName !== $role->name && $actor->hasRole($role->name)) {
            throw new BusinessException('不能重命名自己持有的角色', ErrorCode::BUSINESS_CONFLICT);
        }

        $role->name = $newName;
        $role->save();

        if (array_key_exists('permissions', $data)) {
            $role->syncPermissions($this->resolvePermissions($data['permissions'] ?? []));
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }

        return $role->load('permissions');
    }

    /**
     * 删除角色：禁止删 admin 角色与自己持有的角色；角色下仍有用户时拒绝。
     */
    public function deleteRole(Role $role, User $actor): void
    {
        if ($role->name === PermissionCode::ROLE_ADMIN) {
            throw new BusinessException('内置 admin 角色不允许删除', ErrorCode::BUSINESS_CONFLICT);
        }

        if ($actor->hasRole($role->name)) {
            throw new BusinessException('不能删除自己持有的角色', ErrorCode::BUSINESS_CONFLICT);
        }

        if ($role->users()->exists()) {
            throw new BusinessException('该角色下仍有用户，请先调整用户角色', ErrorCode::BUSINESS_CONFLICT);
        }

        $role->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    // ---------- 内部 ----------

    /**
     * 本项目角色/权限统一使用的 guard（与 RolePermissionSeeder、User 侧 spatie 解析一致）。
     *
     * 不能用 config('auth.defaults.guard')：auth:sanctum 认证成功后
     * Auth::shouldUse('sanctum') 会把该配置在运行时改成 sanctum，导致查不到 web guard 的权限。
     */
    private function guardName(): string
    {
        return Guard::getDefaultName(User::class);
    }

    /**
     * 权限码解析为 Permission 模型（显式指定 guard）。
     *
     * spatie 的 syncPermissions(字符串) 会按「当前默认 guard」解析权限名，
     * 而 Sanctum 认证后默认 guard 变为 sanctum（roles/permissions 只存在于 web guard），
     * 传字符串会抛 PermissionDoesNotExist，这里改为显式按 web guard 查询后传模型。
     *
     * @param  list<string>  $codes
     * @return Collection<int, Permission>
     */
    private function resolvePermissions(array $codes): Collection
    {
        if ($codes === []) {
            return new Collection;
        }

        return Permission::query()
            ->where('guard_name', $this->guardName())
            ->whereIn('name', array_values(array_unique($codes)))
            ->get();
    }
}
