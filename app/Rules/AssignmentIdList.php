<?php

namespace App\Rules;

use Illuminate\Http\Request;
use Illuminate\Validation\Validator;

final class AssignmentIdList
{
    public function __construct(private Request $request, private string $attribute) {}

    public function __invoke(Validator $validator): void
    {
        foreach (array_keys($this->request->query() + $this->request->allFiles()) as $field) {
            $key = is_string($field) && preg_match('/^[a-zA-Z_][a-zA-Z0-9_-]*$/D', $field) ? $field : 'query';
            $validator->addFailure($key, 'Prohibited');
        }

        foreach ($this->request->request->keys() as $field) {
            if (is_string($field) && (in_array($field, ['_method', '_token'], true) || str_ends_with($field, '_confirmation'))) {
                $validator->addFailure($field, 'Prohibited');
            }
        }

        if (! $this->request->isJson() || $validator->errors()->isNotEmpty()) {
            return;
        }

        // Laravel decodes both {} and [] as arrays, but only [] may clear assignments.
        $body = json_decode($this->request->getContent());
        if (! is_object($body)) {
            $validator->errors()->add('body', 'The request body must be a JSON object.');

            return;
        }

        if (is_object($body->{$this->attribute} ?? null)) {
            $validator->addFailure($this->attribute, 'List');
        }
    }
}
