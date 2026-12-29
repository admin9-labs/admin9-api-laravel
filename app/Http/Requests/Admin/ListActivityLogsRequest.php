<?php

namespace App\Http\Requests\Admin;

use App\Http\Filters\ActivityLogFilter;

class ListActivityLogsRequest extends ListPaginatedRequest
{
    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'sorts' => $this->sortRules(new ActivityLogFilter),
            'log_name' => ['nullable', 'string', 'max:255'],
            'event' => ['nullable', 'string', 'max:255'],
            'subject_type' => ['nullable', 'string', 'max:255'],
            'subject_id' => ['nullable', 'integer', 'min:1'],
            'causer_id' => ['nullable', 'integer', 'min:1'],
            'created_at' => ['nullable', 'array', 'list', 'size:2'],
            'created_at.*' => ['bail', 'required', 'date_format:Y-m-d', 'after_or_equal:created_at.0'],
        ];
    }
}
