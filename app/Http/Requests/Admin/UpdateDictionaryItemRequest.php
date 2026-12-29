<?php

namespace App\Http\Requests\Admin;

use App\Models\DictionaryItem;
use App\Models\DictionaryType;
use App\Rules\JsonEncodable;
use Illuminate\Validation\Rule;
use Mitoop\LaravelEfficientFormRequest\EfficientFormRequest;

class UpdateDictionaryItemRequest extends EfficientFormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $dictionaryItem = $this->route('dictionary_item');
        $dictionaryTypeId = $this->input(
            'dictionary_type_id',
            $dictionaryItem instanceof DictionaryItem ? $dictionaryItem->dictionary_type_id : null
        );

        return [
            'dictionary_type_id' => ['sometimes', 'required', 'integer', Rule::exists(DictionaryType::class, 'id')],
            'name' => ['sometimes', 'required', 'string', 'min:1', 'max:100'],
            'code' => ['sometimes', 'required', 'string', 'max:100', 'regex:/^[a-z][a-z0-9_\.\-]*$/', Rule::unique(DictionaryItem::class, 'code')->where('dictionary_type_id', $dictionaryTypeId)->ignore($dictionaryItem)],
            'value' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:1000'],
            'meta' => ['nullable', 'array', new JsonEncodable(DictionaryItem::writableMetaDepth())],
            'sort' => ['sometimes', 'integer', 'min:0', 'max:4294967295'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
