<?php

namespace Tests\Feature;

use App\Models\Menu;
use Database\Seeders\AdminRbacSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SeedIdentityMigrationTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_seed_keys_are_unique_but_project_menus_can_omit_them(): void
    {
        $menus = Menu::factory()->count(2)->create();
        $this->assertSame([null, null], $menus->pluck('seed_key')->all());
        $menus[0]->forceFill(['seed_key' => 'project.orders'])->save();

        $this->expectException(UniqueConstraintViolationException::class);
        $menus[1]->forceFill(['seed_key' => 'project.orders'])->save();
    }

    public function test_menu_identity_survives_code_and_icon_changes_without_recreating_deleted_entries(): void
    {
        $this->seed(AdminRbacSeeder::class);
        $roles = Menu::query()->where('code', 'system.roles')->sole();
        $roles->update(['code' => 'project.roles', 'icon' => 'custom']);
        $button = Menu::query()->where('code', 'system.roles.delete')->sole();
        DB::table('menu_seed_tombstones')->insert(['seed_key' => $button->seed_key, 'deleted_at' => now()]);
        $button->delete();

        $this->seed(AdminRbacSeeder::class);

        $this->assertDatabaseHas('menus', ['id' => $roles->id, 'seed_key' => 'admin9.core.system.roles', 'code' => 'project.roles', 'icon' => 'custom']);
        $this->assertDatabaseMissing('menus', ['code' => 'system.roles']);
        $this->assertDatabaseMissing('menus', ['seed_key' => $button->seed_key]);
    }
}
