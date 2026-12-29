<?php

namespace App\Http\Resources\Admin;

use App\Models\Menu;
use App\Models\Permission;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Mitoop\Http\Resources\Resource;

/**
 * @mixin Menu
 */
class MenuResource extends Resource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Collection<int, Permission> $permissions */
        $permissions = $this->resource->relationLoaded('permissions')
            ? $this->resource->getRelation('permissions')->sortBy([['sort', 'asc'], ['name', 'asc']])->values()
            : collect();

        return [
            'id' => $this->id,
            'parent_id' => $this->parent_id === null ? null : (int) $this->parent_id,
            'name' => $this->name,
            'code' => $this->code,
            'path' => $this->path,
            'component' => $this->component,
            'icon' => $this->icon,
            'type' => $this->type,
            'permissions' => $permissions->map(static fn (Permission $permission): array => [
                'id' => $permission->id,
                'name' => $permission->name,
                'display_name' => $permission->display_name,
                'is_active' => $permission->is_active,
            ])->all(),
            'sort' => (int) $this->sort,
            'is_visible' => $this->is_visible,
            'is_active' => $this->is_active,
            'created_at' => $this->created_at?->format('Y-m-d H:i:s'),
            'updated_at' => $this->updated_at?->format('Y-m-d H:i:s'),
        ];
    }
}
