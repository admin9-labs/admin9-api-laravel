<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RestoreBrandingUrlSettingsFromFilePathsMigrationTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_replaying_settings_initialization_preserves_edits_and_restores_only_missing_keys(): void
    {
        $settings = DB::table('system_configs');
        $logo = 'https://files.example.test/project.svg';
        $settings->clone()->where('key', 'system.branding.login_logo_url')->update(['value' => $logo]);
        $settings->clone()->where('key', 'system.branding.favicon_url')->delete();
        $migration = require database_path('migrations/2026_08_12_085238_initialize_managed_system_settings.php');

        $migration->down();
        $migration->up();
        $migration->up();

        $this->assertDatabaseHas('system_configs', ['key' => 'system.branding.login_logo_url', 'value' => $logo]);
        $this->assertDatabaseHas('system_configs', ['key' => 'system.branding.favicon_url', 'value' => null]);
        $this->assertDatabaseHas('system_configs', ['key' => 'system.identity.name']);
        $this->assertDatabaseHas('system_configs', ['key' => 'system.identity.copyright']);
        $this->assertDatabaseHas('system_configs', ['key' => 'system.identity.icp_filing_number']);
        $this->assertDatabaseCount('system_configs', 7);
    }
}
