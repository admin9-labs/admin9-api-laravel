<?php

namespace App\Http\Requests\Admin;

use App\Support\Admin\ReservedAdminRole;
use Illuminate\Validation\Rule;
use Spatie\Permission\Models\Role;

class UpdateRoleRequest extends StoreRoleRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'name' => ['sometimes', 'required', 'string', 'min:1', 'max:100', Rule::notIn(ReservedAdminRole::names()), Rule::unique(Role::class, 'name')->where('guard_name', 'admin')->ignore($this->route('role'))],
        ];
    }
}
