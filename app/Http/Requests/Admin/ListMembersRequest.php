<?php

namespace App\Http\Requests\Admin;

class ListMembersRequest extends ListPaginatedRequest
{
    protected const BOOLEAN_FIELDS = ['is_active'];

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'keyword' => ['nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
