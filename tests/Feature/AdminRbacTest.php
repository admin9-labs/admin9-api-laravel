<?php

namespace Tests\Feature;

use App\Models\Member;
use App\Models\Menu;
use App\Models\User;
use App\Support\ApiRouting;
use Database\Seeders\AdminRbacSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Feature\Concerns\InteractsWithAdminRbac;
use Tests\TestCase;

class AdminRbacTest extends TestCase
{
    use InteractsWithAdminRbac;
    use LazilyRefreshDatabase;

    public function test_admin_rbac_seeder_bootstraps_super_admin_idempotently(): void
    {
        Artisan::call('db:seed', ['--class' => AdminRbacSeeder::class]);
        Artisan::call('db:seed', ['--class' => AdminRbacSeeder::class]);

        $admin = User::query()->where('email', 'admin@admin9.dev')->first();
        $this->assertNotNull($admin);
        $this->assertTrue($admin->is_active);
        $this->assertTrue($admin->hasRole('super-admin'));
        $this->assertSame(1, User::query()->where('email', 'admin@admin9.dev')->count());
        $this->assertSame(1, Role::query()->where('name', 'super-admin')->where('guard_name', 'admin')->count());

        $this->postJson(ApiRouting::path('/admin/auth/login'), [
            'email' => 'admin@admin9.dev',
            'password' => 'password',
        ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.user.email', 'admin@admin9.dev');
    }

    public function test_admin_rbac_seeder_preserves_core_menu_and_permission_binding_edits(): void
    {
        Artisan::call('db:seed', ['--class' => AdminRbacSeeder::class]);

        $customParent = Menu::factory()->directory()->create(['code' => 'custom.seed-parent']);
        $customPermission = $this->createAdminPermission('custom.seeded-menu.view');
        $roles = Menu::query()->where('seed_key', 'admin9.core.system.roles')->firstOrFail();
        $roles->update([
            'parent_id' => $customParent->id,
            'name' => '自定义角色管理',
            'code' => 'custom.roles',
            'path' => '/custom/roles',
            'component' => 'custom/roles/index',
            'icon' => 'book',
            'sort' => 99,
            'is_visible' => false,
            'is_active' => false,
        ]);
        $roles->permissions()->sync([$customPermission->id]);

        Artisan::call('db:seed', ['--class' => AdminRbacSeeder::class]);
        Artisan::call('db:seed', ['--class' => AdminRbacSeeder::class]);

        $roles->refresh();
        $this->assertSame($customParent->id, $roles->parent_id);
        $this->assertSame('自定义角色管理', $roles->name);
        $this->assertSame('custom.roles', $roles->code);
        $this->assertSame('/custom/roles', $roles->path);
        $this->assertSame('custom/roles/index', $roles->component);
        $this->assertSame('book', $roles->icon);
        $this->assertSame(99, $roles->sort);
        $this->assertFalse($roles->is_visible);
        $this->assertFalse($roles->is_active);
        $this->assertSame([$customPermission->id], $roles->permissions()->pluck('permissions.id')->all());
        $this->assertSame(1, Menu::query()->where('seed_key', 'admin9.core.system.roles')->count());
        $this->assertFalse(Menu::query()->where('code', 'system.roles')->exists());
    }

    public function test_seeded_leaf_deleted_through_api_stays_deleted_after_full_seeder_reruns(): void
    {
        Artisan::call('db:seed', ['--class' => AdminRbacSeeder::class]);

        $leaf = Menu::query()->where('seed_key', 'admin9.core.system.roles.delete')->firstOrFail();
        $leaf->update(['code' => 'custom.roles.remove']);
        $manager = User::factory()->create();
        $manager->givePermissionTo('system.menu.delete');
        $token = $this->adminTokenFor($manager);

        $this->deleteJson(
            ApiRouting::path('/admin/menus/').$leaf->id,
            [],
            ['Authorization' => 'Bearer '.$token],
        )->assertOk();

        Artisan::call('db:seed', ['--class' => AdminRbacSeeder::class]);
        Artisan::call('db:seed', ['--class' => AdminRbacSeeder::class]);

        $this->assertDatabaseMissing('menus', ['seed_key' => 'admin9.core.system.roles.delete']);
        $this->assertDatabaseMissing('menus', ['code' => 'system.roles.delete']);
        $this->assertDatabaseMissing('menus', ['code' => 'custom.roles.remove']);
        $this->assertSame(1, DB::table('menu_seed_tombstones')
            ->where('seed_key', 'admin9.core.system.roles.delete')
            ->count());
    }

    public function test_all_seeded_menus_have_unique_internal_identities(): void
    {
        Artisan::call('db:seed', ['--class' => AdminRbacSeeder::class]);

        $seedKeys = Menu::query()->pluck('seed_key');

        $this->assertNotEmpty($seedKeys);
        $this->assertFalse($seedKeys->containsStrict(null));
        $this->assertSame($seedKeys->count(), $seedKeys->unique()->count());
    }

    public function test_admin_rbac_seeder_rolls_back_all_changes_when_audit_menu_code_conflicts(): void
    {
        $conflictingMenu = Menu::factory()->directory()->create(['code' => 'system.logs']);

        try {
            Artisan::call('db:seed', ['--class' => AdminRbacSeeder::class]);
            $this->fail('Expected the audit menu code conflict to abort the RBAC seeder.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('default code [system.logs]', $exception->getMessage());
        }

        $this->assertSame(1, Menu::query()->count());
        $this->assertModelExists($conflictingMenu);
        $this->assertFalse(Menu::query()->whereNotNull('seed_key')->exists());
        $this->assertSame(['system.file.update'], Permission::query()->where('guard_name', 'admin')->pluck('name')->all());
        $this->assertFalse(Role::query()->where('guard_name', 'admin')->exists());
        $this->assertFalse(User::query()->where('email', 'admin@admin9.dev')->exists());
        $this->assertDatabaseCount('menu_permission', 0);
        $this->assertDatabaseCount('role_has_permissions', 0);
        $this->assertDatabaseCount('model_has_roles', 0);
    }

    public function test_admin_rbac_seeder_does_not_elevate_existing_admin_email(): void
    {
        $existingAdmin = User::factory()->create(['email' => 'admin@admin9.dev']);

        Artisan::call('db:seed', ['--class' => AdminRbacSeeder::class]);

        $this->assertSame(1, User::query()->where('email', 'admin@admin9.dev')->count());
        $this->assertFalse($existingAdmin->refresh()->hasRole('super-admin'));
        $this->assertSame(1, Role::query()->where('name', 'super-admin')->where('guard_name', 'admin')->count());
    }

    public function test_admin_rbac_seeder_does_not_create_default_bootstrap_admin_outside_local_or_testing(): void
    {
        $this->app->detectEnvironment(fn (): string => 'staging');

        Artisan::call('db:seed', ['--class' => AdminRbacSeeder::class, '--force' => true]);

        $this->assertFalse(User::query()->where('email', 'admin@admin9.dev')->exists());
        $this->assertSame(1, Role::query()->where('name', 'super-admin')->where('guard_name', 'admin')->count());
        $this->assertGreaterThan(0, Permission::query()->where('guard_name', 'admin')->where('is_system', true)->count());
    }

    public function test_admin_rbac_seeder_does_not_create_an_admin_in_production(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');

        Artisan::call('db:seed', ['--class' => AdminRbacSeeder::class, '--force' => true]);

        $this->assertSame(0, User::query()->count());
        $this->assertSame(1, Role::query()->where('name', 'super-admin')->where('guard_name', 'admin')->count());
        $this->assertGreaterThan(0, Permission::query()->where('guard_name', 'admin')->where('is_system', true)->count());
    }

    public function test_direct_user_permission_grants_access_to_declared_permission_route(): void
    {
        $permission = $this->createAdminPermission('system.role.view');
        $user = User::factory()->create(['email' => 'direct-rbac@example.com']);
        $user->givePermissionTo($permission);
        $token = $this->adminTokenFor($user);

        $this->getJson(ApiRouting::path('/admin/roles'), ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    public function test_role_permission_grants_access_to_declared_permission_route(): void
    {
        $permission = $this->createAdminPermission('system.role.view');
        $role = Role::findOrCreate('role-reader', 'admin');
        $role->givePermissionTo($permission);

        $user = User::factory()->create(['email' => 'role-rbac@example.com']);
        $user->assignRole($role);
        $token = $this->adminTokenFor($user);

        $this->getJson(ApiRouting::path('/admin/roles'), ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    public function test_user_without_declared_permission_gets_forbidden(): void
    {
        $this->createAdminPermission('system.role.view');
        $token = $this->adminTokenFor(User::factory()->create(['email' => 'forbidden-rbac@example.com']));

        $this->getJson(ApiRouting::path('/admin/roles'), ['Authorization' => 'Bearer '.$token])
            ->assertStatus(403)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 403)
            ->assertHeader('X-Request-Id');
    }

    public function test_super_admin_bypasses_missing_assignment_for_declared_permission_route(): void
    {
        $this->createAdminPermission('system.role.view');
        $user = User::factory()->create(['email' => 'super-rbac@example.com']);
        $user->assignRole(Role::findOrCreate('super-admin', 'admin'));
        $token = $this->adminTokenFor($user);

        $this->getJson(ApiRouting::path('/admin/roles'), ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    public function test_member_guard_permission_does_not_authorize_admin_route(): void
    {
        $this->createAdminPermission('system.role.view');
        $this->createAdminPermission('system.role.view', [], 'member');
        $token = $this->adminTokenFor(User::factory()->create(['email' => 'wrong-guard@example.com']));

        $this->getJson(ApiRouting::path('/admin/roles'), ['Authorization' => 'Bearer '.$token])
            ->assertStatus(403)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 403)
            ->assertHeader('X-Request-Id');
    }

    public function test_member_model_does_not_receive_rbac_methods(): void
    {
        $this->assertFalse(method_exists(Member::factory()->make(), 'assignRole'));
    }

    public function test_seeder_creates_built_in_permissions_with_metadata_and_menu_bindings(): void
    {
        Artisan::call('db:seed', ['--class' => AdminRbacSeeder::class]);

        $permission = Permission::query()
            ->where('name', 'system.role.view')
            ->where('guard_name', 'admin')
            ->first();
        $menu = Menu::query()->where('code', 'system.roles')->first();

        $this->assertNotNull($permission);
        $this->assertNotNull($permission->getAttribute('display_name'));
        $this->assertSame('system.role', $permission->getAttribute('group'));
        $this->assertTrue((bool) $permission->getAttribute('is_system'));
        $this->assertTrue((bool) $permission->getAttribute('is_active'));
        $this->assertNotNull($menu);
        $this->assertSame(Menu::TYPE_PAGE, $menu->type);
        $this->assertSame(['system.role.view'], $menu->permissions()->pluck('name')->all());
    }

    public function test_seeder_creates_complete_built_in_permission_metadata(): void
    {
        Artisan::call('db:seed', ['--class' => AdminRbacSeeder::class]);

        $permissions = Permission::query()
            ->where('guard_name', 'admin')
            ->where('is_system', true)
            ->get();

        $this->assertCount(38, $permissions);
        $this->assertContains('system.activity-log.view', $permissions->pluck('name'));
        $this->assertContains('system.login-log.view', $permissions->pluck('name'));
        $this->assertContains('system.member.invalidate-sessions', $permissions->pluck('name'));
        $this->assertContains('system.file.delete', $permissions->pluck('name'));

        $permissions->each(function (Permission $permission): void {
            $this->assertNotEmpty($permission->getAttribute('display_name'));
            $this->assertNotEmpty($permission->getAttribute('group'));
            $this->assertNotEmpty($permission->getAttribute('description'));
            $this->assertIsInt((int) $permission->getAttribute('sort'));
            $this->assertTrue((bool) $permission->getAttribute('is_active'));
        });
    }

    public function test_seeder_creates_menu_permission_tree_with_buttons(): void
    {
        Artisan::call('db:seed', ['--class' => AdminRbacSeeder::class]);

        $system = Menu::query()->where('code', 'system')->firstOrFail();
        $rolePage = Menu::query()->where('code', 'system.roles')->firstOrFail();
        $roleCreate = Menu::query()->where('code', 'system.roles.create')->firstOrFail();
        $assignRole = Menu::query()->where('code', 'system.users.assign-role')->firstOrFail();
        $memberPage = Menu::query()->where('code', 'system.members')->firstOrFail();
        $filePage = Menu::query()->where('code', 'system.files')->firstOrFail();
        $systemSettingsPage = Menu::query()->where('code', 'system.settings')->firstOrFail();
        $systemSettingsUpdate = Menu::query()->where('code', 'system.settings.update')->firstOrFail();
        $logs = Menu::query()->where('code', 'system.logs')->firstOrFail();

        $this->assertSame(Menu::TYPE_DIRECTORY, $system->type);
        $this->assertSame(Menu::TYPE_PAGE, $rolePage->type);
        $this->assertSame(Menu::TYPE_BUTTON, $roleCreate->type);
        $this->assertSame(Menu::TYPE_BUTTON, $assignRole->type);
        $this->assertSame($rolePage->id, $roleCreate->parent_id);
        $this->assertSame(['system.role.create'], $roleCreate->permissions()->pluck('name')->all());
        $this->assertSame(['system.user.assign-role'], $assignRole->permissions()->pluck('name')->all());
        $this->assertSame('system.members', $memberPage->code);
        $this->assertSame('/system/members', $memberPage->path);
        $this->assertSame(['system.member.view'], $memberPage->permissions()->pluck('name')->all());
        $this->assertEqualsCanonicalizing([
            'system.member.create',
            'system.member.update',
            'system.member.status',
            'system.member.reset-password',
            'system.member.invalidate-sessions',
        ], $memberPage->children()->with('permissions')->get()->flatMap->permissions->pluck('name')->all());
        $this->assertFalse(Menu::query()->where('code', 'system.members.delete')->exists());
        $this->assertSame(Menu::TYPE_PAGE, $filePage->type);
        $this->assertSame('/system/file', $filePage->path);
        $this->assertSame(['system.file.view'], $filePage->permissions()->pluck('name')->all());
        $this->assertEqualsCanonicalizing([
            'system.file.create',
            'system.file.update',
            'system.file.delete',
        ], $filePage->children()->with('permissions')->get()->flatMap->permissions->pluck('name')->all());
        $this->assertSame('系统设置', $systemSettingsPage->name);
        $this->assertSame(Menu::TYPE_PAGE, $systemSettingsPage->type);
        $this->assertSame(['system.config.view'], $systemSettingsPage->permissions()->pluck('name')->all());
        $this->assertSame(['system.settings.update'], $systemSettingsPage->children()->pluck('code')->all());
        $this->assertSame(Menu::TYPE_BUTTON, $systemSettingsUpdate->type);
        $this->assertSame(['system.config.update'], $systemSettingsUpdate->permissions()->pluck('name')->all());
        $this->assertFalse(Menu::query()->whereIn('code', ['system.settings.create', 'system.settings.delete'])->exists());
        $this->assertFalse($roleCreate->is_visible);
        $this->assertFalse(Menu::query()->where('code', 'system.activity-logs')->exists());
        $this->assertFalse(Menu::query()->where('code', 'system.login-logs')->exists());
        $this->assertSame($system->id, $logs->parent_id);
        $this->assertSame('/system/log', $logs->path);
        $this->assertSame('system/log/index', $logs->component);
        $this->assertSame(Menu::TYPE_PAGE, $logs->type);
        $this->assertSame(70, $logs->sort);
        $this->assertEqualsCanonicalizing([
            'system.activity-log.view',
            'system.login-log.view',
        ], $logs->permissions()->pluck('name')->all());
    }

    public function test_seeder_does_not_repeat_historical_system_settings_cleanup(): void
    {
        Artisan::call('db:seed', ['--class' => AdminRbacSeeder::class]);

        $systemSettingsPage = Menu::query()->where('code', 'system.settings')->firstOrFail();
        $role = Role::query()->where('name', 'system-admin')->where('guard_name', 'admin')->firstOrFail();

        Schema::create('role_menu', function (Blueprint $table): void {
            $table->foreignId('role_id')->constrained('roles')->cascadeOnDelete();
            $table->foreignId('menu_id')->constrained('menus')->restrictOnDelete();
            $table->primary(['role_id', 'menu_id']);
        });

        try {
            $obsoleteMenuIds = collect(['create', 'delete'])->map(function (string $action) use ($role, $systemSettingsPage): int {
                $menu = Menu::query()->create([
                    'parent_id' => $systemSettingsPage->id,
                    'name' => $action === 'create' ? '新增' : '删除',
                    'code' => "system.configs.{$action}",
                    'type' => Menu::TYPE_BUTTON,
                    'sort' => $action === 'create' ? 10 : 30,
                    'is_visible' => false,
                    'is_active' => true,
                ]);
                $permission = Permission::findByName("system.config.{$action}", 'admin');
                $menu->permissions()->attach($permission);
                DB::table('role_menu')->insert(['role_id' => $role->id, 'menu_id' => $menu->id]);

                return $menu->id;
            });

            Artisan::call('db:seed', ['--class' => AdminRbacSeeder::class]);
            Artisan::call('db:seed', ['--class' => AdminRbacSeeder::class]);

            $systemSettingsPage->refresh();

            $this->assertSame('系统设置', $systemSettingsPage->name);
            $this->assertEqualsCanonicalizing([
                'system.configs.create',
                'system.settings.update',
                'system.configs.delete',
            ], $systemSettingsPage->children()->pluck('code')->all());
            $this->assertSame(2, Menu::query()->whereIn('id', $obsoleteMenuIds)->count());
            $this->assertSame(2, DB::table('menu_permission')->whereIn('menu_id', $obsoleteMenuIds)->count());
            $this->assertSame(2, DB::table('role_menu')->whereIn('menu_id', $obsoleteMenuIds)->count());
        } finally {
            Schema::dropIfExists('role_menu');
        }
    }

    public function test_forward_migration_removes_legacy_media_resources_and_bindings(): void
    {
        Artisan::call('db:seed', ['--class' => AdminRbacSeeder::class]);

        $system = Menu::query()->where('code', 'system')->firstOrFail();
        $legacyPermissions = collect(['view', 'create', 'delete'])
            ->map(fn (string $action): Permission => Permission::query()->create([
                'name' => "system.media.{$action}",
                'guard_name' => 'admin',
                'display_name' => "媒体{$action}",
                'group' => 'system.media',
                'description' => 'legacy media permission',
                'sort' => 900,
                'is_system' => true,
                'is_active' => true,
            ]));
        $legacyMenu = Menu::query()->create([
            'parent_id' => $system->id,
            'name' => '素材管理',
            'code' => 'system.media',
            'path' => '/system/media',
            'component' => 'system/media/index',
            'type' => Menu::TYPE_PAGE,
            'sort' => 38,
            'is_visible' => true,
            'is_active' => true,
        ]);
        $legacyMenu->permissions()->attach($legacyPermissions->firstOrFail());

        $migration = require database_path('migrations/2026_08_14_163241_remove_obsolete_media_rbac_resources.php');
        $migration->up();
        $migration->up();
        $migration->down();

        $this->assertSame(0, Permission::query()->where('group', 'system.media')->count());
        $this->assertSame(0, Menu::query()->where('code', 'like', 'system.media%')->count());
        $this->assertSame(0, DB::table('menu_permission')->where('menu_id', $legacyMenu->id)->count());
    }

    public function test_forward_media_cleanup_preserves_custom_menu_that_only_reuses_legacy_code(): void
    {
        $system = Menu::factory()->directory()->create(['code' => 'custom.system-root']);
        $legacyPermission = Permission::query()->create([
            'name' => 'system.media.view',
            'guard_name' => 'admin',
            'display_name' => 'Legacy media view',
            'group' => 'system.media',
            'description' => 'legacy media permission',
            'sort' => 900,
            'is_system' => true,
            'is_active' => true,
        ]);
        $customMenu = Menu::factory()->create([
            'parent_id' => $system->id,
            'name' => 'Custom Media Workspace',
            'code' => 'system.media',
            'path' => '/custom/media',
            'component' => 'custom/media/index',
            'type' => Menu::TYPE_PAGE,
        ]);
        $customMenu->permissions()->attach($legacyPermission);

        $migration = require database_path('migrations/2026_08_14_163241_remove_obsolete_media_rbac_resources.php');
        $migration->up();

        $this->assertDatabaseHas('menus', [
            'id' => $customMenu->id,
            'code' => 'system.media',
            'path' => '/custom/media',
            'component' => 'custom/media/index',
        ]);
        $this->assertDatabaseMissing('permissions', ['id' => $legacyPermission->id]);
        $this->assertDatabaseMissing('menu_permission', [
            'menu_id' => $customMenu->id,
            'permission_id' => $legacyPermission->id,
        ]);
    }

    public function test_system_settings_menu_migration_is_replayable_irreversible_and_removes_historical_bindings(): void
    {
        Artisan::call('db:seed', ['--class' => AdminRbacSeeder::class]);

        $systemSettingsPage = Menu::query()->where('code', 'system.settings')->firstOrFail();
        $systemSettingsPage->update(['name' => '系统配置', 'code' => 'system.configs']);
        $role = Role::query()->where('name', 'system-admin')->where('guard_name', 'admin')->firstOrFail();

        Schema::create('role_menu', function (Blueprint $table): void {
            $table->foreignId('role_id')->constrained('roles')->cascadeOnDelete();
            $table->foreignId('menu_id')->constrained('menus')->restrictOnDelete();
            $table->primary(['role_id', 'menu_id']);
        });

        try {
            $obsoleteMenuIds = collect(['create', 'delete'])->map(function (string $action) use ($role, $systemSettingsPage): int {
                $menu = Menu::query()->create([
                    'parent_id' => $systemSettingsPage->id,
                    'name' => $action === 'create' ? '新增' : '删除',
                    'code' => "system.configs.{$action}",
                    'type' => Menu::TYPE_BUTTON,
                    'sort' => $action === 'create' ? 10 : 30,
                    'is_visible' => false,
                    'is_active' => true,
                ]);
                $permission = Permission::findByName("system.config.{$action}", 'admin');
                $menu->permissions()->attach($permission);
                DB::table('role_menu')->insert(['role_id' => $role->id, 'menu_id' => $menu->id]);

                return $menu->id;
            });

            $migration = require database_path('migrations/2026_08_12_085238_rename_system_config_menu_to_system_settings.php');
            $migration->up();
            $migration->up();
            $migration->down();

            $this->assertSame('系统设置', $systemSettingsPage->refresh()->name);
            $this->assertSame(0, Menu::query()->whereIn('id', $obsoleteMenuIds)->count());
            $this->assertSame(0, DB::table('menu_permission')->whereIn('menu_id', $obsoleteMenuIds)->count());
            $this->assertSame(0, DB::table('role_menu')->whereIn('menu_id', $obsoleteMenuIds)->count());
        } finally {
            Schema::dropIfExists('role_menu');
        }
    }

    public function test_permission_managed_admin_routes_declare_existing_seed_permission_names(): void
    {
        $this->seed();

        $seededPermissionNames = Permission::query()
            ->where('guard_name', 'admin')
            ->pluck('name')
            ->all();

        $this->managedAdminPermissionNames()->each(function (string $permissionName) use ($seededPermissionNames): void {
            $this->assertContains($permissionName, $seededPermissionNames);
        });
    }

    public function test_permission_managed_admin_routes_are_covered_by_seeded_menu_permission_tree(): void
    {
        Artisan::call('db:seed', ['--class' => AdminRbacSeeder::class]);

        $routePermissionNames = $this->managedAdminPermissionNames()
            ->intersect(Permission::query()->where('guard_name', 'admin')->where('is_system', true)->pluck('name'))
            ->values();
        $menus = Menu::query()
            ->whereHas('permissions')
            ->with('permissions')
            ->get();
        $menuPermissionNames = $menus
            ->flatMap(fn (Menu $menu) => $menu->permissions->pluck('name'))
            ->unique()
            ->sort()
            ->values()
            ->all();

        $routeOnlyPermissionNames = ['system.config.create', 'system.config.delete'];

        $this->assertSame($routeOnlyPermissionNames, $routePermissionNames->diff($menuPermissionNames)->values()->all());
        $this->assertSame(
            $routePermissionNames->diff($routeOnlyPermissionNames)->values()->all(),
            $menuPermissionNames,
        );

        $menus->each(function (Menu $menu): void {
            $this->assertTrue($menu->permissions->isNotEmpty());
            $menu->permissions->each(fn (Permission $permission) => $this->assertSame('admin', $permission->guard_name));

            if ($menu->permissions->every(fn (Permission $permission): bool => str_ends_with($permission->name, '.view'))) {
                $this->assertSame(Menu::TYPE_PAGE, $menu->type);

                return;
            }

            $this->assertSame(Menu::TYPE_BUTTON, $menu->type);
            $this->assertFalse($menu->is_visible);
        });
    }

    public function test_seeder_creates_super_admin_and_system_admin_roles(): void
    {
        Artisan::call('db:seed', ['--class' => AdminRbacSeeder::class]);

        $this->assertSame(1, Role::query()->where('name', 'super-admin')->where('guard_name', 'admin')->count());
        $this->assertSame(1, Role::query()->where('name', 'system-admin')->where('guard_name', 'admin')->count());
    }

    public function test_seeder_grants_built_in_permissions_to_new_system_admin_role(): void
    {
        Artisan::call('db:seed', ['--class' => AdminRbacSeeder::class]);

        $systemAdmin = Role::query()->where('name', 'system-admin')->where('guard_name', 'admin')->firstOrFail();
        $builtInPermissionCount = Permission::query()
            ->where('guard_name', 'admin')
            ->where('is_system', true)
            ->count();

        $this->assertGreaterThan(0, $builtInPermissionCount);
        $this->assertSame($builtInPermissionCount, $systemAdmin->permissions()->count());
    }

    public function test_reseeding_adds_missing_definitions_without_resetting_permission_metadata_or_role_grants(): void
    {
        $this->seed(AdminRbacSeeder::class);
        $role = Role::findByName('system-admin', 'admin');
        $role->revokePermissionTo('system.user.update');
        $custom = $this->createAdminPermission('project.report.view');
        $role->givePermissionTo($custom);
        $metadata = [
            'display_name' => '自定义名称',
            'group' => 'project',
            'description' => '自定义说明',
            'sort' => 901,
            'is_active' => false,
        ];
        $permission = Permission::findByName('system.user.delete', 'admin');
        $permission->update($metadata);
        Permission::findByName('system.config.create', 'admin')->delete();

        $this->seed();
        $this->seed(AdminRbacSeeder::class);

        $this->assertDatabaseHas('permissions', ['id' => $permission->id, ...$metadata]);
        $this->assertDatabaseHas('permissions', ['name' => 'system.config.create', 'guard_name' => 'admin', 'is_system' => true]);
        $this->assertTrue($role->refresh()->hasPermissionTo($custom));
        $this->assertFalse($role->hasPermissionTo('system.user.update'));
        $this->assertFalse($role->hasPermissionTo('system.config.create'));
    }

    public function test_seeder_cannot_take_over_a_project_permission_with_a_builtin_name(): void
    {
        $custom = $this->createAdminPermission('system.user.update', ['is_active' => false]);

        try {
            $this->seed(AdminRbacSeeder::class);
            $this->fail('A permission name collision must abort seeding.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('system.user.update', $exception->getMessage());
        }

        $this->assertDatabaseHas('permissions', ['id' => $custom->id, 'is_system' => false, 'is_active' => false]);
        $this->assertDatabaseMissing('permissions', ['name' => 'system.user.view']);
        $this->assertDatabaseCount('role_has_permissions', 0);
    }

    public function test_seeder_preserves_dynamic_permissions(): void
    {
        $permission = $this->createAdminPermission('dynamic.preserved');

        Artisan::call('db:seed', ['--class' => AdminRbacSeeder::class]);

        $this->assertDatabaseHas('permissions', [
            'id' => $permission->id,
            'name' => 'dynamic.preserved',
            'guard_name' => 'admin',
        ]);
    }

    /**
     * @return Collection<int, string>
     */
    private function managedAdminPermissionNames(): Collection
    {
        return collect(RouteFacade::getRoutes()->getRoutes())
            ->filter(fn (Route $route): bool => str_starts_with((string) $route->getName(), 'admin.'))
            ->flatMap(fn (Route $route): array => $route->gatherMiddleware())
            ->filter(fn (string $middleware): bool => str_starts_with($middleware, 'permission:'))
            ->flatMap(fn (string $middleware): array => explode('|', str($middleware)->after('permission:')->before(',')->toString()))
            ->unique()
            ->sort()
            ->values();
    }
}
