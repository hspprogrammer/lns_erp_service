<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ErrorCode;
use App\Exceptions\BusinessException;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasRoles, Notifiable, SoftDeletes;

    public const ROLE_ADMIN = 'admin';

    public const ROLE_PROJECT_MANAGER = 'project_manager';

    public const ROLE_WAREHOUSE = 'warehouse';

    public const ROLE_ELEC_DESIGN = 'elec_design';

    public const ROLE_MECH_DESIGN = 'mech_design';

    public const ROLE_PURCHASE = 'purchase';

    /**
     * spatie 权限守卫固定为 web。
     *
     * 本项目所有角色/权限都以 web guard 落库；auth:sanctum 认证成功后
     * Auth::shouldUse('sanctum') 会在运行时把默认 guard 改成 sanctum，
     * 若不固定，spatie 的 Guard::getDefaultName(User) 会返回 sanctum，
     * 导致新建角色 guard 漂移、按名字查不到既有权限。
     */
    protected $guard_name = 'web';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'username',
        'name',
        'email',
        'phone',
        'password',
        'status',
        'remark',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password' => 'hashed',
            'status' => 'integer',
        ];
    }

    /**
     * 数据权限：用户可操作的仓库（warehouse_user pivot）。
     */
    public function warehouses(): BelongsToMany
    {
        return $this->belongsToMany(Warehouse::class, 'warehouse_user', 'user_id', 'warehouse_id')
            ->withTimestamps();
    }

    /**
     * 统一获取可访问仓库 ID（《开发要求》3.2）。
     * admin 可访问全部仓库，其余按 warehouse_user 授权。
     *
     * @return list<int>
     */
    public function accessibleWarehouseIds(): array
    {
        if ($this->isAdmin()) {
            return Warehouse::query()->pluck('id')->map(fn ($id) => (int) $id)->all();
        }

        return $this->warehouses()->pluck('warehouse.id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * 可访问仓库模型（前端仓库选择器数据源）。
     *
     * @return Collection<int, Warehouse>
     */
    public function accessibleWarehouses(): Collection
    {
        if ($this->isAdmin()) {
            return Warehouse::query()->orderBy('code')->get();
        }

        return $this->warehouses()->orderBy('warehouse.code')->get();
    }

    public function canAccessWarehouse(int|string|null $warehouseId): bool
    {
        if ($warehouseId === null || (int) $warehouseId <= 0) {
            return false;
        }

        return in_array((int) $warehouseId, $this->accessibleWarehouseIds(), true);
    }

    /**
     * 断言仓库数据权限，越权抛 40301。
     */
    public function assertCanAccessWarehouse(int|string|null $warehouseId): void
    {
        if (! $this->canAccessWarehouse($warehouseId)) {
            throw new BusinessException(
                sprintf('无权访问仓库[%s]的数据', (string) $warehouseId),
                ErrorCode::DATA_FORBIDDEN,
            );
        }
    }

    public function isAdmin(): bool
    {
        return $this->hasRole(self::ROLE_ADMIN);
    }

    public function isActive(): bool
    {
        return (int) $this->status === 1;
    }
}
