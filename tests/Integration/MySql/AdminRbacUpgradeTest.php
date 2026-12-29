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

    private const NORMALIZE = 'migrations/2026_12_29_144130_normalize_admin_rbac_identifiers.php';

    private const SPLIT = 'migrations/2026_12_29_144226_split_admin_user_password_reset_permission.php';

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

    public function test_password_split_cannot_grant_a_collation_equivalent_system_admin_role(): void
    {
        $update = $this->createAdminPermission('system.user.update', ['is_system' => true]);
        $role = Role::findOrCreate('sýstem-admin', 'admin');
        $role->givePermissionTo($update);
        Menu::factory()->page()->create(['seed_key' => 'admin9.core.system.users', 'code' => 'system.users']);

        try {
            (require database_path(self::SPLIT))->up();
            $this->fail('The reserved role must match exactly.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('reserved admin role', $exception->getMessage());
        }

        $this->assertSame('sýstem-admin', $role->refresh()->name);
        $this->assertSame([$update->id], $role->permissions()->pluck('permissions.id')->all());
        $this->assertDatabaseMissing('permissions', ['name' => 'system.user.reset-password']);
    }

    public function test_case_variant_permission_blocks_the_entire_identifier_upgrade(): void
    {
        $reset = $this->createAdminPermission('system.member.reset_password', ['is_system' => true]);
        $other = $this->createAdminPermission('SYSTEM.MEMBER.INVALIDATE_SESSIONS', ['is_system' => true]);

        try {
            (require database_path(self::NORMALIZE))->up();
            $this->fail('A collation match must not identify a built-in permission.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('system.member.invalidate_sessions', $exception->getMessage());
        }

        $this->assertSame('system.member.reset_password', $reset->refresh()->name);
        $this->assertSame('SYSTEM.MEMBER.INVALIDATE_SESSIONS', $other->refresh()->name);
    }

    public function test_case_variant_menu_code_collision_leaves_the_project_menu_untouched(): void
    {
        $files = Menu::factory()->page()->create(['seed_key' => 'admin9.core.system.files', 'code' => 'system.file']);
        $custom = Menu::factory()->page()->create(['code' => 'SYSTEM.FILES']);

        try {
            (require database_path(self::NORMALIZE))->up();
            $this->fail('The target code belongs to another menu.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('system.files', $exception->getMessage());
        }

        $this->assertSame('system.file', $files->refresh()->code);
        $this->assertSame('SYSTEM.FILES', $custom->refresh()->code);
        $this->assertNull($custom->seed_key);
    }

    public function test_upgrade_and_reseed_preserve_existing_grants_without_extending_password_reset_access(): void
    {
        $update = $this->createAdminPermission('system.user.update', ['is_system' => true]);
        $memberReset = $this->createAdminPermission('system.member.reset_password', ['is_system' => true]);
        $system = Role::findOrCreate('system-admin', 'admin');
        $system->givePermissionTo($update);
        $editor = Role::findOrCreate('editor', 'admin');
        $editor->givePermissionTo($update, $memberReset);
        $direct = User::factory()->create();
        $direct->givePermissionTo($update);
        $root = Menu::factory()->directory()->create(['seed_key' => 'admin9.core.system', 'code' => 'system']);
        $users = Menu::factory()->page()->create(['parent_id' => $root->id, 'seed_key' => 'admin9.core.system.users', 'code' => 'project.users']);
        $members = Menu::factory()->page()->create(['parent_id' => $root->id, 'seed_key' => 'admin9.core.system.members', 'code' => 'SystemMember']);

        (require database_path(self::NORMALIZE))->up();
        (require database_path(self::SPLIT))->up();
        $this->seed(AdminRbacSeeder::class);

        $reset = Permission::findByName('system.user.reset-password', 'admin');
        $this->assertSame([$system->id], $reset->roles()->pluck('roles.id')->all());
        $this->assertTrue($direct->refresh()->can('system.user.update'));
        $this->assertFalse($direct->can('system.user.reset-password'));
        $this->assertSame($memberReset->id, Permission::findByName('system.member.reset-password', 'admin')->id);
        $this->assertEqualsCanonicalizing([$update->id, $memberReset->id], $editor->permissions()->pluck('permissions.id')->all());
        $this->assertSame('system.members', $members->refresh()->code);
        $this->assertSame('project.users', $users->refresh()->code);
        $this->assertSame($users->id, $reset->menus()->sole()->parent_id);
    }
}
