<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\ApiRequest;
use Illuminate\Validation\Validator;

abstract class UpdateSystemSettingsRequest extends ApiRequest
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
