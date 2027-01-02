<?php

namespace Tests\Feature;

use App\Models\Menu;
use App\Models\Permission;
use App\Models\User;
use Database\Seeders\AdminRbacSeeder;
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

    public function test_install_uses_current_identifiers_and_reseeding_preserves_disabled_permissions_and_bindings(): void
    {
        $this->seed(AdminRbacSeeder::class);
        foreach (['system.member.reset_password', 'system.member.invalidate_sessions'] as $name) {
            $this->assertDatabaseMissing('permissions', ['name' => $name]);
        }
        foreach (['system.members', 'system.files', 'system.settings'] as $code) {
            $this->assertDatabaseHas('menus', ['code' => $code, 'seed_key' => 'admin9.core.'.$code]);
        }

        $reset = Permission::findByName('system.member.reset-password', 'admin');
        $role = Role::findOrCreate('custom', 'admin');
        $role->givePermissionTo($reset);
        $user = User::factory()->create();
        $user->givePermissionTo($reset);
        $button = Menu::query()->where('code', 'system.members.reset-password')->sole();
        $button->update(['code' => 'project.reset', 'is_active' => false]);
        $reset->update(['is_active' => false]);
        $audits = DB::table('activity_log')->count();

        $this->seed(AdminRbacSeeder::class);

        $this->assertFalse($reset->refresh()->is_active);
        $this->assertFalse($button->refresh()->is_active);
        $this->assertSame('project.reset', $button->code);
        $this->assertSame([$reset->id], $button->permissions()->pluck('permissions.id')->all());
        $this->assertDatabaseHas('role_has_permissions', ['role_id' => $role->id, 'permission_id' => $reset->id]);
        $this->assertDatabaseHas('model_has_permissions', ['model_id' => $user->id, 'permission_id' => $reset->id]);
        $this->assertDatabaseCount('activity_log', $audits);
    }

    #[TestWith(['system.member.reset-password'])]
    #[TestWith(['system.member.invalidate-sessions'])]
    public function test_a_project_permission_cannot_be_adopted_by_the_seeder(string $name): void
    {
        $custom = $this->createAdminPermission($name);
        $role = Role::findOrCreate('editor', 'admin');
        $role->givePermissionTo($custom);

        try {
            $this->seed(AdminRbacSeeder::class);
            $this->fail('A colliding project permission must stop initialization.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString($name, $exception->getMessage());
        }

        $this->assertFalse($custom->refresh()->is_system);
        $this->assertSame([$custom->id], $role->permissions()->pluck('permissions.id')->all());
        $this->assertDatabaseCount('menus', 0);
    }
}
