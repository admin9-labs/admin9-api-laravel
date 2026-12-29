<?php

namespace App\Http\Filters;

use Mitoop\LaravelQueryBuilder\AbstractFilter;
use Mitoop\LaravelQueryBuilder\ValueResolvers\Like;

class FileFilter extends AbstractFilter
{
    protected function rules(): array
    {
        return [
            'keyword:name|like' => new Like,
            'types:type|in',
            'ungrouped:directory_id|is_null',
            'directory_id',
        ];
    }

    protected function sorts(): array
    {
        return ['id' => 'desc'];
    }
}
