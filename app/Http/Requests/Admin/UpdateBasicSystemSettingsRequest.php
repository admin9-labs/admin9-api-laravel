<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\Attributes\FailOnUnknownFields;
use Mitoop\LaravelEfficientFormRequest\EfficientFormRequest;

#[FailOnUnknownFields]
class UpdateBasicSystemSettingsRequest extends EfficientFormRequest
{
    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'system_name' => ['required', 'string', 'max:100'],
            'copyright' => ['present', 'nullable', 'string', 'max:1000'],
            'icp_filing_number' => ['present', 'nullable', 'string', 'max:100'],
        ];
    }
}
