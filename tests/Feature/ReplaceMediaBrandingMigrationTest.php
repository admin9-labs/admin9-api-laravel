<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ReplaceMediaBrandingMigrationTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_installation_provisions_url_settings_without_media_or_path_settings(): void
    {
        $this->assertFalse(Schema::hasTable('media'));
        $this->assertTrue(Schema::hasTable('files'));
        $settings = DB::table('system_configs')->where('config_group', 'system.branding')->orderBy('sort')->get();

        $this->assertSame([
            'system.branding.navigation_logo_url',
            'system.branding.login_logo_url',
            'system.branding.login_background_url',
            'system.branding.favicon_url',
        ], $settings->pluck('key')->all());

        foreach ($settings as $setting) {
            $this->assertSame('string', $setting->type);
            $this->assertNull($setting->value);
            $this->assertTrue((bool) $setting->is_public);
            $this->assertTrue((bool) $setting->is_active);
        }
    }
}
