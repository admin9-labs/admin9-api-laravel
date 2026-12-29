<?php

namespace App\Http\Resources\Admin;

use App\Models\DictionaryItem;
use App\Support\Audit\AdminActivityRecorder;
use App\Support\Security\SensitiveDataSanitizer;
use Illuminate\Http\Request;
use Mitoop\Http\Resources\Resource;
use Spatie\Activitylog\Models\Activity;

/**
 * @mixin Activity
 */
class ActivityLogResource extends Resource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $properties = AdminActivityRecorder::properties($this->resource);
        if ($this->subject_type === DictionaryItem::class) {
            foreach (['attributes', 'old'] as $changeSet) {
                $meta = $properties[$changeSet]['meta'] ?? null;
                if ($meta === null) {
                    continue;
                }
                if ($changeSet === 'old' && is_string($meta)) {
                    $meta = DictionaryItem::decodeStoredJson($meta);
                }
                $properties[$changeSet]['meta'] = DictionaryItem::readableMeta($meta, DictionaryItem::MAX_META_DEPTH);
            }
        }

        return [
            'id' => $this->id,
            'log_name' => $this->log_name,
            'event' => $this->event,
            'description' => $this->description,
            'subject_type' => $this->subject_type,
            'subject_id' => $this->subject_id,
            'causer_type' => $this->causer_type,
            'causer_id' => $this->causer_id,
            'properties' => SensitiveDataSanitizer::removeSensitiveKeys($properties),
            'created_at' => $this->created_at?->format('Y-m-d H:i:s'),
        ];
    }
}
