<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\Permission as PermissionCode;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Spatie\Permission\Models\Role;

/**
 * 角色出参（B 组）。name 为 spatie roles.name 列；label / permissions / user_count 为派生字段。
 *
 * @mixin Role
 */
class RoleResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->resource->id,
            'name' => $this->resource->name,
            // 派生：中文名（内置角色取 Permission::ROLE_LABELS，自定义角色回退为 name）
            'label' => PermissionCode::roleLabel((string) $this->resource->name),
            // 派生：权限码列表（permissions 关系已加载时不产生额外查询）
            'permissions' => $this->whenLoaded(
                'permissions',
                fn (): array => $this->resource->permissions->pluck('name')->sort()->values()->all(),
            ),
            // 派生：角色下用户数（withCount('users')）
            'user_count' => (int) ($this->resource->users_count ?? 0),
        ];
    }
}
