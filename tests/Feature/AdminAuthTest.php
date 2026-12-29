<?php

namespace Tests\Feature;

use App\Models\LoginLog;
use App\Models\User;
use App\Support\ApiRouting;
use Closure;
use Dotenv\Dotenv;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Concerns\InteractsWithAdminRbac;
use Tests\TestCase;

class AdminAuthTest extends TestCase
{
    use InteractsWithAdminRbac;
    use LazilyRefreshDatabase;

    public function test_composer_setup_generates_jwt_secret_before_migrations(): void
    {
        /** @var array{scripts: array{setup: array<int, string>}} $composer */
        $composer = json_decode((string) file_get_contents(getcwd().'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        $setup = $composer['scripts']['setup'];

        $jwtSecretIndex = array_search('@php artisan setup:key --jwt --no-interaction', $setup, true);
        $keyGenerateIndex = array_search('@php artisan setup:key --no-interaction', $setup, true);
        $migrateIndex = array_search('@php artisan migrate --force', $setup, true);

        $this->assertIsInt($jwtSecretIndex);
        $this->assertIsInt($keyGenerateIndex);
        $this->assertNotContains('@php artisan key:generate', $setup);
        $this->assertIsInt($migrateIndex);
        $this->assertGreaterThan($keyGenerateIndex, $jwtSecretIndex);
        $this->assertLessThan($migrateIndex, $jwtSecretIndex);
    }

    #[DataProvider('applicationKeyEnvironments')]
    public function test_setup_generates_only_missing_application_keys(string $contents, ?string $configuredKey): void
    {
        $this->withSetupEnvironment($contents, $configuredKey, function (string $path) use ($contents): void {
            $this->artisan('setup:key')->assertSuccessful();
            $initialized = File::get($path);
            $key = Dotenv::parse($initialized)['APP_KEY'];
            $this->assertStringStartsWith('base64:', $key);
            $this->assertTrue(Encrypter::supported(base64_decode(substr($key, 7), true), config('app.cipher')));
            $this->assertStringContainsString('APP_NAME=Admin9', $initialized);

            $this->artisan('setup:key')->assertSuccessful();
            $this->assertSame($initialized, File::get($path));

            config(['app.key' => $key]);
            File::put($path, $contents);
            $this->artisan('setup:key')->assertSuccessful();
            $this->assertSame($contents, File::get($path));
        });
    }

    public static function applicationKeyEnvironments(): array
    {
        return [
            'missing' => ["APP_NAME=Admin9\n", null],
            'empty' => ["APP_NAME=Admin9\nAPP_KEY=\n", ''],
            'quoted empty' => ["APP_NAME=Admin9\nAPP_KEY=\"\"\n", ''],
            'inline comment' => ["APP_NAME=Admin9\r\nAPP_KEY= # local only\r\n", ''],
            'null' => ["APP_NAME=Admin9\nAPP_KEY=null\n", null],
            'parenthesized null' => ["APP_NAME=Admin9\nAPP_KEY=(null)\n", null],
            'empty keyword' => ["APP_NAME=Admin9\nAPP_KEY=empty\n", ''],
            'parenthesized empty' => ["APP_NAME=Admin9\nAPP_KEY=(empty)\n", ''],
        ];
    }

    #[DataProvider('ambiguousApplicationKeyEnvironments')]
    public function test_setup_refuses_ineffective_app_key_replacements_without_changing_the_file(string $contents): void
    {
        $this->withSetupEnvironment($contents, '', function (string $path) use ($contents): void {
            $this->artisan('setup:key')->assertFailed();
            $this->assertSame($contents, File::get($path));
        });
    }

    public static function ambiguousApplicationKeyEnvironments(): array
    {
        return [
            'duplicate empty keys' => ["APP_KEY=\nAPP_KEY=\n"],
            'shadowed existing key' => ["APP_KEY=existing\nAPP_KEY=\n"],
            'assignment inside multiline value' => ["NOTES=\"one\nAPP_KEY=\ntwo\"\nAPP_KEY=\n"],
        ];
    }

    #[DataProvider('failedApplicationKeyWrites')]
    public function test_setup_reports_a_failed_application_key_write(int|false $bytesWritten): void
    {
        $this->withSetupEnvironment("APP_KEY=\n", '', function (string $path) use ($bytesWritten): void {
            File::partialMock()->shouldReceive('put')->once()->andReturn($bytesWritten);

            $this->artisan('setup:key')->assertFailed();
            $this->assertSame("APP_KEY=\n", File::get($path));
        });
    }

    public static function failedApplicationKeyWrites(): array
    {
        return ['failed' => [false], 'partial' => [1]];
    }

    private function withSetupEnvironment(string $contents, ?string $configuredKey, Closure $test): void
    {
        $directory = sys_get_temp_dir().'/admin9-key-setup-'.Str::random(12);
        $path = $directory.'/.env';
        $originalDirectory = $this->app->environmentPath();
        $originalFile = $this->app->environmentFile();
        File::ensureDirectoryExists($directory);

        try {
            File::put($path, $contents);
            $this->app->useEnvironmentPath($directory)->loadEnvironmentFrom('.env');
            config(['app.key' => $configuredKey]);
            $test($path);
        } finally {
            $this->app->useEnvironmentPath($originalDirectory)->loadEnvironmentFrom($originalFile);
            File::deleteDirectory($directory);
        }
    }

    public function test_jwt_secret_command_generates_and_preserves_the_setup_secret(): void
    {
        $temporaryEnvironmentPath = sys_get_temp_dir().'/admin9-jwt-setup-'.Str::random(12);
        $temporaryEnvironmentFile = $temporaryEnvironmentPath.'/.env';
        $originalEnvironmentPath = $this->app->environmentPath();
        $originalEnvironmentFile = $this->app->environmentFile();

        File::ensureDirectoryExists($temporaryEnvironmentPath);

        try {
            File::copy(base_path('.env.example'), $temporaryEnvironmentFile);

            $templateEnvironment = Dotenv::parse(File::get($temporaryEnvironmentFile));
            $this->assertArrayNotHasKey('JWT_SECRET', $templateEnvironment);

            $this->app->useEnvironmentPath($temporaryEnvironmentPath);
            $this->app->loadEnvironmentFrom('.env');
            config(['jwt.secret' => null]);

            $this->artisan('setup:key', ['--jwt' => true])->assertSuccessful();

            $generatedEnvironment = Dotenv::parse(File::get($temporaryEnvironmentFile));
            $generatedSecret = $generatedEnvironment['JWT_SECRET'] ?? null;

            $this->assertIsString($generatedSecret);
            $this->assertSame(64, Str::length($generatedSecret));

            $generatedSecretHash = hash('sha256', $generatedSecret);

            $this->artisan('setup:key', ['--jwt' => true])->assertSuccessful();

            $preservedEnvironment = Dotenv::parse(File::get($temporaryEnvironmentFile));
            $preservedSecret = $preservedEnvironment['JWT_SECRET'] ?? null;

            $this->assertIsString($preservedSecret);
            $this->assertSame(64, Str::length($preservedSecret));
            $this->assertSame($generatedSecretHash, hash('sha256', $preservedSecret));
        } finally {
            $this->app->useEnvironmentPath($originalEnvironmentPath);
            $this->app->loadEnvironmentFrom($originalEnvironmentFile);
            File::deleteDirectory($temporaryEnvironmentPath);
        }

        $this->assertDirectoryDoesNotExist($temporaryEnvironmentPath);
    }

    #[DataProvider('missingJwtSecrets')]
    public function test_setup_initializes_an_empty_or_commented_jwt_secret_without_rotating_existing_secrets(string $contents): void
    {
        $this->withSetupEnvironment($contents, null, function (string $path) use ($contents): void {
            config(['jwt.secret' => 'external-secret']);
            $this->artisan('setup:key', ['--jwt' => true])->assertSuccessful();
            $this->assertSame($contents, File::get($path));

            config(['jwt.secret' => null]);
            $this->artisan('setup:key', ['--jwt' => true])->assertSuccessful();
            $initialized = File::get($path);
            $variables = Dotenv::parse($initialized);
            $this->assertSame(64, Str::length($variables['JWT_SECRET']));
            $this->assertSame('HS512', $variables['JWT_ALGO']);
            $this->assertArrayNotHasKey('APP_KEY', $variables);

            $this->artisan('setup:key', ['--jwt' => true])->assertSuccessful();
            $this->assertSame($initialized, File::get($path));
        });
    }

    public static function missingJwtSecrets(): array
    {
        return [
            'missing' => ["JWT_ALGO=HS512\n"],
            'empty' => ["JWT_ALGO=HS512\nJWT_SECRET=\n"],
            'quoted empty' => ["JWT_ALGO=HS512\nJWT_SECRET=\"\"\n"],
            'quoted spaces' => ["JWT_ALGO=HS512\nJWT_SECRET=\"   \"\n"],
            'inline comment' => ["JWT_ALGO=HS512\r\nJWT_SECRET= # local only\r\n"],
            'commented assignment' => ["JWT_ALGO=HS512\n# JWT_SECRET=placeholder\n"],
        ];
    }

    public function test_setup_refuses_to_overwrite_a_shadowed_jwt_secret(): void
    {
        $contents = "JWT_SECRET=existing\nJWT_SECRET=\n";
        $this->withSetupEnvironment($contents, null, function (string $path) use ($contents): void {
            config(['jwt.secret' => null]);
            $this->artisan('setup:key', ['--jwt' => true])->expectsOutputToContain('JWT_SECRET')->assertFailed();
            $this->assertSame($contents, File::get($path));
        });
    }

    public function test_admin_can_login_view_refresh_and_logout(): void
    {
        $user = User::factory()->create([
            'email' => 'admin@example.com',
            'password' => 'password',
        ]);

        $login = $this->postJson(ApiRouting::path('/admin/auth/login'), [
            'email' => 'admin@example.com',
            'password' => 'password',
        ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.token_type', 'bearer')
            ->assertJsonPath('data.user.id', $user->id)
            ->assertJsonPath('data.user.email', 'admin@example.com')
            ->assertJsonPath('data.permission_names', [])
            ->assertJsonMissingPath('data.user.password')
            ->assertHeader('X-Request-Id');

        $token = $login->json('data.access_token');
        $this->assertIsString($token);
        $this->assertNotEmpty($token);

        $this->getJson(ApiRouting::path('/admin/auth/me'), ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.user.id', $user->id)
            ->assertJsonPath('data.user.email', 'admin@example.com')
            ->assertJsonPath('data.permission_names', [])
            ->assertHeader('X-Request-Id');

        $refresh = $this->postJson(ApiRouting::path('/admin/auth/refresh'), [], ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.token_type', 'bearer')
            ->assertJsonPath('data.user.id', $user->id)
            ->assertJsonPath('data.permission_names', [])
            ->assertHeader('X-Request-Id');

        $refreshedToken = $refresh->json('data.access_token');
        $this->assertIsString($refreshedToken);
        $this->assertNotSame($token, $refreshedToken);

        $this->postJson(ApiRouting::path('/admin/auth/logout'), [], ['Authorization' => 'Bearer '.$refreshedToken])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'logged out')
            ->assertHeader('X-Request-Id');

        $this->getJson(ApiRouting::path('/admin/auth/me'), ['Authorization' => 'Bearer '.$refreshedToken])
            ->assertStatus(401)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 401)
            ->assertJsonPath('message', 'Unauthenticated')
            ->assertHeader('X-Request-Id');
    }

    public function test_admin_login_rejects_invalid_credentials(): void
    {
        User::factory()->create([
            'email' => 'admin@example.com',
            'password' => 'password',
        ]);

        $this->postJson(ApiRouting::path('/admin/auth/login'), [
            'email' => 'admin@example.com',
            'password' => 'wrong-password',
        ])
            ->assertStatus(401)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 401)
            ->assertJsonPath('message', 'Invalid credentials')
            ->assertHeader('X-Request-Id');
    }

    public function test_admin_login_rejects_accounts_longer_than_the_login_log_column(): void
    {
        $email = str_repeat('a', 64).'@'.implode('.', array_fill(0, 4, str_repeat('b', 60))).'.com';

        $this->postJson(ApiRouting::path('/admin/auth/login'), [
            'email' => $email,
            'password' => 'password',
        ])->assertUnprocessable()->assertJsonValidationErrors('email');
    }

    public function test_admin_login_and_existing_tokens_reject_disabled_accounts(): void
    {
        $user = User::factory()->create([
            'email' => 'admin@example.com',
            'password' => 'password',
        ]);

        $token = $this->postJson(ApiRouting::path('/admin/auth/login'), [
            'email' => 'admin@example.com',
            'password' => 'password',
        ])->json('data.access_token');

        $user->forceFill(['is_active' => false])->save();

        $this->getJson(ApiRouting::path('/admin/auth/me'), ['Authorization' => 'Bearer '.$token])
            ->assertStatus(403)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 403)
            ->assertJsonPath('message', 'Account disabled')
            ->assertJsonPath('error_code', 'account_inactive')
            ->assertHeader('X-Request-Id');

        $this->postJson(ApiRouting::path('/admin/auth/login'), [
            'email' => 'admin@example.com',
            'password' => 'password',
        ])
            ->assertStatus(401)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 401)
            ->assertJsonPath('message', 'Invalid credentials')
            ->assertJsonMissingPath('error_code')
            ->assertHeader('X-Request-Id');

        $this->assertDatabaseHas(LoginLog::class, [
            'guard' => 'admin',
            'account' => 'admin@example.com',
            'event' => 'login',
            'successful' => false,
            'failure_reason' => 'Account disabled',
        ]);
    }

    public function test_admin_protected_routes_require_a_token(): void
    {
        $this->getJson(ApiRouting::path('/admin/auth/me'))
            ->assertStatus(401)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 401)
            ->assertJsonPath('message', 'Unauthenticated')
            ->assertHeader('X-Request-Id');
    }

    public function test_admin_identity_exposes_active_permission_names_for_frontend_controls(): void
    {
        $activePermission = $this->createAdminPermission('system.frontend.active');
        $inactivePermission = $this->createAdminPermission('system.frontend.inactive', ['is_active' => false]);
        $rolePermission = $this->createAdminPermission('system.frontend.role');
        $role = Role::findOrCreate('frontend-control-role', 'admin');
        $role->givePermissionTo($rolePermission);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $user = User::factory()->create([
            'email' => 'frontend-controls@example.com',
            'password' => 'password',
        ]);
        $user->givePermissionTo([$activePermission, $inactivePermission]);
        $user->assignRole($role);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $login = $this->postJson(ApiRouting::path('/admin/auth/login'), [
            'email' => 'frontend-controls@example.com',
            'password' => 'password',
        ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertSame([
            'system.frontend.active',
            'system.frontend.role',
        ], $login->json('data.permission_names'));

        $token = $login->json('data.access_token');
        $this->assertIsString($token);

        $this->getJson(ApiRouting::path('/admin/auth/me'), ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.permission_names', [
                'system.frontend.active',
                'system.frontend.role',
            ]);
    }

    public function test_super_admin_identity_exposes_all_active_admin_permissions_for_frontend_controls(): void
    {
        $this->createAdminPermission('system.frontend.alpha');
        $this->createAdminPermission('system.frontend.beta');
        $this->createAdminPermission('system.frontend.disabled', ['is_active' => false]);

        $user = User::factory()->create([
            'email' => 'frontend-super@example.com',
            'password' => 'password',
        ]);
        $user->assignRole(Role::findOrCreate('super-admin', 'admin'));
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $login = $this->postJson(ApiRouting::path('/admin/auth/login'), [
            'email' => 'frontend-super@example.com',
            'password' => 'password',
        ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $permissionNames = $login->json('data.permission_names');
        $this->assertContains('system.frontend.alpha', $permissionNames);
        $this->assertContains('system.frontend.beta', $permissionNames);
        $this->assertNotContains('system.frontend.disabled', $permissionNames);
    }
}
