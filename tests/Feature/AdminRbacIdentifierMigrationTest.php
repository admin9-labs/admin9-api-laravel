<?php

namespace Tests\Feature;

use App\Models\Menu;
use App\Models\Permission;
use App\Models\User;
use Database\Seeders\AdminRbacSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Role;
use Tests\Feature\Concerns\InteractsWithAdminRbac;
use Tests\TestCase;

class AdminRbacIdentifierMigrationTest extends TestCase
{
    use InteractsWithAdminRbac;
    use LazilyRefreshDatabase;

    public function test_upgrade_preserves_disabled_permissions_grants_menu_bindings_and_audit_history(): void
    {
        $this->seed(AdminRbacSeeder::class);
        $reset = Permission::findByName('system.member.reset-password', 'admin');
        $reset->update(['name' => 'system.member.reset_password', 'display_name' => '自定义密码操作', 'is_active' => false]);
        $invalidate = Permission::findByName('system.member.invalidate-sessions', 'admin');
        $invalidate->update(['name' => 'system.member.invalidate_sessions']);
        $role = Role::findOrCreate('custom', 'admin');
        $role->givePermissionTo($reset);
        $user = User::factory()->create();
        $user->givePermissionTo($reset);
        $otherGuard = $this->createAdminPermission('system.member.reset_password', ['is_system' => true], 'member');

        $menuCodes = [
            'system.members' => 'SystemMember',
            'system.members.create' => 'SystemMember.create',
            'system.members.update' => 'SystemMember.update',
            'system.members.status' => 'SystemMember.status',
            'system.members.reset-password' => 'SystemMember.reset_password',
            'system.members.invalidate-sessions' => 'SystemMember.invalidate_sessions',
            'system.files' => 'system.file',
            'system.files.create' => 'system.file.create',
            'system.files.update' => 'system.file.update',
            'system.files.delete' => 'system.file.delete',
            'system.settings' => 'system.configs',
            'system.settings.update' => 'system.configs.update',
        ];
        $menus = Menu::query()->whereIn('code', array_keys($menuCodes))->pluck('code', 'id');
        $this->assertCount(12, $menus);
        foreach ($menus as $id => $code) {
            DB::table('menus')->where('id', $id)->update(['code' => $menuCodes[$code]]);
        }
        $resetButton = Menu::query()->where('code', 'SystemMember.reset_password')->sole();
        $resetButton->update(['name' => '密码', 'is_active' => false]);
        $auditCount = DB::table('activity_log')->count();
        $this->assertSame($reset->id, Permission::findByName('system.member.reset_password', 'admin')->id);

        $migration = $this->migration();
        $migration->up();
        $migration->up();
        $migration->down();

        $this->assertSame($reset->id, Permission::findByName('system.member.reset-password', 'admin')->id);
        $this->assertSame('system.member.invalidate-sessions', $invalidate->refresh()->name);
        $this->assertSame('system.member.reset_password', $otherGuard->refresh()->name);
        $this->assertFalse($reset->refresh()->is_active);
        $this->assertSame('自定义密码操作', $reset->display_name);
        $this->assertTrue($role->refresh()->hasPermissionTo($reset));
        $this->assertDatabaseHas('model_has_permissions', ['permission_id' => $reset->id, 'model_type' => $user->getMorphClass(), 'model_id' => $user->id]);
        $this->assertFalse($user->refresh()->hasDirectPermission($reset));
        $this->assertSame([$reset->id], $resetButton->permissions()->pluck('permissions.id')->all());
        $this->assertFalse($resetButton->refresh()->is_active);
        $this->assertSame('密码', $resetButton->name);
        foreach ($menus as $id => $code) {
            $this->assertDatabaseHas('menus', ['id' => $id, 'code' => $code, 'seed_key' => "admin9.core.{$code}"]);
        }
        $this->assertDatabaseCount('activity_log', $auditCount);
    }

    public function test_upgrade_and_reseed_respect_custom_codes_and_deleted_menus(): void
    {
        $this->seed(AdminRbacSeeder::class);
        $menu = Menu::query()->where('code', 'system.files')->sole();
        $menu->update(['code' => 'project.custom']);
        $custom = Menu::factory()->create(['code' => 'system.file']);
        $button = Menu::query()->where('code', 'system.files.delete')->sole();
        DB::table('menu_seed_tombstones')->insert(['seed_key' => $button->seed_key, 'deleted_at' => now()]);
        $button->delete();

        $this->migration()->up();
        $this->seed(AdminRbacSeeder::class);

        $this->assertSame('project.custom', $menu->refresh()->code);
        $this->assertSame('system.file', $custom->refresh()->code);
        $this->assertDatabaseMissing('menus', ['seed_key' => 'admin9.core.system.files.delete']);
        $this->assertDatabaseHas('menu_seed_tombstones', ['seed_key' => 'admin9.core.system.files.delete']);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_existing_target_permission_cannot_absorb_old_grants(bool $system): void
    {
        $source = $this->createAdminPermission('system.member.reset_password', ['is_system' => true]);
        $target = $this->createAdminPermission('system.member.reset-password', ['is_system' => $system]);
        $role = Role::findOrCreate('custom', 'admin');
        $role->givePermissionTo($source);

        try {
            $this->migration()->up();
            $this->fail('Conflicting permissions must abort the upgrade.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('system.member.reset-password', $exception->getMessage());
        }

        $this->assertSame('system.member.reset_password', $source->refresh()->name);
        $this->assertSame([$source->id], $role->permissions()->pluck('permissions.id')->all());
        $this->assertModelExists($target);
    }

    public function test_menu_conflict_aborts_permission_and_menu_changes_together(): void
    {
        $permission = $this->createAdminPermission('system.member.reset_password', ['is_system' => true]);
        $members = Menu::factory()->create(['code' => 'SystemMember', 'seed_key' => 'admin9.core.system.members']);
        $settings = Menu::factory()->create(['code' => 'system.configs', 'seed_key' => 'admin9.core.system.settings']);
        $custom = Menu::factory()->create(['code' => 'system.settings']);

        try {
            $this->migration()->up();
            $this->fail('Conflicting menu codes must abort the upgrade.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('system.settings', $exception->getMessage());
        }

        $this->assertSame('system.member.reset_password', $permission->refresh()->name);
        $this->assertSame('SystemMember', $members->refresh()->code);
        $this->assertSame('system.configs', $settings->refresh()->code);
        $this->assertSame('system.settings', $custom->refresh()->code);
    }

    #[TestWith(['system.member.reset_password'])]
    #[TestWith(['system.member.reset-password'])]
    public function test_a_custom_admin_permission_cannot_be_adopted_by_the_rename(string $name): void
    {
        $custom = $this->createAdminPermission($name);

        try {
            $this->migration()->up();
            $this->fail('A custom permission cannot masquerade as a system permission.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString($name, $exception->getMessage());
        }

        $this->assertDatabaseHas('permissions', ['id' => $custom->id, 'name' => $name, 'is_system' => false]);
    }

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_29_144130_normalize_admin_rbac_identifiers.php');
    }
}
