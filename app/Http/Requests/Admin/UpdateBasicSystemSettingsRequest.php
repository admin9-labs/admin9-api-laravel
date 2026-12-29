<?php

namespace App\Http\Requests\Admin;

class UpdateBasicSystemSettingsRequest extends UpdateSystemSettingsRequest
{
    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'system_name' => ['required', 'string', 'min:1', 'max:100'],
            'copyright' => ['present', 'nullable', 'string', 'max:1000'],
            'icp_filing_number' => ['present', 'nullable', 'string', 'max:100'],
        ];
    }
}
