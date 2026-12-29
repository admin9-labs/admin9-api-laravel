<?php

namespace Tests\Feature;

use App\Models\Menu;
use App\Models\Permission;
use App\Models\User;
use App\Support\Admin\AdminPermissionChecker;
use Database\Seeders\AdminRbacSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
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

    public function test_seeding_before_the_split_cannot_accidentally_enable_disabled_password_resets(): void
    {
        $update = $this->seedPreviousVersion();
        $update->update(['is_active' => false]);

        try {
            $this->seed(AdminRbacSeeder::class);
            $this->fail('An existing installation must run the permission migration before seeding.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('migrate', $exception->getMessage());
        }

        $this->assertFalse($update->refresh()->is_active);
        $this->assertDatabaseMissing('permissions', ['guard_name' => 'admin', 'name' => self::RESET]);
        $this->assertDatabaseMissing('menus', ['seed_key' => self::BUTTON]);
        $this->assertDatabaseMissing('permissions', ['name' => 'system.user.view']);
    }

    public function test_seeding_cannot_manufacture_button_ownership_for_an_existing_reset_name(): void
    {
        $this->seedPreviousVersion();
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

    public function test_upgrade_reports_uncopied_grants_and_never_restores_revoked_reset_access_on_replay(): void
    {
        $update = $this->seedPreviousVersion();
        $customRole = Role::findOrCreate('project', 'admin');
        $customRole->givePermissionTo($update);
        $direct = User::factory()->create();
        $direct->givePermissionTo($update);
        $otherGuard = $this->createAdminPermission(self::RESET, [], 'member');
        Log::spy();

        $migration = $this->migration();
        $migration->up();

        $reset = Permission::findByName(self::RESET, 'admin');
        $this->assertTrue($reset->is_active);
        $this->assertSame(['system-admin'], $reset->roles()->pluck('name')->all());
        $this->assertFalse($direct->refresh()->hasDirectPermission($reset));
        $this->assertTrue($direct->hasDirectPermission($update));
        $this->assertTrue($customRole->refresh()->hasPermissionTo($update));
        $this->assertFalse($otherGuard->refresh()->is_system);
        $this->assertResetButton($reset);

        Role::findByName('system-admin', 'admin')->revokePermissionTo($reset);
        $reset->update(['is_active' => false, 'display_name' => '密码操作']);
        $migration->down();
        $migration->up();
        $this->seed(AdminRbacSeeder::class);

        $this->assertFalse($reset->refresh()->is_active);
        $this->assertSame('密码操作', $reset->display_name);
        $this->assertSame([], $reset->roles()->pluck('name')->all());
        Log::shouldHaveReceived('warning')->once()->with('Review system.user.update grants excluded from system.user.reset-password.', [
            'role_ids' => [$customRole->id],
            'direct_user_ids' => [$direct->id],
        ]);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_upgrade_never_grants_a_role_without_effective_update_access_and_respects_super_admin_boundaries(bool $active): void
    {
        $update = $this->seedPreviousVersion();
        $update->update(['is_active' => $active]);
        if ($active) {
            Role::findByName('system-admin', 'admin')->revokePermissionTo($update);
        }
        $super = $this->createSuperAdmin('super@example.test');

        $this->migration()->up();
        $this->seed(AdminRbacSeeder::class);

        $reset = Permission::findByName(self::RESET, 'admin');
        $this->assertSame($active, $reset->is_active);
        $this->assertSame([], $reset->roles()->pluck('name')->all());
        $this->assertSame($active, app(AdminPermissionChecker::class)->canAccess($super, self::RESET));
    }

    public function test_reseeding_a_missing_role_after_upgrade_does_not_grant_password_reset(): void
    {
        $this->seedPreviousVersion();
        Role::findByName('system-admin', 'admin')->delete();

        $this->migration()->up();
        $this->seed(AdminRbacSeeder::class);

        $this->assertFalse(Role::findByName('system-admin', 'admin')->hasPermissionTo(self::RESET));
    }

    public function test_deleted_button_is_preserved_during_upgrade_and_replay(): void
    {
        $this->seedPreviousVersion();
        DB::table('menu_seed_tombstones')->insert(['seed_key' => self::BUTTON, 'deleted_at' => now()]);

        $this->migration()->up();
        $this->migration()->up();
        $this->seed(AdminRbacSeeder::class);

        $this->assertDatabaseMissing('menus', ['seed_key' => self::BUTTON]);
        $this->assertDatabaseHas('menu_seed_tombstones', ['seed_key' => self::BUTTON]);
    }

    public function test_a_tombstoned_users_page_does_not_prevent_the_permission_split_or_receive_an_orphan_button(): void
    {
        $this->seedPreviousVersion();
        Menu::query()->where('seed_key', 'admin9.core.system.users')->sole()->delete();
        DB::table('menu_seed_tombstones')->insert(['seed_key' => 'admin9.core.system.users', 'deleted_at' => now()]);

        $this->migration()->up();
        $this->migration()->up();
        $this->seed(AdminRbacSeeder::class);

        $this->assertTrue(Role::findByName('system-admin', 'admin')->hasPermissionTo(self::RESET));
        $this->assertDatabaseMissing('menus', ['seed_key' => 'admin9.core.system.users']);
        $this->assertDatabaseMissing('menus', ['seed_key' => self::BUTTON]);
    }

    #[TestWith(['direct'])]
    #[TestWith(['role'])]
    #[TestWith(['revoked'])]
    #[TestWith(['disabled'])]
    #[TestWith(['metadata'])]
    public function test_tombstones_alone_cannot_validate_an_unknown_or_broader_reset_grant(string $conflict): void
    {
        $update = $this->seedPreviousVersion();
        DB::table('menu_seed_tombstones')->insert(['seed_key' => self::BUTTON, 'deleted_at' => now()]);
        $this->migration()->up();
        $reset = Permission::findByName(self::RESET, 'admin');
        match ($conflict) {
            'direct' => User::factory()->create()->givePermissionTo($reset),
            'role' => Role::findOrCreate('custom', 'admin')->givePermissionTo($reset),
            'revoked' => Role::findByName('system-admin', 'admin')->revokePermissionTo($update),
            'disabled' => $update->update(['is_active' => false]),
            'metadata' => $reset->update(['group' => 'project']),
        };
        $roleIds = $reset->roles()->orderBy('roles.id')->pluck('roles.id')->all();
        $userIds = $reset->users()->pluck('users.id')->all();

        try {
            $this->migration()->up();
            $this->fail('A tombstone must not legitimize unverified reset access.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString(self::RESET, $exception->getMessage());
        }

        $this->assertSame($roleIds, $reset->roles()->orderBy('roles.id')->pluck('roles.id')->all());
        $this->assertSame($userIds, $reset->users()->pluck('users.id')->all());
        $this->assertDatabaseMissing('menus', ['seed_key' => self::BUTTON]);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_an_existing_reset_name_without_proven_identity_blocks_upgrade(bool $system): void
    {
        $this->seedPreviousVersion();
        $existing = $this->createAdminPermission(self::RESET, ['is_system' => $system, 'is_active' => false]);

        try {
            $this->migration()->up();
            $this->fail('An existing permission must not become the new reset grant.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString(self::RESET, $exception->getMessage());
        }

        $this->assertFalse($existing->refresh()->is_active);
        $this->assertSame([], $existing->roles()->pluck('name')->all());
        $this->assertDatabaseMissing('menus', ['seed_key' => self::BUTTON]);
    }

    public function test_custom_button_code_blocks_the_upgrade_before_authorization_changes(): void
    {
        $this->seedPreviousVersion();
        $custom = Menu::factory()->button()->create(['code' => 'system.users.reset-password']);

        try {
            $this->migration()->up();
            $this->fail('A custom button must not take over the new permission.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('system.users.reset-password', $exception->getMessage());
        }

        $this->assertModelExists($custom);
        $this->assertDatabaseMissing('permissions', ['guard_name' => 'admin', 'name' => self::RESET]);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_upgrade_stops_if_the_users_page_is_missing_without_a_tombstone_or_changed_type(bool $missing): void
    {
        $this->seedPreviousVersion();
        $page = Menu::query()->where('seed_key', 'admin9.core.system.users')->sole();
        if ($missing) {
            $page->delete();
        } else {
            $page->update(['type' => Menu::TYPE_DIRECTORY, 'parent_id' => null]);
        }

        try {
            $this->migration()->up();
            $this->fail('A verified users page or a deletion record is required.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('users page', $exception->getMessage());
        }

        $this->assertDatabaseMissing('permissions', ['name' => self::RESET, 'guard_name' => 'admin']);
        $this->assertDatabaseMissing('menus', ['seed_key' => self::BUTTON]);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_missing_or_custom_update_identity_in_an_initialized_installation_stops_the_split(bool $custom): void
    {
        Role::findOrCreate('system-admin', 'admin');
        if ($custom) {
            $this->createAdminPermission('system.user.update');
        }

        try {
            $this->migration()->up();
            $this->fail('The original built-in update permission is required.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('system.user.update', $exception->getMessage());
        }

        $this->assertDatabaseMissing('permissions', ['name' => self::RESET, 'guard_name' => 'admin']);
    }

    private function seedPreviousVersion(): Permission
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

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_29_144226_split_admin_user_password_reset_permission.php');
    }
}
