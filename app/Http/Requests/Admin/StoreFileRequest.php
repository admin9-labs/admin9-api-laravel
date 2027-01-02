<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\ApiRequest;
use App\Support\FileUploadPolicy;
use Illuminate\Validation\Rule;

class StoreFileRequest extends ApiRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $types = app(FileUploadPolicy::class)->types();

        return [
            'file' => ['required', 'file'],
            'type' => ['prohibited'],
            'allowed_types' => ['sometimes', 'array', 'list', 'min:1', 'max:'.count($types)],
            'allowed_types.*' => ['required', 'string', 'distinct', Rule::in($types)],
            'directory_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ];
    }
}
