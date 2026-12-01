<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * 用户出参（B 组）。字段名与 users 列一致（snake_case）。
 *
 * roles / warehouses / warehouse_ids 在对应关系已加载时输出（列表与详情均带）；
 * additional(['with_access' => true]) 时附加 permissions / accessible_warehouses
 * （供 /auth/me 与用户详情）。
 *
 * @mixin User
 */
class UserResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $withAccess = (bool) ($this->additional['with_access'] ?? false);

        return [
            'id' => (int) $this->resource->id,
            'username' => $this->resource->username,
            'name' => $this->resource->name,
            'email' => $this->resource->email,
            'phone' => $this->resource->phone,
            'status' => (int) $this->resource->status,
            'remark' => $this->resource->remark,
            'last_login_at' => $this->resource->last_login_at?->toIso8601String(),
            'created_at' => $this->resource->created_at?->toIso8601String(),
            'updated_at' => $this->resource->updated_at?->toIso8601String(),
            // 派生：角色码列表 / warehouse_user 直授仓库（id+code+name 与 id 两种形态都给）
            'roles' => $this->whenLoaded('roles', fn (): array => $this->resource->getRoleNames()->all()),
            'warehouses' => $this->whenLoaded('warehouses', fn (): array => $this->resource->warehouses
                ->map(fn (Warehouse $w): array => [
                    'id' => (int) $w->id,
                    'code' => $w->code,
                    'name' => $w->name,
                ])
                ->values()
                ->all()),
            'warehouse_ids' => $this->whenLoaded('warehouses', fn (): array => $this->resource->warehouses
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all()),
            // 派生：with_access 时的完整权限与实际可访问仓库（admin 为全量）
            'permissions' => $this->when($withAccess, fn (): array => $this->resource
                ->getAllPermissions()->pluck('name')->sort()->values()->all()),
            'accessible_warehouses' => $this->when($withAccess, fn (): array => $this->resource
                ->accessibleWarehouses()
                ->map(fn (Warehouse $w): array => [
                    'id' => (int) $w->id,
                    'code' => $w->code,
                    'name' => $w->name,
                    'type' => $w->type->value,
                    'type_label' => $w->type->label(),
                ])
                ->values()
                ->all()),
        ];
    }
}
