<?php

namespace Tests\Feature;

use App\Models\Menu;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Concerns\InteractsWithAdminRbac;
use Tests\TestCase;

class MenuPermissionMigrationTest extends TestCase
{
    use InteractsWithAdminRbac;
    use LazilyRefreshDatabase;

    public function test_permissions_have_a_single_source_and_menu_removal_cascades_to_all_bindings(): void
    {
        $this->assertFalse(Schema::hasColumn('menus', 'permission_name'));
        $this->assertFalse(Schema::hasColumn('menus', 'permission_id'));
        $this->assertTrue(collect(Schema::getIndexes('menu_permission'))->contains(
            static fn (array $index): bool => $index['columns'] === ['permission_id'] && ! $index['unique'],
        ));

        $menu = Menu::factory()->create();
        $view = $this->createAdminPermission('project.view');
        $edit = $this->createAdminPermission('project.edit');
        $menu->permissions()->attach([$view->id, $edit->id]);
        $this->assertEqualsCanonicalizing([$view->id, $edit->id], $menu->permissions()->pluck('permissions.id')->all());

        $menu->delete();

        $this->assertDatabaseMissing('menu_permission', ['menu_id' => $menu->id]);
        $this->assertModelExists($view);
        $this->assertModelExists($edit);
    }

    public function test_duplicate_menu_permission_bindings_are_rejected(): void
    {
        $menu = Menu::factory()->create();
        $permission = $this->createAdminPermission('project.view');
        $menu->permissions()->attach($permission);

        $this->expectException(QueryException::class);
        $menu->permissions()->attach($permission);
    }

    public function test_referenced_permissions_cannot_be_deleted(): void
    {
        $permission = $this->createAdminPermission('project.view');
        Menu::factory()->create()->permissions()->attach($permission);

        $this->expectException(QueryException::class);
        DB::table('permissions')->where('id', $permission->id)->delete();
    }
}
