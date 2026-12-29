<?php

namespace App\Models;

use App\Models\Concerns\LogsAdminActivity;
use App\Models\Traits\HasModelDefaults;
use App\Support\Security\SensitiveDataSanitizer;
use Database\Factories\DictionaryItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use JsonException;
use Spatie\Activitylog\LogOptions;

#[Fillable(['dictionary_type_id', 'name', 'code', 'value', 'description', 'meta', 'sort', 'is_active'])]
class DictionaryItem extends Model
{
    /** @use HasFactory<DictionaryItemFactory> */
    use HasFactory, HasModelDefaults, LogsAdminActivity {
        getActivitylogOptions as private adminActivitylogOptions;
    }

    // The audit response wraps meta in the envelope, list, record, properties and change set.
    public const MAX_META_DEPTH = 512 - 5;

    private const MYSQL_JSON_DEPTH = 100;

    private const MYSQL_AUDIT_META_DEPTH = self::MYSQL_JSON_DEPTH - 2;

    protected $attributes = [
        'sort' => 0,
        'is_active' => true,
    ];

    public static function writableMetaDepth(): int
    {
        if (self::usesMysqlAudit()) {
            return self::MYSQL_AUDIT_META_DEPTH;
        }

        return DB::connection()->getDriverName() === 'mysql' ? self::MYSQL_JSON_DEPTH : self::MAX_META_DEPTH;
    }

    private static function usesMysqlAudit(): bool
    {
        return DB::connection(config('activitylog.database_connection'))->getDriverName() === 'mysql';
    }

    public static function readableMeta(mixed $meta, int $depth): mixed
    {
        try {
            json_encode($meta, JSON_THROW_ON_ERROR, $depth);

            return $meta;
        } catch (JsonException) {
            return null;
        }
    }

    protected function meta(): Attribute
    {
        // Compare the stored JSON directly so a change between {} and [] is dirty.
        return Attribute::make(
            get: static fn (?string $value): mixed => $value === null ? null : json_decode($value),
            set: static fn (mixed $value): ?string => $value === null ? null : json_encode($value, JSON_THROW_ON_ERROR),
        )->withoutObjectCaching();
    }

    public function getActivitylogOptions(): LogOptions
    {
        // Spatie compares cast values loosely, which can hide type-only changes.
        return $this->adminActivitylogOptions()->useAttributeRawValues(['meta']);
    }

    /**
     * @param  array<array-key, mixed>  $properties
     * @return array<array-key, mixed>
     */
    protected function transformAuditProperties(array $properties, string $eventName): array
    {
        foreach (['attributes', 'old'] as $changeSet) {
            if (isset($properties[$changeSet]['meta'])) {
                $properties[$changeSet]['meta'] = json_decode($properties[$changeSet]['meta']);
            }
        }

        $old = $properties['old']['meta'] ?? null;
        if ($old !== null && self::usesMysqlAudit() && self::readableMeta($old, self::MYSQL_AUDIT_META_DEPTH) === null) {
            // Preserve an old snapshot that only fits the item column, after sanitizing its keys.
            $sanitized = SensitiveDataSanitizer::removeSensitiveKeys(['meta' => $old]);
            $properties['old']['meta'] = json_encode($sanitized['meta'], JSON_THROW_ON_ERROR);
        }

        return $properties;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<DictionaryType, DictionaryItem>
     */
    public function type(): BelongsTo
    {
        return $this->belongsTo(DictionaryType::class, 'dictionary_type_id');
    }

    /**
     * @param  Builder<DictionaryItem>  $query
     * @return Builder<DictionaryItem>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * @param  Builder<DictionaryItem>  $query
     * @return Builder<DictionaryItem>
     */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort')->orderBy('id');
    }
}
