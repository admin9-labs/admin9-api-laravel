<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureAccountIsActive;
use App\Models\User;
use App\Support\ApiRouting;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;
use Tests\Feature\Concerns\InteractsWithAdminRbac;
use Tests\TestCase;

class AdminUserSafetyTest extends TestCase
{
    use InteractsWithAdminRbac;
    use LazilyRefreshDatabase;

    public function test_admin_cannot_disable_self(): void
    {
        $this->createPermission('system.user.update');
        $user = User::factory()->create(['email' => 'self-disable@example.com']);
        $user->givePermissionTo('system.user.update');
        $token = $this->adminTokenFor($user);

        $this->patchJson(ApiRouting::path('/admin/users/').$user->id, [
            'is_active' => false,
        ], ['Authorization' => 'Bearer '.$token])
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 422);

        $this->assertTrue($user->refresh()->is_active);
    }

    public function test_admin_cannot_delete_self(): void
    {
        $this->createPermission('system.user.delete');
        $user = User::factory()->create(['email' => 'self-delete@example.com']);
        $user->givePermissionTo('system.user.delete');
        $token = $this->adminTokenFor($user);

        $this->deleteJson(ApiRouting::path('/admin/users/').$user->id, [], ['Authorization' => 'Bearer '.$token])
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 422);

        $this->assertModelExists($user);
    }

    public function test_last_super_admin_self_disable_and_delete_remain_422(): void
    {
        $this->createPermission('system.user.update');
        $this->createPermission('system.user.delete');
        $actor = $this->createSuperAdmin('self-super-admin@example.com');
        $headers = ['Authorization' => 'Bearer '.$this->adminTokenFor($actor)];

        $this->patchJson(route('admin.users.update', $actor), ['is_active' => false], $headers)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('is_active');
        $this->deleteJson(route('admin.users.destroy', $actor), [], $headers)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('user');

        $this->assertTrue($actor->refresh()->is_active);
    }

    public function test_last_active_super_admin_cannot_be_disabled_or_deleted(): void
    {
        $this->createPermission('system.user.update');
        $this->createPermission('system.user.delete');

        $superAdmin = $this->createSuperAdmin('last-super-user@example.com');
        $actor = $this->createSuperAdmin('inactive-super-actor@example.com');
        $token = $this->adminTokenFor($actor);
        $actor->update(['is_active' => false]);
        $this->withoutMiddleware(EnsureAccountIsActive::class);

        $this->patchJson(ApiRouting::path('/admin/users/').$superAdmin->id, [
            'is_active' => false,
        ], ['Authorization' => 'Bearer '.$token])
            ->assertConflict()
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 409)
            ->assertJsonPath('message', 'The last active super-admin cannot be disabled.');

        $this->deleteJson(ApiRouting::path('/admin/users/').$superAdmin->id, [], ['Authorization' => 'Bearer '.$token])
            ->assertConflict()
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 409)
            ->assertJsonPath('message', 'The last active super-admin cannot be deleted.');

        $this->assertTrue($superAdmin->refresh()->is_active);
        $this->assertModelExists($superAdmin);
    }

    public function test_ordinary_target_user_can_still_be_disabled_and_deleted(): void
    {
        $this->createPermission('system.user.update');
        $this->createPermission('system.user.delete');

        $target = User::factory()->create(['email' => 'ordinary-target@example.com']);
        $originalAuthenticationVersion = $target->auth_version;
        $manager = User::factory()->create(['email' => 'ordinary-manager@example.com']);
        $manager->givePermissionTo(['system.user.update', 'system.user.delete']);
        $token = $this->adminTokenFor($manager);

        $this->patchJson(ApiRouting::path('/admin/users/').$target->id, [
            'is_active' => false,
        ], ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertFalse($target->refresh()->is_active);
        $this->assertSame($originalAuthenticationVersion + 1, $target->auth_version);

        $this->deleteJson(ApiRouting::path('/admin/users/').$target->id, [], ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertModelMissing($target);
    }

    public function test_non_super_admin_cannot_update_or_delete_reserved_role_holders(): void
    {
        $this->createPermission('system.user.update');
        $this->createPermission('system.user.delete');

        $superAdmin = $this->createSuperAdmin('protected-super-admin@example.com');
        $this->createSuperAdmin('remaining-super-admin@example.com');
        $systemAdmin = User::factory()->create(['email' => 'protected-system-admin@example.com']);
        $systemAdmin->assignRole(Role::findOrCreate('system-admin', 'admin'));
        $manager = User::factory()->create(['email' => 'reserved-role-manager@example.com']);
        $manager->givePermissionTo(['system.user.update', 'system.user.delete']);
        $token = $this->adminTokenFor($manager);

        $this->patchJson(ApiRouting::path('/admin/users/').$superAdmin->id, [
            'email' => 'changed-super-admin@example.com',
        ], ['Authorization' => 'Bearer '.$token])
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 422)
            ->assertJsonPath('errors.user.0', 'Only super-admin users may manage accounts with reserved admin roles.');

        $this->deleteJson(ApiRouting::path('/admin/users/').$superAdmin->id, [], ['Authorization' => 'Bearer '.$token])
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 422)
            ->assertJsonPath('errors.user.0', 'Only super-admin users may manage accounts with reserved admin roles.');

        $this->patchJson(ApiRouting::path('/admin/users/').$systemAdmin->id, [
            'name' => 'Changed System Admin',
        ], ['Authorization' => 'Bearer '.$token])
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 422)
            ->assertJsonPath('errors.user.0', 'Only super-admin users may manage accounts with reserved admin roles.');

        $this->deleteJson(ApiRouting::path('/admin/users/').$systemAdmin->id, [], ['Authorization' => 'Bearer '.$token])
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 422)
            ->assertJsonPath('errors.user.0', 'Only super-admin users may manage accounts with reserved admin roles.');

        $this->assertSame('protected-super-admin@example.com', $superAdmin->refresh()->email);
        $this->assertModelExists($superAdmin);
        $this->assertNotSame('Changed System Admin', $systemAdmin->refresh()->name);
        $this->assertModelExists($systemAdmin);
    }

    /**
     * @param  array<string, string>  $payload
     */
    #[TestWith(['system.user.update', 'PATCH', 'admin.users.update', ['email' => 'denied@example.com']], 'profile')]
    #[TestWith(['system.user.delete', 'DELETE', 'admin.users.destroy', []], 'delete')]
    #[TestWith(['system.user.reset-password', 'PUT', 'admin.users.password.update', [
        'password' => 'denied-change',
        'password_confirmation' => 'denied-change',
    ]], 'password')]
    public function test_losing_super_admin_after_authorization_returns_422_without_mutation_or_audit(
        string $permission,
        string $method,
        string $route,
        array $payload,
    ): void {
        $this->createPermission($permission);
        $actor = $this->createSuperAdmin('revoked-admin@example.com');
        $target = $this->createSuperAdmin('protected-admin@example.com');
        $this->createSuperAdmin('remaining-admin@example.com');
        $token = $this->adminTokenFor($actor);
        $auditCount = Activity::query()->count();

        Gate::after(static function (User $user, string $ability, bool $allowed) use ($permission): void {
            if ($ability === $permission && $allowed) {
                $user->fresh()->removeRole('super-admin');
            }
        });

        $this->json($method, route($route, $target), $payload, ['Authorization' => 'Bearer '.$token])
            ->assertUnprocessable()
            ->assertJsonPath('errors.user.0', 'Only super-admin users may manage accounts with reserved admin roles.');

        $this->assertFalse($actor->fresh()->hasRole('super-admin'));
        $this->assertTrue($target->refresh()->hasRole('super-admin'));
        $this->assertSame('protected-admin@example.com', $target->email);
        $this->assertSame(1, $target->auth_version);
        $this->assertTrue(Hash::check('password', $target->password));
        $this->assertDatabaseCount('activity_log', $auditCount);
    }

    public function test_super_admin_disabled_after_authorization_cannot_modify_a_reserved_account(): void
    {
        $this->createPermission('system.user.update');
        $actor = $this->createSuperAdmin('disabled-admin@example.com');
        $target = User::factory()->create(['name' => 'Protected']);
        $target->assignRole(Role::findOrCreate('system-admin', 'admin'));
        $token = $this->adminTokenFor($actor);
        $auditCount = Activity::query()->count();
        Gate::after(static function (User $user, string $ability, bool $allowed): void {
            if ($ability === 'system.user.update' && $allowed) {
                User::query()->whereKey($user->id)->update(['is_active' => false]);
            }
        });

        $this->patchJson(route('admin.users.update', $target), ['name' => 'Denied'], ['Authorization' => 'Bearer '.$token])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('user');

        $this->assertFalse($actor->refresh()->is_active);
        $this->assertSame('Protected', $target->refresh()->name);
        $this->assertDatabaseCount('activity_log', $auditCount);
    }

    public function test_super_admin_can_reset_another_reserved_role_holders_password(): void
    {
        $this->createPermission('system.user.reset-password');
        $actor = $this->createSuperAdmin('authorized-admin@example.com');
        $target = $this->createSuperAdmin('reset-target@example.com');

        $this->putJson(route('admin.users.password.update', $target), [
            'password' => 'authorized-change',
            'password_confirmation' => 'authorized-change',
        ], ['Authorization' => 'Bearer '.$this->adminTokenFor($actor)])->assertOk();

        $this->assertSame(2, $target->refresh()->auth_version);
        $this->assertTrue(Hash::check('authorized-change', $target->password));
        $this->assertDatabaseHas('activity_log', [
            'subject_type' => $target->getMorphClass(),
            'subject_id' => $target->id,
            'causer_id' => $actor->id,
            'event' => 'password_reset',
        ]);
    }

    public function test_super_admin_can_update_and_delete_other_reserved_role_holders(): void
    {
        $this->createPermission('system.user.update');
        $this->createPermission('system.user.delete');

        $actor = $this->createSuperAdmin('reserved-role-super-actor@example.com');
        $targetSuperAdmin = $this->createSuperAdmin('manageable-super-admin@example.com');
        $targetSystemAdmin = User::factory()->create(['email' => 'manageable-system-admin@example.com']);
        $targetSystemAdmin->assignRole(Role::findOrCreate('system-admin', 'admin'));
        $token = $this->adminTokenFor($actor);

        $this->patchJson(ApiRouting::path('/admin/users/').$targetSuperAdmin->id, [
            'email' => 'updated-super-admin@example.com',
        ], ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->deleteJson(ApiRouting::path('/admin/users/').$targetSuperAdmin->id, [], ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->patchJson(ApiRouting::path('/admin/users/').$targetSystemAdmin->id, [
            'name' => 'Updated System Admin',
        ], ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->deleteJson(ApiRouting::path('/admin/users/').$targetSystemAdmin->id, [], ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertModelMissing($targetSuperAdmin);
        $this->assertModelMissing($targetSystemAdmin);
        $this->assertModelExists($actor);
    }

    public function test_disabling_an_admin_invalidates_its_existing_access_and_refresh_flow_tokens(): void
    {
        $this->createPermission('system.user.update');

        $target = User::factory()->create(['email' => 'disabled-token-target@example.com']);
        $accessToken = $this->adminTokenFor($target);
        $tokenToRefresh = $this->adminTokenFor($target);
        $this->assertNotSame($accessToken, $tokenToRefresh);
        $refreshFlowToken = $this->postJson(ApiRouting::path('/admin/auth/refresh'), [], [
            'Authorization' => 'Bearer '.$tokenToRefresh,
        ])->assertOk()->json('data.access_token');
        $this->assertIsString($refreshFlowToken);

        $manager = User::factory()->create(['email' => 'disabled-token-manager@example.com']);
        $manager->givePermissionTo('system.user.update');
        $managerToken = $this->adminTokenFor($manager);
        $originalAuthenticationVersion = $target->auth_version;

        $this->patchJson(ApiRouting::path('/admin/users/').$target->id, [
            'is_active' => false,
        ], ['Authorization' => 'Bearer '.$managerToken])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertFalse($target->refresh()->is_active);
        $this->assertSame($originalAuthenticationVersion + 1, $target->auth_version);

        $this->getJson(ApiRouting::path('/admin/auth/me'), ['Authorization' => 'Bearer '.$accessToken])
            ->assertUnauthorized()
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 401)
            ->assertJsonPath('message', 'Unauthenticated');

        $this->postJson(ApiRouting::path('/admin/auth/refresh'), [], ['Authorization' => 'Bearer '.$refreshFlowToken])
            ->assertUnauthorized()
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 401)
            ->assertJsonPath('message', 'Unauthenticated');
    }

    public function test_changing_an_admin_email_invalidates_its_existing_access_and_refresh_flow_tokens(): void
    {
        $this->createPermission('system.user.update');

        $target = User::factory()->create(['email' => 'email-token-target@example.com']);
        $accessToken = $this->adminTokenFor($target);
        $tokenToRefresh = $this->adminTokenFor($target);
        $refreshFlowToken = $this->postJson(ApiRouting::path('/admin/auth/refresh'), [], [
            'Authorization' => 'Bearer '.$tokenToRefresh,
        ])->assertOk()->json('data.access_token');
        $this->assertIsString($refreshFlowToken);

        $manager = User::factory()->create(['email' => 'email-token-manager@example.com']);
        $manager->givePermissionTo('system.user.update');
        $managerToken = $this->adminTokenFor($manager);
        $originalAuthenticationVersion = $target->auth_version;

        $this->patchJson(ApiRouting::path('/admin/users/').$target->id, [
            'email' => 'email-token-target-updated@example.com',
        ], ['Authorization' => 'Bearer '.$managerToken])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertSame('email-token-target-updated@example.com', $target->refresh()->email);
        $this->assertSame($originalAuthenticationVersion + 1, $target->auth_version);

        $this->getJson(ApiRouting::path('/admin/auth/me'), ['Authorization' => 'Bearer '.$accessToken])
            ->assertUnauthorized()
            ->assertJsonPath('message', 'Unauthenticated');

        $this->postJson(ApiRouting::path('/admin/auth/refresh'), [], ['Authorization' => 'Bearer '.$refreshFlowToken])
            ->assertUnauthorized()
            ->assertJsonPath('message', 'Unauthenticated');
    }

    public function test_unrelated_admin_updates_do_not_invalidate_existing_tokens(): void
    {
        $this->createPermission('system.user.update');

        $target = User::factory()->create([
            'name' => 'Original Name',
            'email' => 'unrelated-update-target@example.com',
        ]);
        $accessToken = $this->adminTokenFor($target);
        $tokenToRefresh = $this->adminTokenFor($target);

        $manager = User::factory()->create(['email' => 'unrelated-update-manager@example.com']);
        $manager->givePermissionTo('system.user.update');
        $managerToken = $this->adminTokenFor($manager);
        $originalAuthenticationVersion = $target->auth_version;

        $this->patchJson(ApiRouting::path('/admin/users/').$target->id, [
            'name' => 'Updated Name',
            'email' => $target->email,
        ], ['Authorization' => 'Bearer '.$managerToken])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertSame($originalAuthenticationVersion, $target->refresh()->auth_version);

        $this->getJson(ApiRouting::path('/admin/auth/me'), ['Authorization' => 'Bearer '.$accessToken])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->postJson(ApiRouting::path('/admin/auth/refresh'), [], ['Authorization' => 'Bearer '.$tokenToRefresh])
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    public function test_changing_email_while_disabling_an_admin_increments_authentication_version_once(): void
    {
        $this->createPermission('system.user.update');

        $target = User::factory()->create(['email' => 'combined-update-target@example.com']);
        $manager = User::factory()->create(['email' => 'combined-update-manager@example.com']);
        $manager->givePermissionTo('system.user.update');
        $managerToken = $this->adminTokenFor($manager);
        $originalAuthenticationVersion = $target->auth_version;

        $this->patchJson(ApiRouting::path('/admin/users/').$target->id, [
            'email' => 'combined-update-target-new@example.com',
            'is_active' => false,
        ], ['Authorization' => 'Bearer '.$managerToken])
            ->assertOk()
            ->assertJsonPath('success', true);

        $target->refresh();

        $this->assertFalse($target->is_active);
        $this->assertSame('combined-update-target-new@example.com', $target->email);
        $this->assertSame($originalAuthenticationVersion + 1, $target->auth_version);
    }
}
