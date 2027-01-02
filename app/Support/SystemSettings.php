<?php

namespace App\Support;

use App\Models\SystemConfig;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class SystemSettings
{
    public const BRANDING_GROUP = 'system.branding';

    public const SYSTEM_NAME_KEY = 'system.identity.name';

    public const COPYRIGHT_KEY = 'system.identity.copyright';

    public const ICP_FILING_NUMBER_KEY = 'system.identity.icp_filing_number';

    public const NAVIGATION_LOGO_URL_KEY = 'system.branding.navigation_logo_url';

    public const LOGIN_LOGO_URL_KEY = 'system.branding.login_logo_url';

    public const LOGIN_BACKGROUND_URL_KEY = 'system.branding.login_background_url';

    public const FAVICON_URL_KEY = 'system.branding.favicon_url';

    /**
     * @var array<string, string>
     */
    private const BASIC_FIELDS = [
        'system_name' => self::SYSTEM_NAME_KEY,
        'copyright' => self::COPYRIGHT_KEY,
        'icp_filing_number' => self::ICP_FILING_NUMBER_KEY,
    ];

    /**
     * @var array<string, string>
     */
    private const BRANDING_FIELDS = [
        'navigation_logo_url' => self::NAVIGATION_LOGO_URL_KEY,
        'login_logo_url' => self::LOGIN_LOGO_URL_KEY,
        'login_background_url' => self::LOGIN_BACKGROUND_URL_KEY,
        'favicon_url' => self::FAVICON_URL_KEY,
    ];

    /**
     * @return array<int, string>
     */
    public static function managedKeys(): array
    {
        return array_values(self::BASIC_FIELDS + self::BRANDING_FIELDS);
    }

    /**
     * @return array<int, string>
     */
    public static function brandingKeys(): array
    {
        return array_values(self::BRANDING_FIELDS);
    }

    public static function isManagedKey(?string $key): bool
    {
        return $key !== null && in_array($key, self::managedKeys(), true);
    }

    /**
     * @return array{basic: array{system_name: ?string, copyright: ?string, icp_filing_number: ?string}, branding: array<string, ?string>}
     */
    public function read(): array
    {
        /** @var Collection<string, SystemConfig> $configs */
        $configs = SystemConfig::query()
            ->whereIn('key', self::managedKeys())
            ->get()
            ->keyBy('key');

        return [
            'basic' => array_map(fn (string $key): ?string => $configs->get($key)?->value, self::BASIC_FIELDS),
            'branding' => array_map(fn (string $key): ?string => $configs->get($key)?->value, self::BRANDING_FIELDS),
        ];
    }

    /**
     * @param  array{system_name: string, copyright: ?string, icp_filing_number: ?string}  $values
     */
    public function updateBasic(array $values): void
    {
        $this->updateFields(self::BASIC_FIELDS, $values);
    }

    /**
     * @param  array{navigation_logo_url: ?string, login_logo_url: ?string, login_background_url: ?string, favicon_url: ?string}  $values
     */
    public function updateBranding(array $values): void
    {
        $this->updateFields(self::BRANDING_FIELDS, $values);
    }

    /**
     * @param  array<string, string>  $fields
     * @param  array<string, string|null>  $values
     */
    private function updateFields(array $fields, array $values): void
    {
        DB::transaction(function () use ($fields, $values): void {
            $configs = $this->lockedConfigs(array_values($fields));

            foreach ($fields as $field => $key) {
                $configs->get($key)->update(['value' => $values[$field]]);
            }
        }, attempts: 3);
    }

    /**
     * @param  array<int, string>  $keys
     * @return Collection<string, SystemConfig>
     */
    private function lockedConfigs(array $keys): Collection
    {
        /** @var Collection<string, SystemConfig> $configs */
        $configs = SystemConfig::query()
            ->whereIn('key', $keys)
            ->orderBy('key')
            ->lockForUpdate()
            ->get()
            ->keyBy('key');

        if ($configs->count() !== count($keys)) {
            throw new \LogicException('Managed system settings have not been initialized.');
        }

        return $configs;
    }
}
