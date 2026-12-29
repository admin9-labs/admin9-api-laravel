<?php

namespace App\Http\Requests\Admin;

use Illuminate\Validation\Validator;
use Mitoop\LaravelEfficientFormRequest\EfficientFormRequest;

abstract class UpdateSystemSettingsRequest extends EfficientFormRequest
{
    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            foreach (array_diff_key($this->all(), $validator->getRules()) as $field => $value) {
                $validator->addFailure((string) $field, 'Prohibited');
            }
        }];
    }
}
