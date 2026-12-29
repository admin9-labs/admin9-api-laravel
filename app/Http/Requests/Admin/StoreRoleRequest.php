<?php

namespace App\Http\Requests\Admin;

use App\Rules\AssignmentIdList;
use App\Support\Admin\ReservedAdminRole;
use Illuminate\Foundation\Http\Attributes\FailOnUnknownFields;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Mitoop\LaravelEfficientFormRequest\EfficientFormRequest;
use Spatie\Permission\Models\Role;

#[FailOnUnknownFields]
class StoreRoleRequest extends EfficientFormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:1', 'max:100', Rule::notIn(ReservedAdminRole::names()), Rule::unique(Role::class, 'name')->where('guard_name', 'admin')],
            'permission_ids' => ['sometimes', 'array', 'list'],
            'permission_ids.*' => ['bail', 'required', 'integer:strict', 'min:1', 'distinct'],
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
