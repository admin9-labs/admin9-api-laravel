<?php

namespace App\Http\Requests\Admin;

use App\Http\Filters\LoginLogFilter;

class ListLoginLogsRequest extends ListPaginatedRequest
{
    protected const BOOLEAN_FIELDS = ['successful'];

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'sorts' => $this->sortRules(new LoginLogFilter),
            'guard' => ['nullable', 'string', 'max:255'],
            'event' => ['nullable', 'string', 'max:255'],
            'account' => ['nullable', 'string', 'max:255'],
            'subject_id' => ['nullable', 'integer', 'min:1'],
            'ip_address' => ['nullable', 'ip'],
            'successful' => ['nullable', 'boolean'],
            'created_at' => ['nullable', 'array', 'list', 'size:2'],
            'created_at.*' => ['bail', 'required', 'date_format:Y-m-d', 'after_or_equal:created_at.0'],
        ];
    }
}
