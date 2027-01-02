<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\ApiRequest;
use App\Rules\AssignmentIdList;
use Illuminate\Foundation\Http\Attributes\FailOnUnknownFields;
use Illuminate\Validation\Validator;

#[FailOnUnknownFields]
class SyncUserRolesRequest extends ApiRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'role_ids' => ['present', 'array', 'list'],
            'role_ids.*' => ['bail', 'required', 'integer:strict', 'min:1', 'distinct'],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [new AssignmentIdList($this, 'role_ids')];
    }
}
