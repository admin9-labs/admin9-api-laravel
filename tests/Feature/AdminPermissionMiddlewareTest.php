<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureAccountIsActive;
use App\Http\Middleware\EnsureJwtAuthenticationVersion;
use App\Models\Menu;
use App\Models\User;
use App\Support\ApiRouting;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Support\Str;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Concerns\InteractsWithAdminRbac;
use Tests\TestCase;

class AdminPermissionMiddlewareTest extends TestCase
{
    use InteractsWithAdminRbac;
    use LazilyRefreshDatabase;

    private const AUTH_ONLY_ROUTES = [
        'admin.auth.me',
        'admin.auth.password.update',
        'admin.auth.logout',
        'admin.menus.tree',
    ];

    public function test_protected_admin_routes_use_explicit_spatie_permission_middleware(): void
    {
        foreach (RouteFacade::getRoutes() as $route) {
            if (! $route->named('admin.*') && ! str_starts_with($route->uri().'/', ApiRouting::adminPrefix().'/')) {
                continue;
            }

            if ($route->named('admin.auth.login', 'admin.auth.refresh')) {
                continue;
            }

            $label = sprintf('Route [%s] %s', $route->getName(), $route->uri());
            $middleware = $this->middlewareParameters($route);
            $this->assertSame(['admin'], $middleware[Authenticate::class] ?? [], $label);
            $this->assertSame(['admin'], $middleware[EnsureJwtAuthenticationVersion::class] ?? [], $label);
            $this->assertSame(['admin'], $middleware[EnsureAccountIsActive::class] ?? [], $label);

            if ($route->named(...self::AUTH_ONLY_ROUTES)) {
                continue;
            }

            $permissions = $middleware[PermissionMiddleware::class] ?? [];
            $this->assertNotEmpty($permissions, "$label must require an explicit admin permission.");
            foreach ($permissions as $permission) {
                $this->assertMatchesRegularExpression('/^[^,\s|]+(?:\|[^,\s|]+)*,admin$/D', $permission, $label);
            }
        }
    }

    public function test_auth_only_admin_routes_remain_without_permission_middleware(): void
    {
        foreach (self::AUTH_ONLY_ROUTES as $routeName) {
            $route = RouteFacade::getRoutes()->getByName($routeName);
            $this->assertNotNull($route, $routeName);
            $this->assertArrayNotHasKey(PermissionMiddleware::class, $this->middlewareParameters($route), $routeName);
        }
    }

    public function test_refresh_route_uses_an_explicit_refresh_flow_outside_standard_auth_middleware(): void
    {
        $route = RouteFacade::getRoutes()->getByName('admin.auth.refresh');

        $this->assertNotNull($route);
        $this->assertOutsideAdminAuthentication($route);
    }

    public function test_login_route_remains_outside_admin_auth_and_permission_middleware(): void
    {
        $route = RouteFacade::getRoutes()->getByName('admin.auth.login');

        $this->assertNotNull($route);
        $this->assertContains('throttle:admin-login', $route->gatherMiddleware());
        $this->assertOutsideAdminAuthentication($route);
    }

    public function test_auth_only_routes_are_accessible_to_authenticated_admins_without_permission_assignment(): void
    {
        $token = $this->adminTokenFor(User::factory()->create(['email' => 'auth-only@example.com']));

        $this->getJson(ApiRouting::path('/admin/auth/me'), ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('success', true);

        $refreshToken = $this->postJson(ApiRouting::path('/admin/auth/refresh'), [], ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->json('data.access_token');
        $this->assertIsString($refreshToken);

        $this->getJson(ApiRouting::path('/admin/menus/tree'), ['Authorization' => 'Bearer '.$refreshToken])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->postJson(ApiRouting::path('/admin/auth/logout'), [], ['Authorization' => 'Bearer '.$refreshToken])
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    public function test_required_permission_allows_direct_assignment_and_denies_missing_assignment(): void
    {
        $this->createAdminPermission('system.role.view');
        $allowed = User::factory()->create(['email' => 'direct-allow@example.com']);
        $allowed->givePermissionTo('system.role.view');
        $allowedToken = $this->adminTokenFor($allowed);

        $this->getJson(ApiRouting::path('/admin/roles'), ['Authorization' => 'Bearer '.$allowedToken])
            ->assertOk()
            ->assertJsonPath('success', true);

        $deniedToken = $this->adminTokenFor(User::factory()->create(['email' => 'direct-denied@example.com']));

        $this->getJson(ApiRouting::path('/admin/roles'), ['Authorization' => 'Bearer '.$deniedToken])
            ->assertStatus(403)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 403);
    }

    public function test_required_permission_allows_role_assignment(): void
    {
        $permission = $this->createAdminPermission('system.role.view');
        $role = Role::findOrCreate('role-reader', 'admin');
        $role->givePermissionTo($permission);

        $user = User::factory()->create(['email' => 'role-allow@example.com']);
        $user->assignRole($role);
        $token = $this->adminTokenFor($user);

        $this->getJson(ApiRouting::path('/admin/roles'), ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    public function test_a_late_permission_cache_write_cannot_restore_a_revoked_role_grant(): void
    {
        $permission = $this->createAdminPermission('system.role.view');
        $role = Role::findOrCreate('late-cache-reader', 'admin');
        $role->givePermissionTo($permission);
        $user = User::factory()->create();
        $user->assignRole($role);
        $token = $this->adminTokenFor($user);
        $managerToken = $this->managerTokenFor(['system.role.update']);
        $registrar = app(PermissionRegistrar::class);
        $registrar->getPermissions();
        $oldCache = $registrar->getCacheRepository()->get($registrar->cacheKey);

        $this->getJson(ApiRouting::path('/admin/roles'), ['Authorization' => 'Bearer '.$token])->assertOk();
        $this->putJson(ApiRouting::path('/admin/roles/').$role->id.'/permissions', [
            'permissions' => [],
        ], ['Authorization' => 'Bearer '.$managerToken])->assertOk();

        $registrar->getCacheRepository()->put($registrar->cacheKey, $oldCache, 60);
        $registrar->clearPermissionsCollection();

        $this->getJson(ApiRouting::path('/admin/roles'), ['Authorization' => 'Bearer '.$token])
            ->assertForbidden();
    }

    public function test_inactive_permission_denies_regular_admin_even_when_assigned(): void
    {
        $permission = $this->createAdminPermission('system.role.view', ['is_active' => false]);
        $user = User::factory()->create(['email' => 'inactive-permission@example.com']);
        $user->givePermissionTo($permission);
        $token = $this->adminTokenFor($user);

        $this->getJson(ApiRouting::path('/admin/roles'), ['Authorization' => 'Bearer '.$token])
            ->assertStatus(403)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 403);
    }

    public function test_super_admin_bypasses_permission_assignment_but_not_inactive_permission_definition(): void
    {
        $this->createAdminPermission('system.role.view');
        $token = $this->adminTokenFor($this->createSuperAdmin('super-permission-bypass@example.com'));

        $this->getJson(ApiRouting::path('/admin/roles'), ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->createAdminPermission('system.menu.update', ['is_active' => false]);

        $root = Menu::factory()->create(['code' => 'business.root']);
        $child = Menu::factory()->create(['parent_id' => $root->id, 'code' => 'business.child']);
        $grandchild = Menu::factory()->create(['parent_id' => $child->id, 'code' => 'business.grandchild']);

        $this->patchJson(ApiRouting::path('/admin/menus/').$root->id, [
            'parent_id' => $grandchild->id,
        ], ['Authorization' => 'Bearer '.$token])
            ->assertStatus(403)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 403);
    }

    public function test_super_admin_cannot_bypass_business_form_request_denial_for_active_permission(): void
    {
        $this->createAdminPermission('system.menu.update');

        $root = Menu::factory()->create(['code' => 'business.active.root']);
        $child = Menu::factory()->create(['parent_id' => $root->id, 'code' => 'business.active.child']);
        $grandchild = Menu::factory()->create(['parent_id' => $child->id, 'code' => 'business.active.grandchild']);
        $token = $this->adminTokenFor($this->createSuperAdmin('business-super@example.com'));

        $this->patchJson(ApiRouting::path('/admin/menus/').$root->id, [
            'parent_id' => $grandchild->id,
        ], ['Authorization' => 'Bearer '.$token])
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 422);

        $this->assertNull($root->refresh()->parent_id);
    }

    public function test_member_guard_role_or_permission_does_not_authorize_admin_route(): void
    {
        $this->createAdminPermission('system.role.view');
        $user = User::factory()->create(['email' => 'member-guard-denied@example.com']);
        $memberPermission = $this->createAdminPermission('system.role.view', [], 'member');
        DB::table('model_has_permissions')->insert([
            'permission_id' => $memberPermission->id,
            'model_type' => $user->getMorphClass(),
            'model_id' => $user->id,
        ]);
        $memberRole = Role::findOrCreate('super-admin', 'member');
        DB::table('model_has_roles')->insert([
            'role_id' => $memberRole->id,
            'model_type' => $user->getMorphClass(),
            'model_id' => $user->id,
        ]);
        $token = $this->adminTokenFor($user);

        $this->getJson(ApiRouting::path('/admin/roles'), ['Authorization' => 'Bearer '.$token])
            ->assertStatus(403)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 403);
    }

    private function assertOutsideAdminAuthentication(Route $route): void
    {
        $middleware = $this->middlewareParameters($route);
        $this->assertArrayNotHasKey(Authenticate::class, $middleware);
        $this->assertArrayNotHasKey(EnsureJwtAuthenticationVersion::class, $middleware);
        $this->assertArrayNotHasKey(EnsureAccountIsActive::class, $middleware);
        $this->assertArrayNotHasKey(PermissionMiddleware::class, $middleware);
    }

    /**
     * @return array<string, list<string>>
     */
    private function middlewareParameters(Route $route): array
    {
        app(Kernel::class);
        $parameters = [];
        foreach (RouteFacade::gatherRouteMiddleware($route) as $entry) {
            $parameters[Str::before($entry, ':')][] = Str::after($entry, ':');
        }

        return $parameters;
    }
}
