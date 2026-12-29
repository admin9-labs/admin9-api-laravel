<?php

namespace App\Support\Audit;

use App\Models\DictionaryItem;
use App\Support\Security\SensitiveDataSanitizer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Context;
use Spatie\Activitylog\Contracts\Activity as ActivityContract;
use Spatie\Activitylog\Models\Activity;

class AdminActivityRecorder
{
    /** @return array<array-key, mixed> */
    public static function properties(ActivityContract $activity): array
    {
        if ($activity->subject_type !== DictionaryItem::class) {
            return $activity->properties?->toArray() ?? [];
        }

        // Keep nested JSON objects intact. Legacy snapshots can occupy all 512 encoding levels.
        $raw = $activity->getAttributes()['properties'] ?? null;
        $properties = is_string($raw) ? (array) DictionaryItem::decodeStoredJson($raw, 513) : [];
        foreach (['attributes', 'old'] as $changeSet) {
            if (isset($properties[$changeSet])) {
                $properties[$changeSet] = (array) $properties[$changeSet];
            }
        }

        return $properties;
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    public function record(Model $subject, string $event, array $properties = []): ?Activity
    {
        /** @var Activity|null $activity */
        $activity = activity('admin')
            ->event($event)
            ->performedOn($subject)
            ->causedBy(Auth::guard('admin')->user())
            ->withProperties(SensitiveDataSanitizer::removeSensitiveKeys(array_merge($properties, [
                'request_id' => Context::get('request_id'),
                'ip_address' => request()?->ip(),
                'user_agent' => request()?->userAgent(),
                'guard' => 'admin',
                'route' => request()?->route()?->getName(),
                'path' => request()?->path(),
                'method' => request()?->method(),
                'event' => $event,
            ])))
            ->log(sprintf('%s %s', class_basename($subject), $event));

        return $activity;
    }
}
