<?php

namespace App\Http\Requests\Admin;

use App\Models\FileDirectory;
use App\Support\FileUploadPolicy;
use Illuminate\Validation\Rule;

class ListFileRequest extends ListPaginatedRequest
{
    protected const BOOLEAN_FIELDS = ['ungrouped'];

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $types = app(FileUploadPolicy::class)->types();

        return [
            ...parent::rules(),
            'keyword' => ['nullable', 'string', 'max:255'],
            'types' => ['sometimes', 'array', 'list', 'min:1', 'max:'.count($types)],
            'types.*' => ['required', 'string', 'distinct', Rule::in($types)],
            'ungrouped' => ['sometimes', 'boolean', 'prohibits:directory_id'],
            'directory_id' => ['sometimes', 'integer', Rule::exists(FileDirectory::class, 'id')],
        ];
    }
}
