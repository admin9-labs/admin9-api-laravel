<?php

namespace App\Http\Requests\Admin;

use Illuminate\Validation\Validator;
use Mitoop\LaravelEfficientFormRequest\EfficientFormRequest;
use Mitoop\LaravelQueryBuilder\AbstractFilter;
use Mitoop\LaravelQueryBuilder\ValueResolvers\Like;

class ListPaginatedRequest extends EfficientFormRequest
{
    public const DEFAULT_PAGE_SIZE = 15;

    private const MAX_PAGE_SIZE = 100;

    protected const BOOLEAN_FIELDS = [];

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'page' => ['sometimes', 'integer', 'min:1', 'max:2147483647'],
            'page_size' => ['sometimes', 'integer', 'min:1', 'max:'.self::MAX_PAGE_SIZE],
        ];
    }

    /**
     * @return array<int, string>
     */
    protected function sortRules(AbstractFilter $filter): array
    {
        $fields = implode('|', array_map(static fn (string $field): string => preg_quote($field, '/'), $filter->allowedSorts()));

        return ['nullable', 'string', 'max:255', "regex:/^-?(?:{$fields})(?:,-?(?:{$fields}))*$/"];
    }

    /**
     * @return array<string, mixed>
     */
    public function validationData(): array
    {
        $query = $this->query() + ['page' => 1, 'page_size' => self::DEFAULT_PAGE_SIZE];

        foreach (static::BOOLEAN_FIELDS as $field) {
            if (in_array($query[$field] ?? null, ['true', 'false'], true)) {
                $query[$field] = $query[$field] === 'true';
            }
        }

        return $query;
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            foreach (array_diff_key($this->query(), $validator->getRules()) as $field => $value) {
                $key = is_string($field) && preg_match('/^[a-zA-Z_][a-zA-Z0-9_-]*$/D', $field) ? $field : 'query';
                $validator->addFailure($key, 'Prohibited');
            }

            $keyword = $this->query('keyword');
            if ($validator->errors()->isEmpty() && is_string($keyword) && (new Like)->resolve($keyword) === '') {
                $validator->errors()->add('keyword', 'The keyword field must contain a searchable character.');
            }
        }];
    }

    /**
     * @return array{perPage: int, page: int}
     */
    public function pagination(): array
    {
        return ['perPage' => (int) $this->validated('page_size'), 'page' => (int) $this->validated('page')];
    }
}
