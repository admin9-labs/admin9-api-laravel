<?php

namespace Tests\Integration\MySql;

use App\Models\Menu;
use App\Models\Permission;
use App\Models\User;
use Database\Seeders\AdminRbacSeeder;
use LogicException;
use PHPUnit\Framework\Attributes\Group;
use Spatie\Permission\Models\Role;
use Tests\Feature\Concerns\InteractsWithAdminRbac;
use Tests\Support\MySqlConcurrencyDatabaseGuard;
use Tests\TestCase;

#[Group('mysql-concurrency')]
class AdminRbacUpgradeTest extends TestCase
{
    use InteractsWithAdminRbac;

    protected function setUp(): void
    {
        parent::setUp();
        MySqlConcurrencyDatabaseGuard::assertSafe();
        $this->artisan('migrate:fresh', ['--force' => true, '--no-interaction' => true])->assertSuccessful();
    }

    public function test_seeder_rejects_a_case_variant_of_the_super_admin_role_without_claiming_it(): void
    {
        $role = Role::findOrCreate('Super-Admin', 'admin');

        try {
            $this->seed(AdminRbacSeeder::class);
            $this->fail('A collation match must not identify a reserved role.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('super-admin', $exception->getMessage());
        }

        $this->assertSame('Super-Admin', $role->refresh()->name);
        $this->assertDatabaseMissing('permissions', ['name' => 'system.user.update']);
        $this->assertDatabaseCount('model_has_roles', 0);
    }

    public function test_seeder_cannot_grant_a_collation_equivalent_system_admin_role(): void
    {
        $role = Role::findOrCreate('sýstem-admin', 'admin');

        try {
            $this->seed(AdminRbacSeeder::class);
            $this->fail('The reserved role must match exactly.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('system-admin', $exception->getMessage());
        }

        $this->assertSame('sýstem-admin', $role->refresh()->name);
        $this->assertSame([], $role->permissions()->pluck('permissions.id')->all());
        $this->assertDatabaseMissing('permissions', ['name' => 'system.user.reset-password']);
    }

    public function test_case_variant_permission_blocks_seeding_without_partial_changes(): void
    {
        $reset = $this->createAdminPermission('system.member.reset-password', ['is_system' => true]);
        $other = $this->createAdminPermission('SYSTEM.MEMBER.INVALIDATE-SESSIONS', ['is_system' => true]);

        try {
            $this->seed(AdminRbacSeeder::class);
            $this->fail('A collation match must not identify a built-in permission.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('system.member.invalidate-sessions', $exception->getMessage());
        }

        $this->assertSame('system.member.reset-password', $reset->refresh()->name);
        $this->assertSame('SYSTEM.MEMBER.INVALIDATE-SESSIONS', $other->refresh()->name);
        $this->assertDatabaseCount('permissions', 2);
    }

    public function test_case_variant_menu_code_collision_leaves_the_project_menu_untouched(): void
    {
        $custom = Menu::factory()->page()->create(['code' => 'SYSTEM.FILES']);

        try {
            $this->seed(AdminRbacSeeder::class);
            $this->fail('The target code belongs to another menu.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('system.files', $exception->getMessage());
        }

        $this->assertDatabaseMissing('menus', ['seed_key' => 'admin9.core.system.files']);
        $this->assertSame('SYSTEM.FILES', $custom->refresh()->code);
        $this->assertNull($custom->seed_key);
        $this->assertDatabaseCount('menus', 1);
        $this->assertDatabaseCount('menu_permission', 0);
        $this->assertDatabaseCount('permissions', 0);
        $this->assertDatabaseCount('roles', 0);
        $this->assertDatabaseCount('role_has_permissions', 0);
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('model_has_roles', 0);
    }

    public function test_reseeding_preserves_existing_grants_without_extending_password_reset_access(): void
    {
        $this->seed(AdminRbacSeeder::class);
        $update = Permission::findByName('system.user.update', 'admin');
        $memberReset = Permission::findByName('system.member.reset-password', 'admin');
        $system = Role::findByName('system-admin', 'admin');
        $editor = Role::findOrCreate('editor', 'admin');
        $editor->givePermissionTo($update, $memberReset);
        $direct = User::factory()->create();
        $direct->givePermissionTo($update);
        $users = Menu::query()->where('code', 'system.users')->sole();
        $users->update(['code' => 'project.users']);

        $this->seed(AdminRbacSeeder::class);

        $reset = Permission::findByName('system.user.reset-password', 'admin');
        $this->assertSame([$system->id], $reset->roles()->pluck('roles.id')->all());
        $this->assertTrue($direct->refresh()->can('system.user.update'));
        $this->assertFalse($direct->can('system.user.reset-password'));
        $this->assertSame($memberReset->id, Permission::findByName('system.member.reset-password', 'admin')->id);
        $this->assertEqualsCanonicalizing([$update->id, $memberReset->id], $editor->permissions()->pluck('permissions.id')->all());
        $this->assertSame('project.users', $users->refresh()->code);
        $this->assertSame($users->id, $reset->menus()->sole()->parent_id);
    }
}
