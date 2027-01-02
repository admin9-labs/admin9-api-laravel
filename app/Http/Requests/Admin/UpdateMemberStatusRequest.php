<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\ApiRequest;

class UpdateMemberStatusRequest extends ApiRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'is_active' => ['required', 'boolean'],
        ];
    }
}
