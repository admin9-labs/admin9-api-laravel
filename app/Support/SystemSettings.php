<?php

namespace App\Support;

use App\Models\SystemConfig;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class SystemSettings
{
    public const IDENTITY_GROUP = 'system.identity';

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
            'basic' => [
                'system_name' => $configs->get(self::SYSTEM_NAME_KEY)?->value,
                'copyright' => $configs->get(self::COPYRIGHT_KEY)?->value,
                'icp_filing_number' => $configs->get(self::ICP_FILING_NUMBER_KEY)?->value,
            ],
            'branding' => collect(self::BRANDING_FIELDS)
                ->mapWithKeys(fn (string $key, string $field): array => [
                    $field => $configs->get($key)?->value,
                ])
                ->all(),
        ];
    }

    /**
     * @param  array{system_name: string, copyright: ?string, icp_filing_number: ?string}  $values
     */
    public function updateBasic(array $values): void
    {
        DB::transaction(function () use ($values): void {
            $configs = $this->lockedConfigs(array_values(self::BASIC_FIELDS));

            foreach (self::BASIC_FIELDS as $field => $key) {
                $configs->get($key)?->update(['value' => $values[$field]]);
            }
        }, attempts: 3);
    }

    /**
     * @param  array{navigation_logo_url: ?string, login_logo_url: ?string, login_background_url: ?string, favicon_url: ?string}  $values
     */
    public function updateBranding(array $values): void
    {
        DB::transaction(function () use ($values): void {
            $configs = $this->lockedConfigs(array_values(self::BRANDING_FIELDS));

            foreach (self::BRANDING_FIELDS as $field => $key) {
                $configs->get($key)?->update([
                    'value' => $values[$field],
                ]);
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
