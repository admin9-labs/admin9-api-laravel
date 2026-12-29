<?php

namespace App\Models;

use App\Models\Concerns\LogsAdminActivity;
use App\Models\Traits\HasModelDefaults;
use App\Support\Security\SensitiveDataSanitizer;
use Database\Factories\SystemConfigFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use JsonException;

#[Fillable(['name', 'key', 'value', 'type', 'config_group', 'description', 'is_public', 'is_active', 'sort'])]
class SystemConfig extends Model
{
    /** @use HasFactory<SystemConfigFactory> */
    use HasFactory, HasModelDefaults, LogsAdminActivity;

    public const TYPE_STRING = 'string';

    public const TYPE_TEXT = 'text';

    public const TYPE_INTEGER = 'integer';

    public const TYPE_BOOLEAN = 'boolean';

    public const TYPE_JSON = 'json';

    protected $attributes = [
        'type' => self::TYPE_STRING,
        'config_group' => 'default',
        'is_public' => false,
        'is_active' => true,
        'sort' => 0,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_public' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function allowedTypes(): array
    {
        return [
            self::TYPE_STRING,
            self::TYPE_TEXT,
            self::TYPE_INTEGER,
            self::TYPE_BOOLEAN,
            self::TYPE_JSON,
        ];
    }

    public static function containsSensitiveConfiguration(mixed $value): bool
    {
        return SensitiveDataSanitizer::containsSensitiveTerm($value);
    }

    /**
     * @throws JsonException
     */
    public static function decodeJsonValue(string $value): mixed
    {
        // Reserve three levels for the response envelope, data list and config record.
        $decoded = json_decode($value, depth: 512 - 3, flags: JSON_THROW_ON_ERROR);
        json_encode($decoded, JSON_THROW_ON_ERROR);

        return $decoded;
    }

    public function resolvedValue(): mixed
    {
        if ($this->value === null) {
            return null;
        }

        if ($this->type === self::TYPE_JSON) {
            try {
                return self::decodeJsonValue($this->value);
            } catch (JsonException) {
                return null;
            }
        }

        return match ($this->type) {
            self::TYPE_INTEGER => (int) $this->value,
            self::TYPE_BOOLEAN => filter_var($this->value, FILTER_VALIDATE_BOOLEAN),
            default => $this->value,
        };
    }

    /**
     * @param  array<array-key, mixed>  $properties
     * @return array<array-key, mixed>
     */
    protected function transformAuditProperties(array $properties, string $eventName): array
    {
        $valueChanged = false;

        foreach (['attributes', 'old'] as $changeSet) {
            if (! isset($properties[$changeSet]) || ! is_array($properties[$changeSet])) {
                continue;
            }

            if (array_key_exists('value', $properties[$changeSet])) {
                unset($properties[$changeSet]['value']);
                $valueChanged = true;
            }
        }

        $properties['config_key'] = $this->key;

        if ($valueChanged) {
            $properties['value_changed'] = true;
        }

        return $properties;
    }

    /**
     * @param  Builder<SystemConfig>  $query
     * @return Builder<SystemConfig>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * @param  Builder<SystemConfig>  $query
     * @return Builder<SystemConfig>
     */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort')->orderBy('id');
    }
}
