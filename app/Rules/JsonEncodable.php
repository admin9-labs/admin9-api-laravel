<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

final class JsonEncodable implements ValidationRule
{
    public function __construct(private readonly int $depth = 512) {}

    /**
     * Run the validation rule.
     *
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (json_encode($value, depth: $this->depth) === false) {
            $fail('The :attribute field must be encodable as JSON.');
        }
    }
}
