<?php

namespace App\Http\Requests\Admin;

use App\Models\Member;
use App\Rules\NotEmailAddress;
use App\Support\Security\PasswordPolicy;
use Illuminate\Validation\Rule;
use Mitoop\LaravelEfficientFormRequest\EfficientFormRequest;

class StoreMemberRequest extends EfficientFormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'nullable',
                'required_without:mobile',
                'email',
                'max:255',
                Rule::unique(Member::class, 'email'),
                Rule::unique(Member::class, 'mobile'),
            ],
            'mobile' => [
                'nullable',
                'required_without:email',
                'string',
                'max:32',
                new NotEmailAddress,
                Rule::unique(Member::class, 'mobile'),
                Rule::unique(Member::class, 'email'),
            ],
            'password' => PasswordPolicy::rules(confirmed: true),
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
