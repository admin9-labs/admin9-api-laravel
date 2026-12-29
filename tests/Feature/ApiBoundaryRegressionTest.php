<?php

namespace Tests\Feature;

use App\Models\Menu;
use App\Models\User;
use App\Support\ApiRouting;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;
use Tests\Feature\Concerns\InteractsWithAdminRbac;
use Tests\TestCase;

class ApiBoundaryRegressionTest extends TestCase
{
    use InteractsWithAdminRbac;
    use LazilyRefreshDatabase;

    public static function writes(): array
    {
        return [
            'role' => ['POST', 'roles', ['name' => 'denied-write']],
            'menu' => ['POST', 'menus', ['name' => 'Denied', 'type' => 'directory', 'code' => 'denied']],
            'basic settings' => ['PUT', 'system-settings/basic', ['system_name' => 'Denied', 'copyright' => null, 'icp_filing_number' => null]],
            'role grants' => ['PATCH', 'roles/', ['permission_ids' => []]],
        ];
    }

    #[DataProvider('writes')]
    public function test_a_numeric_unknown_field_returns_an_object_without_writing(string $method, string $path, array $data): void
    {
        $role = Role::findOrCreate('editor', 'admin');
        $grant = $this->createAdminPermission('example.view');
        $role->givePermissionTo($grant);
        $token = $this->managerTokenFor(['system.role.update', 'system.role.create', 'system.menu.create', 'system.config.update']);
        $auditCount = Activity::count();

        $response = $this->json($method, ApiRouting::adminPath($path.($method === 'PATCH' ? $role->id : '')), $data + [0 => 'invalid'], [
            'Authorization' => 'Bearer '.$token,
        ])->assertUnprocessable()->assertJsonPath('code', 422);
        $body = json_decode($response->getContent(), flags: JSON_THROW_ON_ERROR);
        $this->assertIsObject($body->errors);
        $this->assertSame([$body->message], $body->errors->{'0'});
        $this->assertSame($body->request_id, $response->headers->get('X-Request-Id'));
        $this->assertSame([$grant->id], $role->fresh()->permissions->modelKeys());
        $this->assertDatabaseMissing('roles', ['name' => 'denied-write']);
        $this->assertDatabaseMissing('menus', ['code' => 'denied']);
        $this->assertDatabaseMissing('system_configs', ['value' => 'Denied']);
        $this->assertDatabaseCount('activity_log', $auditCount);
    }

    public function test_malformed_form_field_names_do_not_prevent_json_validation_errors(): void
    {
        $token = $this->managerTokenFor(['system.role.create']);
        $response = $this->post(route('admin.roles.store'), ['name' => 'invalid-key', "\xff" => 'value'], [
            'Authorization' => 'Bearer '.$token, 'Accept' => 'application/json',
        ])->assertUnprocessable()->assertJsonPath('code', 422);
        $json = json_decode($response->getContent(), flags: JSON_THROW_ON_ERROR);
        $this->assertIsObject($json->errors);
        $this->assertNotEmpty($json->message);
        $this->assertSame([[$json->message]], array_values(get_object_vars($json->errors)));
        $this->assertDatabaseMissing('roles', ['name' => 'invalid-key']);
    }

    public function test_an_empty_validation_map_is_an_object(): void
    {
        Route::get(ApiRouting::path('/empty-errors'), static fn () => throw ValidationException::withMessages([]));
        $response = $this->getJson(ApiRouting::path('/empty-errors'))->assertUnprocessable();
        $this->assertIsObject(json_decode($response->getContent(), flags: JSON_THROW_ON_ERROR)->errors);
    }

    public function test_function_permissions_and_token_version_precede_resource_lookup(): void
    {
        $admin = User::factory()->create();
        $headers = ['Authorization' => 'Bearer '.$this->adminTokenFor($admin)];
        $menu = Menu::factory()->create();
        $permission = $this->createAdminPermission('project.read');
        $resources = ['users' => $admin->id, 'menus' => $menu->id, 'permissions' => $permission->id];

        foreach ($resources as $resource => $id) {
            foreach ([$id, 999999] as $key) {
                $this->getJson(route("admin.{$resource}.show", $key), $headers)->assertForbidden();
            }
        }
        $admin->increment('auth_version');
        foreach ($resources as $resource => $id) {
            foreach ([$id, 999999] as $key) {
                $this->getJson(route("admin.{$resource}.show", $key), $headers)->assertUnauthorized();
            }
        }
        $allowed = $this->managerTokenFor(['system.user.view', 'system.menu.view', 'system.permission.view']);
        foreach ($resources as $resource => $id) {
            $this->getJson(route("admin.{$resource}.show", 999999), ['Authorization' => 'Bearer '.$allowed])->assertNotFound();
        }
    }

    public function test_inactive_accounts_are_rejected_before_resolving_missing_models(): void
    {
        $admin = User::factory()->create();
        $token = $this->adminTokenFor($admin);
        $admin->update(['is_active' => false]);
        $this->getJson(route('admin.users.show', 999999), ['Authorization' => 'Bearer '.$token])
            ->assertForbidden()->assertJsonPath('error_code', 'account_inactive');
    }

    public function test_record_authorization_still_receives_the_bound_model(): void
    {
        $menu = Menu::factory()->create();
        Gate::define('access-menu', static fn (User $user, Menu $target): bool => $target->is($menu));
        Route::get(ApiRouting::adminPath('/policy/{menu}'), static fn (Menu $menu) => ['id' => $menu->id])
            ->middleware(['api', 'auth:admin', 'jwt.version:admin', 'account.active:admin', 'permission:system.menu.view,admin', 'can:access-menu,menu']);

        $headers = ['Authorization' => 'Bearer '.$this->managerTokenFor(['system.menu.view'])];
        $this->getJson(ApiRouting::adminPath('/policy/'.$menu->id), $headers)->assertOk()->assertJsonPath('id', $menu->id);
        $other = Menu::factory()->create();
        $this->getJson(ApiRouting::adminPath('/policy/'.$other->id), $headers)->assertForbidden();
    }
}
