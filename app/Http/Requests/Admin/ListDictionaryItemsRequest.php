<?php

namespace App\Http\Requests\Admin;

use App\Http\Filters\DictionaryItemFilter;

class ListDictionaryItemsRequest extends ListPaginatedRequest
{
    protected const BOOLEAN_FIELDS = ['is_active'];

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'sorts' => $this->sortRules(new DictionaryItemFilter),
            'dictionary_type_id' => ['nullable', 'integer', 'min:1'],
            'type_code' => ['nullable', 'string', 'max:100'],
            'code' => ['nullable', 'string', 'max:100'],
            'name' => ['nullable', 'string', 'max:100'],
            'value' => ['nullable', 'string', 'max:255'],
            'keyword' => ['nullable', 'string', 'max:255'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }
}
