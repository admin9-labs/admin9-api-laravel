<?php

namespace App\Http\Requests\Admin;

use App\Http\Filters\SystemConfigFilter;

class ListSystemConfigsRequest extends ListPaginatedRequest
{
    protected const BOOLEAN_FIELDS = ['is_public', 'is_active'];

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'sorts' => $this->sortRules(new SystemConfigFilter),
            'key' => ['nullable', 'string', 'max:150'],
            'name' => ['nullable', 'string', 'max:100'],
            'config_group' => ['nullable', 'string', 'max:100'],
            'type' => ['nullable', 'string', 'max:30'],
            'keyword' => ['nullable', 'string', 'max:255'],
            'is_public' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }
}
