<?php

namespace App\Http\Requests\Admin;

use App\Http\Filters\DictionaryTypeFilter;

class ListDictionaryTypesRequest extends ListPaginatedRequest
{
    protected const BOOLEAN_FIELDS = ['is_active'];

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'sorts' => $this->sortRules(new DictionaryTypeFilter),
            'name' => ['nullable', 'string', 'max:100'],
            'code' => ['nullable', 'string', 'max:100'],
            'keyword' => ['nullable', 'string', 'max:255'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }
}
