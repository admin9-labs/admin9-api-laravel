<?php

namespace Tests\Feature;

use App\Models\Menu;
use App\Models\Permission;
use App\Models\User;
use App\Support\Admin\AdminPermissionChecker;
use Database\Seeders\AdminRbacSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Spatie\Permission\Models\Role;
use Tests\Feature\Concerns\InteractsWithAdminRbac;
use Tests\TestCase;

class AdminPasswordResetPermissionMigrationTest extends TestCase
{
    use InteractsWithAdminRbac;
    use LazilyRefreshDatabase;

    private const RESET = 'system.user.reset-password';

    private const BUTTON = 'admin9.core.system.users.reset-password';

    public function test_fresh_install_seeds_a_dedicated_button_and_role_grant_once(): void
    {
        $this->assertDatabaseMissing('permissions', ['guard_name' => 'admin', 'name' => self::RESET]);

        $this->seed(AdminRbacSeeder::class);
        $this->seed(AdminRbacSeeder::class);

        $permission = Permission::findByName(self::RESET, 'admin');
        $this->assertTrue($permission->is_active);
        $this->assertTrue($permission->is_system);
        $this->assertSame(['system-admin'], $permission->roles()->pluck('name')->all());
        $this->assertResetButton($permission);
    }

    public function test_reseeding_an_incomplete_permission_set_cannot_enable_password_resets(): void
    {
        $update = $this->seedIncompletePermissions();
        $update->update(['is_active' => false]);

        try {
            $this->seed(AdminRbacSeeder::class);
            $this->fail('Seeding cannot silently recreate reset access.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString(self::RESET, $exception->getMessage());
        }

        $this->assertFalse($update->refresh()->is_active);
        $this->assertDatabaseMissing('permissions', ['guard_name' => 'admin', 'name' => self::RESET]);
        $this->assertDatabaseMissing('menus', ['seed_key' => self::BUTTON]);
        $this->assertDatabaseMissing('permissions', ['name' => 'system.user.view']);
    }

    public function test_seeding_cannot_manufacture_button_ownership_for_an_existing_reset_name(): void
    {
        $this->seedIncompletePermissions();
        $reset = $this->createAdminPermission(self::RESET, ['is_system' => true]);

        try {
            $this->seed(AdminRbacSeeder::class);
            $this->fail('A pre-existing reset permission needs a verified button or deletion record.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString(self::RESET, $exception->getMessage());
        }

        $this->assertSame([], $reset->roles()->pluck('name')->all());
        $this->assertDatabaseMissing('menus', ['seed_key' => self::BUTTON]);
    }

    public function test_reseeding_never_restores_revoked_access_or_grants_reset_to_editors(): void
    {
        $this->seed(AdminRbacSeeder::class);
        $system = Role::findByName('system-admin', 'admin');
        $system->revokePermissionTo(self::RESET);
        $editor = Role::findOrCreate('editor', 'admin');
        $editor->givePermissionTo('system.user.update');
        $user = User::factory()->create();
        $user->givePermissionTo('system.user.update');

        $this->seed(AdminRbacSeeder::class);

        $this->assertFalse($system->refresh()->hasPermissionTo(self::RESET));
        $this->assertFalse($editor->refresh()->hasPermissionTo(self::RESET));
        $this->assertFalse($user->refresh()->can(self::RESET));
        $this->assertTrue($user->can('system.user.update'));
    }

    public function test_reseeding_keeps_admin_reset_disabled_even_with_an_active_member_permission_of_the_same_name(): void
    {
        $memberReset = $this->createAdminPermission(self::RESET, guardName: 'member');
        $this->seed(AdminRbacSeeder::class);
        $superAdmin = $this->createSuperAdmin('super@example.test');
        $reset = Permission::findByName(self::RESET, 'admin');
        $reset->update(['is_active' => false]);

        $this->seed(AdminRbacSeeder::class);

        $this->assertFalse($reset->refresh()->is_active);
        $this->assertTrue($memberReset->refresh()->is_active);
        $this->assertFalse(app(AdminPermissionChecker::class)->canAccess($superAdmin, self::RESET));
    }

    public function test_recreating_a_missing_system_role_does_not_restore_reset_access(): void
    {
        $this->seed(AdminRbacSeeder::class);
        Role::findByName('system-admin', 'admin')->delete();

        $this->seed(AdminRbacSeeder::class);

        $this->assertFalse(Role::findByName('system-admin', 'admin')->hasPermissionTo(self::RESET));
    }

    public function test_deleted_reset_button_stays_deleted_on_reseed(): void
    {
        $this->seed(AdminRbacSeeder::class);
        $button = Menu::query()->where('seed_key', self::BUTTON)->sole();
        DB::table('menu_seed_tombstones')->insert(['seed_key' => self::BUTTON, 'deleted_at' => now()]);
        $button->delete();

        $this->seed(AdminRbacSeeder::class);

        $this->assertDatabaseMissing('menus', ['seed_key' => self::BUTTON]);
        $this->assertDatabaseHas('permissions', ['name' => self::RESET]);
    }

    public function test_reseeding_a_deleted_users_page_does_not_recreate_the_page_or_its_reset_button(): void
    {
        $this->seed(AdminRbacSeeder::class);
        $page = Menu::query()->where('code', 'system.users')->sole();
        DB::table('menu_seed_tombstones')->insert(['seed_key' => $page->seed_key, 'deleted_at' => now()]);
        $page->children()->delete();
        $page->delete();

        $this->seed(AdminRbacSeeder::class);
        $this->seed(AdminRbacSeeder::class);

        $this->assertDatabaseHas('menu_seed_tombstones', ['seed_key' => $page->seed_key]);
        $this->assertDatabaseMissing('menus', ['seed_key' => $page->seed_key]);
        $this->assertDatabaseMissing('menus', ['seed_key' => self::BUTTON]);
        $this->assertTrue(Role::findByName('system-admin', 'admin')->hasPermissionTo(self::RESET));
    }

    private function seedIncompletePermissions(): Permission
    {
        $update = $this->createAdminPermission('system.user.update', ['is_system' => true]);
        Role::findOrCreate('system-admin', 'admin')->givePermissionTo($update);
        Role::findOrCreate('super-admin', 'admin');
        $root = Menu::factory()->directory()->create(['code' => 'system', 'seed_key' => 'admin9.core.system']);
        Menu::factory()->page()->create([
            'parent_id' => $root->id,
            'code' => 'system.users',
            'seed_key' => 'admin9.core.system.users',
        ]);

        return $update;
    }

    private function assertResetButton(Permission $permission): void
    {
        $button = Menu::query()->where('seed_key', self::BUTTON)->sole();
        $this->assertSame('system.users.reset-password', $button->code);
        $this->assertSame('admin9.core.system.users', $button->parent->seed_key);
        $this->assertSame(Menu::TYPE_BUTTON, $button->type);
        $this->assertFalse($button->is_visible);
        $this->assertSame([$permission->id], $button->permissions()->pluck('permissions.id')->all());
    }
}
