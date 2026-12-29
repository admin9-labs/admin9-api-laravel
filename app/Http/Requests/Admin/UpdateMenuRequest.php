<?php

namespace App\Http\Requests\Admin;

use App\Models\Menu;
use Illuminate\Validation\Rule;

class UpdateMenuRequest extends StoreMenuRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'name' => ['sometimes', 'required', 'string', 'min:1', 'max:100'],
            'code' => ['sometimes', 'required', 'string', 'max:100', Rule::unique(Menu::class, 'code')->ignore($this->route('menu'))],
        ];
    }
}
