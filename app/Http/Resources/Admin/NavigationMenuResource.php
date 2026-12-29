<?php

namespace App\Http\Resources\Admin;

use App\Models\Menu;
use Illuminate\Http\Request;
use Mitoop\Http\Resources\Resource;

/**
 * @mixin Menu
 */
class NavigationMenuResource extends Resource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'code' => $this->code,
            'type' => $this->type,
            'path' => $this->path,
            'component' => $this->component,
            'icon' => $this->icon,
            'children' => self::collection($this->whenLoaded('children')),
        ];
    }
}
