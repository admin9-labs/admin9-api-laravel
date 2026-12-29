<?php

namespace App\Http\Requests\Admin;

use App\Models\Menu;
use App\Rules\AssignmentIdList;
use Illuminate\Foundation\Http\Attributes\FailOnUnknownFields;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Mitoop\LaravelEfficientFormRequest\EfficientFormRequest;

#[FailOnUnknownFields]
class StoreMenuRequest extends EfficientFormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'parent_id' => ['nullable', 'integer'],
            'name' => ['required', 'string', 'min:1', 'max:100'],
            'code' => ['required', 'string', 'max:100', Rule::unique(Menu::class, 'code')],
            'path' => ['nullable', 'string', 'max:255'],
            'component' => ['nullable', 'string', 'max:255'],
            'icon' => ['nullable', 'string', 'max:100', 'regex:/^(?:icon-)?[a-z][a-z0-9-]*$/'],
            'type' => ['sometimes', 'string', Rule::in(Menu::allowedTypes())],
            'permission_ids' => ['sometimes', 'array', 'list'],
            'permission_ids.*' => ['bail', 'required', 'integer:strict', 'min:1', 'distinct'],
            'sort' => ['sometimes', 'integer', 'min:0', 'max:4294967295'],
            'is_visible' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [new AssignmentIdList($this, 'permission_ids')];
    }
}
