<?php

namespace App\Support\Admin;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

final class UniqueField
{
    /**
     * @template T of Model
     *
     * @param  T  $model
     * @return T
     */
    public static function save(Model $model, string $field, string ...$scope): Model
    {
        try {
            $model->save();
        } catch (UniqueConstraintViolationException $exception) {
            // After the model write, a unique violation belongs to a listener such as the audit log.
            if ($model->wasRecentlyCreated || $model->wasChanged()) {
                throw $exception;
            }

            $table = $model->getTable();
            $columns = [$field, ...$scope];
            $index = $table.'_'.implode('_', $columns).'_unique';

            // Laravel strips the table qualifier from SQLite's column list.
            $matchesSqlite = $exception->columns === $columns
                && str_contains($exception->errorInfo[2] ?? '', ": {$table}.");

            if (($exception->index !== $index && ! $matchesSqlite)
                || ! in_array($model->getAttribute($field), $exception->getBindings(), true)) {
                throw $exception;
            }

            throw ValidationException::withMessages([
                $field => [__('validation.unique', ['attribute' => $field])],
            ]);
        }

        return $model;
    }
}
