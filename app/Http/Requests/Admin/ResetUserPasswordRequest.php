<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\ApiRequest;
use App\Support\Security\PasswordPolicy;
use Illuminate\Contracts\Validation\ValidationRule;

class ResetUserPasswordRequest extends ApiRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'password' => PasswordPolicy::rules(confirmed: true),
        ];
    }
}
