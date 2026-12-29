<?php

namespace Tests\Feature;

use App\Http\Requests\Admin\SyncUserRolesRequest;
use App\Http\Requests\Admin\UpdateRoleRequest;
use App\Models\User;
use App\Support\ApiRouting;
use App\Support\Audit\AdminActivityRecorder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Concerns\InteractsWithAdminRbac;
use Tests\TestCase;

class AdminRoleSafetyTest extends TestCase
{
    use InteractsWithAdminRbac;
    use LazilyRefreshDatabase;

    public function test_reserved_roles_cannot_be_updated_deleted_or_permission_synced_by_role_manager(): void
    {
        $this->seedRoleManagementPermissions();
        $role = Role::findOrCreate('super-admin', 'admin');
        $token = $this->managerTokenFor([
            'system.role.update',
            'system.role.delete',
        ]);

        $this->patchJson(ApiRouting::path('/admin/roles/').$role->id, [
            'name' => 'renamed-super-admin',
        ], ['Authorization' => 'Bearer '.$token])
            ->assertConflict()
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 409)
            ->assertJsonPath('message', 'Reserved roles cannot be modified.');

        $this->patchJson(ApiRouting::path('/admin/roles/').$role->id, [
            'permission_ids' => [],
        ], ['Authorization' => 'Bearer '.$token])
            ->assertConflict()
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 409);

        $this->deleteJson(ApiRouting::path('/admin/roles/').$role->id, [], ['Authorization' => 'Bearer '.$token])
            ->assertConflict()
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 409);

        $this->assertDatabaseHas('roles', [
            'id' => $role->id,
            'name' => 'super-admin',
            'guard_name' => 'admin',
        ]);
    }

    public function test_role_deletion_returns_403_for_update_only_and_succeeds_with_delete_permission(): void
    {
        $role = Role::findOrCreate('deletable-role', 'admin');
        $updateToken = $this->managerTokenFor(['system.role.update']);
        $deleteToken = $this->managerTokenFor(['system.role.delete']);
        $url = route('admin.roles.destroy', $role);
        $audit = [
            'subject_type' => $role->getMorphClass(),
            'subject_id' => $role->id,
            'event' => 'deleted',
        ];

        $this->deleteJson($url, [], ['Authorization' => 'Bearer '.$updateToken])
            ->assertForbidden()
            ->assertJsonPath('code', 403);
        $this->assertModelExists($role);
        $this->assertDatabaseMissing('activity_log', $audit);

        $this->deleteJson($url, [], ['Authorization' => 'Bearer '.$deleteToken])->assertOk();
        $this->assertModelMissing($role);
        $this->assertDatabaseHas('activity_log', $audit);
    }

    public function test_ordinary_admin_roles_remain_manageable(): void
    {
        $this->seedRoleManagementPermissions();
        $role = Role::findOrCreate('operator', 'admin');
        $permission = $this->createPermission('dynamic.operator.view');
        $replacementPermission = $this->createPermission('dynamic.operator.manage');
        $token = $this->managerTokenFor([
            'system.role.update',
            'system.role.delete',
        ]);

        $this->patchJson(ApiRouting::path('/admin/roles/').$role->id, [
            'name' => 'operator-renamed',
            'permission_ids' => [$permission->id, $replacementPermission->id],
        ], ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(2, 'data.permissions')
            ->assertJsonPath('data.name', 'operator-renamed');

        $this->patchJson(ApiRouting::path('/admin/roles/').$role->id, [
            'permission_ids' => [$replacementPermission->id],
        ], ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.permissions.0.name', $replacementPermission->name);

        $this->assertSame([$replacementPermission->name], $this->rolePermissionNames($role));

        $this->deleteJson(ApiRouting::path('/admin/roles/').$role->id, [], ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseMissing('roles', ['id' => $role->id]);
    }

    public function test_ordinary_role_cannot_be_renamed_to_reserved_role_name(): void
    {
        $this->seedRoleManagementPermissions();
        $role = Role::findOrCreate('operator', 'admin');
        Role::query()->where('name', 'system-admin')->where('guard_name', 'admin')->delete();
        $token = $this->managerTokenFor(['system.role.update']);

        $this->patchJson(ApiRouting::path('/admin/roles/').$role->id, [
            'name' => 'system-admin',
        ], ['Authorization' => 'Bearer '.$token])
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 422);

        $this->assertSame('operator', $role->refresh()->name);
    }

    public function test_reserved_role_names_cannot_be_created(): void
    {
        $this->createPermission('system.role.create', ['is_system' => true]);
        $token = $this->managerTokenFor(['system.role.create']);

        $this->postJson(ApiRouting::path('/admin/roles'), [
            'name' => 'system-admin',
        ], ['Authorization' => 'Bearer '.$token])
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 422);
    }

    public function test_sync_endpoints_reject_member_guard_permissions_and_roles(): void
    {
        $this->seedRoleManagementPermissions();
        $this->seedUserRoleManagementPermission();

        $role = Role::findOrCreate('operator', 'admin');
        $memberPermission = Permission::findOrCreate('member.only.permission', 'member');
        $memberRole = Role::findOrCreate('member-only-role', 'member');
        $target = User::factory()->create(['email' => 'member-guard-role-target@example.com']);
        $token = $this->managerTokenFor([
            'system.role.create',
            'system.role.update',
            'system.user.assign-role',
        ]);

        $this->postJson(ApiRouting::path('/admin/roles'), [
            'name' => 'unauthorized-role',
            'permission_ids' => [$memberPermission->id],
        ], ['Authorization' => 'Bearer '.$token])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('permission_ids');
        $this->assertDatabaseMissing('roles', ['name' => 'unauthorized-role']);

        $this->patchJson(ApiRouting::path('/admin/roles/').$role->id, [
            'name' => 'unauthorized-role',
            'permission_ids' => [$memberPermission->id],
        ], ['Authorization' => 'Bearer '.$token])
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonValidationErrors('permission_ids')
            ->assertJsonPath('code', 422);
        $this->assertSame('operator', $role->refresh()->name);

        $this->putJson(ApiRouting::path('/admin/users/').$target->id.'/roles', [
            'role_ids' => [$memberRole->id],
        ], ['Authorization' => 'Bearer '.$token])
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonValidationErrors('role_ids')
            ->assertJsonPath('code', 422);
        $this->assertSame([], $this->userRoleNames($target));
    }

    public function test_removed_role_endpoint_and_name_based_fields_cannot_change_assignments(): void
    {
        $headers = ['Authorization' => 'Bearer '.$this->managerTokenFor([
            'system.role.create', 'system.role.update', 'system.user.assign-role',
        ])];
        $role = Role::findOrCreate('assigned-role', 'admin');
        $permission = $this->createPermission('dynamic.assigned');
        $role->givePermissionTo($permission);
        $target = User::factory()->create();
        $target->assignRole($role);

        $this->putJson(ApiRouting::adminPath("/roles/{$role->id}/permissions"), ['permissions' => []], $headers)
            ->assertNotFound();
        $this->postJson(ApiRouting::adminPath('/roles'), [
            'name' => 'legacy-create',
            'permissions' => [$permission->name],
        ], $headers)->assertUnprocessable()->assertJsonValidationErrors('permissions.0');
        $this->patchJson(ApiRouting::adminPath("/roles/{$role->id}"), [
            'name' => 'legacy-update',
            'permission_ids' => [],
            'permissions' => [],
        ], $headers)->assertUnprocessable()->assertJsonValidationErrors('permissions');
        $this->putJson(ApiRouting::adminPath("/users/{$target->id}/roles"), [
            'role_ids' => [],
            'roles' => [],
        ], $headers)->assertUnprocessable()->assertJsonValidationErrors('roles');
        $this->putJson(ApiRouting::adminPath("/users/{$target->id}/roles"), [], $headers)
            ->assertUnprocessable()->assertJsonValidationErrors('role_ids')->assertJsonMissingPath('errors.body');
        $this->postJson(ApiRouting::adminPath('/roles?permissions[]=old'), ['name' => 'legacy-create'], $headers)
            ->assertUnprocessable()->assertJsonValidationErrors('permissions');
        $this->post(ApiRouting::adminPath('/roles'), [
            'name' => 'legacy-create',
            'permissions' => UploadedFile::fake()->create('old.txt'),
        ], $headers + ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('permissions');
        $this->patchJson(ApiRouting::adminPath("/roles/{$role->id}?name=changed"), ['permission_ids' => []], $headers)
            ->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->putJson(ApiRouting::adminPath("/users/{$target->id}/roles?roles[]=old"), ['role_ids' => []], $headers)
            ->assertUnprocessable()->assertJsonValidationErrors('roles');

        $this->assertDatabaseMissing('roles', ['name' => 'legacy-create']);
        $this->assertSame('assigned-role', $role->refresh()->name);
        $this->assertSame([$permission->name], $this->rolePermissionNames($role));
        $this->assertSame([$role->name], $this->userRoleNames($target));
    }

    #[DataProvider('invalidRoleBodies')]
    public function test_invalid_role_patch_returns_422_without_writing_or_auditing(string $body, string $field): void
    {
        $role = Role::findOrCreate('retained', 'admin');
        $permission = $this->createPermission('dynamic.retained');
        $role->givePermissionTo($permission);
        $token = $this->managerTokenFor(['system.role.update']);
        $activityCount = Activity::query()->count();

        $this->call('PATCH', ApiRouting::adminPath("/roles/{$role->id}"), server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
        ], content: $body)->assertUnprocessable()->assertJsonValidationErrors($field);

        $this->assertSame('retained', $role->refresh()->name);
        $this->assertSame([$permission->name], $this->rolePermissionNames($role));
        $this->assertSame($activityCount, Activity::query()->count());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function invalidRoleBodies(): array
    {
        return [
            'array root' => ['[]', 'body'],
            'null root' => ['null', 'body'],
            'invalid JSON' => ['{"permission_ids":', 'body'],
            'method override' => ['{"name":"changed","_method":"PATCH"}', '_method'],
            'token' => ['{"permission_ids":[],"_token":null}', '_token'],
            'confirmation' => ['{"permission_ids":[],"permission_ids_confirmation":[]}', 'permission_ids_confirmation'],
        ];
    }

    #[DataProvider('invalidAssignmentIds')]
    public function test_malformed_or_missing_ids_return_422_and_preserve_assignments(mixed $ids, string $suffix): void
    {
        $permission = $this->createPermission('dynamic.retained');
        $role = Role::findOrCreate('retained', 'admin');
        $role->givePermissionTo($permission);
        $user = User::factory()->create();
        $user->assignRole($role);
        $headers = ['Authorization' => 'Bearer '.$this->managerTokenFor([
            'system.role.create', 'system.role.update', 'system.user.assign-role',
        ])];

        $this->postJson(ApiRouting::adminPath('/roles'), [
            'name' => 'invalid-role', 'permission_ids' => $ids,
        ], $headers)->assertUnprocessable()->assertJsonValidationErrors('permission_ids'.$suffix);
        $this->patchJson(ApiRouting::adminPath("/roles/{$role->id}"), [
            'name' => 'invalid-role', 'permission_ids' => $ids,
        ], $headers)->assertUnprocessable()->assertJsonValidationErrors('permission_ids'.$suffix);
        $this->putJson(ApiRouting::adminPath("/users/{$user->id}/roles"), [
            'role_ids' => $ids,
        ], $headers)->assertUnprocessable()->assertJsonValidationErrors('role_ids'.$suffix);

        $this->assertDatabaseMissing('roles', ['name' => 'invalid-role']);
        $this->assertSame([$permission->name], $this->rolePermissionNames($role));
        $this->assertSame([$role->name], $this->userRoleNames($user));
    }

    /**
     * @return array<string, array{mixed, string}>
     */
    public static function invalidAssignmentIds(): array
    {
        return [
            'null' => [null, ''],
            'empty object' => [(object) [], ''],
            'numeric-keyed object' => [(object) [1], ''],
            'keyed array' => [['id' => 1], ''],
            'duplicate' => [[1, 1], '.0'],
            'numeric string' => [['1'], '.0'],
            'boolean' => [[true], '.0'],
            'nested array' => [[[1]], '.0'],
            'zero' => [[0], '.0'],
            'nonexistent id' => [[PHP_INT_MAX], ''],
        ];
    }

    public function test_actor_losing_super_admin_after_authentication_cannot_grant_reserved_roles(): void
    {
        $this->seedUserRoleManagementPermission();
        $actor = $this->createSuperAdmin('stale-super-admin@example.com');
        $actor->givePermissionTo('system.user.assign-role');
        $this->createSuperAdmin('active-super-admin@example.com');
        $target = User::factory()->create();
        $token = $this->adminTokenFor($actor);
        $this->app->afterResolving(SyncUserRolesRequest::class, function (SyncUserRolesRequest $request) use ($actor): void {
            $request->user('admin')->load('roles');
            $actor->fresh()->removeRole('super-admin');
        });

        $this->putJson(ApiRouting::adminPath("/users/{$target->id}/roles"), [
            'role_ids' => [Role::findByName('super-admin', 'admin')->id],
        ], ['Authorization' => 'Bearer '.$token])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('role_ids');

        $this->assertFalse($actor->fresh()->hasRole('super-admin'));
        $this->assertFalse($target->fresh()->hasRole('super-admin'));
    }

    public function test_non_super_admin_cannot_grant_or_remove_super_admin_role(): void
    {
        $this->seedUserRoleManagementPermission();
        $target = User::factory()->create(['email' => 'target-role-safety@example.com']);
        $currentSuperAdmin = $this->createSuperAdmin('existing-super-role-safety@example.com');
        $token = $this->managerTokenFor(['system.user.assign-role']);

        $this->putJson(ApiRouting::path('/admin/users/').$target->id.'/roles', [
            'role_ids' => [Role::findByName('super-admin', 'admin')->id],
        ], ['Authorization' => 'Bearer '.$token])
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 422);

        $this->putJson(ApiRouting::path('/admin/users/').$currentSuperAdmin->id.'/roles', [
            'role_ids' => [],
        ], ['Authorization' => 'Bearer '.$token])
            ->assertConflict()
            ->assertJsonPath('message', 'The last active super-admin cannot lose the super-admin role.');

        $this->createSuperAdmin('remaining-super-role-safety@example.com');
        $this->putJson(ApiRouting::path('/admin/users/').$currentSuperAdmin->id.'/roles', [
            'role_ids' => [],
        ], ['Authorization' => 'Bearer '.$token])
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 422)
            ->assertJsonPath('errors.role_ids.0', 'Only super-admin users may manage accounts with reserved admin roles.');

        $this->assertFalse($target->refresh()->hasRole('super-admin'));
        $this->assertTrue($currentSuperAdmin->refresh()->hasRole('super-admin'));
    }

    public function test_super_admin_can_grant_super_admin_role_when_using_assignment_permission(): void
    {
        $this->seedUserRoleManagementPermission();
        $target = User::factory()->create(['email' => 'target-super-grant@example.com']);
        $actor = $this->createSuperAdmin('actor-super-grant@example.com');
        $token = $this->adminTokenFor($actor);

        $this->putJson(ApiRouting::path('/admin/users/').$target->id.'/roles', [
            'role_ids' => [Role::findByName('super-admin', 'admin')->id],
        ], ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertTrue($target->refresh()->hasRole('super-admin'));
    }

    public function test_last_active_super_admin_role_cannot_be_removed(): void
    {
        $this->seedUserRoleManagementPermission();
        $superAdmin = $this->createSuperAdmin('last-super-role@example.com');
        $token = $this->adminTokenFor($superAdmin);

        $this->putJson(ApiRouting::path('/admin/users/').$superAdmin->id.'/roles', [
            'role_ids' => [],
        ], ['Authorization' => 'Bearer '.$token])
            ->assertConflict()
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 409)
            ->assertJsonPath('message', 'The last active super-admin cannot lose the super-admin role.');

        $this->assertTrue($superAdmin->refresh()->hasRole('super-admin'));
    }

    public function test_inactive_super_admin_role_can_be_removed_when_one_active_super_admin_remains(): void
    {
        $this->seedUserRoleManagementPermission();
        $activeSuperAdmin = $this->createSuperAdmin('active-super-role@example.com');
        $inactiveSuperAdmin = $this->createSuperAdmin('inactive-super-role@example.com');
        $inactiveSuperAdmin->update(['is_active' => false]);
        $token = $this->adminTokenFor($activeSuperAdmin);

        $this->putJson(ApiRouting::path('/admin/users/').$inactiveSuperAdmin->id.'/roles', [
            'role_ids' => [],
        ], ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertFalse($inactiveSuperAdmin->refresh()->hasRole('super-admin'));
        $this->assertTrue($activeSuperAdmin->refresh()->hasRole('super-admin'));
    }

    public function test_active_super_admin_role_can_be_removed_when_another_active_super_admin_remains(): void
    {
        $this->seedUserRoleManagementPermission();
        $actingSuperAdmin = $this->createSuperAdmin('acting-active-super-role@example.com');
        $targetSuperAdmin = $this->createSuperAdmin('target-active-super-role@example.com');
        $token = $this->adminTokenFor($actingSuperAdmin);

        $this->putJson(ApiRouting::path('/admin/users/').$targetSuperAdmin->id.'/roles', [
            'role_ids' => [],
        ], ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertTrue($actingSuperAdmin->refresh()->hasRole('super-admin'));
        $this->assertFalse($targetSuperAdmin->refresh()->hasRole('super-admin'));
    }

    public function test_role_name_update_audits_the_permissions_that_remain_assigned(): void
    {
        $permission = $this->createPermission('dynamic.retained.view');
        $role = Role::findOrCreate('retained-role', 'admin');
        $role->givePermissionTo($permission);
        $token = $this->managerTokenFor(['system.role.update']);

        $this->patchJson(ApiRouting::path("/admin/roles/{$role->id}"), [
            'name' => 'renamed-retained-role',
        ], ['Authorization' => 'Bearer '.$token])->assertOk();

        $activity = Activity::query()
            ->where('subject_type', $role->getMorphClass())
            ->where('subject_id', $role->id)
            ->where('event', 'updated')
            ->latest('id')
            ->firstOrFail();

        $this->assertSame([$permission->name], $activity->properties->get('attributes')['permissions']);
    }

    public function test_role_sync_rejects_permission_deleted_after_validation_without_losing_old_permissions(): void
    {
        $oldPermission = $this->createPermission('dynamic.retained.permission');
        $deletedPermission = $this->createPermission('dynamic.deleted.permission');
        $role = Role::findOrCreate('permission-delete-race', 'admin');
        $role->givePermissionTo($oldPermission);
        $token = $this->managerTokenFor(['system.role.update']);
        $this->app->afterResolving(UpdateRoleRequest::class, function () use ($deletedPermission): void {
            $deletedPermission->delete();
        });

        $this->patchJson(ApiRouting::path("/admin/roles/{$role->id}"), [
            'permission_ids' => [$deletedPermission->id],
        ], ['Authorization' => 'Bearer '.$token])
            ->assertUnprocessable()
            ->assertJsonPath('code', 422)
            ->assertJsonPath('errors.permission_ids', ['One or more selected permissions no longer exist.'])
            ->assertJsonPath('message', 'One or more selected permissions no longer exist.');

        $this->assertSame([$oldPermission->name], $this->rolePermissionNames($role));
    }

    public function test_user_role_sync_rejects_role_deleted_after_validation_without_losing_old_roles(): void
    {
        $oldRole = Role::findOrCreate('retained-user-role', 'admin');
        $deletedRole = Role::findOrCreate('deleted-user-role', 'admin');
        $user = User::factory()->create();
        $user->assignRole($oldRole);
        $token = $this->managerTokenFor(['system.user.assign-role']);
        $this->app->afterResolving(SyncUserRolesRequest::class, function () use ($deletedRole): void {
            $deletedRole->delete();
        });

        $this->putJson(ApiRouting::path("/admin/users/{$user->id}/roles"), [
            'role_ids' => [$deletedRole->id],
        ], ['Authorization' => 'Bearer '.$token])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('role_ids');

        $this->assertSame([$oldRole->name], $this->userRoleNames($user));
    }

    public function test_role_creation_rolls_back_when_activity_recording_fails(): void
    {
        $this->createPermission('system.role.create', ['is_system' => true]);
        $permission = $this->createPermission('dynamic.rollback.create');
        $token = $this->managerTokenFor(['system.role.create']);
        $this->bindFailingActivityRecorder();

        $this->assertAuditFailure(function () use ($permission, $token): void {
            $this->postJson(ApiRouting::path('/admin/roles'), [
                'name' => 'rollback-created-role',
                'permission_ids' => [$permission->id],
            ], ['Authorization' => 'Bearer '.$token]);
        });

        $this->assertDatabaseMissing('roles', [
            'name' => 'rollback-created-role',
            'guard_name' => 'admin',
        ]);
    }

    public function test_role_permission_revocation_clears_cache_repopulated_before_commit(): void
    {
        $this->seedRoleManagementPermissions();
        $permission = $this->createPermission('dynamic.revoked.view');
        $role = Role::findOrCreate('revoked-role', 'admin');
        $role->givePermissionTo($permission);
        $user = User::factory()->create();
        $user->assignRole($role);
        $token = $this->managerTokenFor(['system.role.update']);
        $registrar = app(PermissionRegistrar::class);
        $registrar->getPermissions();
        $oldCache = $registrar->getCacheRepository()->get($registrar->cacheKey);
        $this->assertTrue($user->checkPermissionTo($permission->name));

        $this->app->instance(AdminActivityRecorder::class, new class($oldCache) extends AdminActivityRecorder
        {
            public function __construct(private mixed $oldCache) {}

            public function record(Model $subject, string $event, array $properties = []): ?Activity
            {
                $activity = parent::record($subject, $event, $properties);
                $registrar = app(PermissionRegistrar::class);
                $registrar->getCacheRepository()->put($registrar->cacheKey, $this->oldCache, 60);

                return $activity;
            }
        });

        $this->patchJson(ApiRouting::path("/admin/roles/{$role->id}"), [
            'permission_ids' => [],
        ], ['Authorization' => 'Bearer '.$token])->assertOk();

        $registrar->clearPermissionsCollection();
        $this->assertFalse($user->fresh()->checkPermissionTo($permission->name));
    }

    public function test_role_update_rolls_back_when_activity_recording_fails(): void
    {
        $this->seedRoleManagementPermissions();
        $role = Role::findOrCreate('rollback-updated-role', 'admin');
        $oldPermission = $this->createPermission('dynamic.rollback.update.old');
        $newPermission = $this->createPermission('dynamic.rollback.update.new');
        $role->givePermissionTo($oldPermission);
        $token = $this->managerTokenFor(['system.role.update']);
        $this->bindFailingActivityRecorder();

        $this->assertAuditFailure(function () use ($newPermission, $role, $token): void {
            $this->patchJson(ApiRouting::path('/admin/roles/').$role->id, [
                'name' => 'rollback-updated-role-renamed',
                'permission_ids' => [$newPermission->id],
            ], ['Authorization' => 'Bearer '.$token]);
        });

        $this->assertSame('rollback-updated-role', $role->refresh()->name);
        $this->assertSame([$oldPermission->name], $this->rolePermissionNames($role));
    }

    public function test_role_permission_sync_rolls_back_when_activity_recording_fails(): void
    {
        $this->seedRoleManagementPermissions();
        $role = Role::findOrCreate('rollback-synced-role', 'admin');
        $oldPermission = $this->createPermission('dynamic.rollback.sync.old');
        $newPermission = $this->createPermission('dynamic.rollback.sync.new');
        $role->givePermissionTo($oldPermission);
        $token = $this->managerTokenFor(['system.role.update']);
        $this->bindFailingActivityRecorder();

        $this->assertAuditFailure(function () use ($newPermission, $role, $token): void {
            $this->patchJson(ApiRouting::path('/admin/roles/').$role->id, [
                'permission_ids' => [$newPermission->id],
            ], ['Authorization' => 'Bearer '.$token]);
        });

        $this->assertSame([$oldPermission->name], $this->rolePermissionNames($role));
    }

    public function test_role_deletion_rolls_back_when_activity_recording_fails(): void
    {
        $this->seedRoleManagementPermissions();
        $role = Role::findOrCreate('rollback-deleted-role', 'admin');
        $token = $this->managerTokenFor(['system.role.delete']);
        $this->bindFailingActivityRecorder();

        $this->assertAuditFailure(function () use ($role, $token): void {
            $this->deleteJson(ApiRouting::path('/admin/roles/').$role->id, [], ['Authorization' => 'Bearer '.$token]);
        });

        $this->assertDatabaseHas('roles', [
            'id' => $role->id,
            'name' => 'rollback-deleted-role',
            'guard_name' => 'admin',
        ]);
    }

    public function test_user_role_sync_rolls_back_when_activity_recording_fails(): void
    {
        $this->seedUserRoleManagementPermission();
        $oldRole = Role::findOrCreate('rollback-user-role-old', 'admin');
        $newRole = Role::findOrCreate('rollback-user-role-new', 'admin');
        $target = User::factory()->create(['email' => 'rollback-user-role@example.com']);
        $target->assignRole($oldRole);
        $token = $this->managerTokenFor(['system.user.assign-role']);
        $this->bindFailingActivityRecorder();

        $this->assertAuditFailure(function () use ($newRole, $target, $token): void {
            $this->putJson(ApiRouting::path('/admin/users/').$target->id.'/roles', [
                'role_ids' => [$newRole->id],
            ], ['Authorization' => 'Bearer '.$token]);
        });

        $this->assertSame([$oldRole->name], $this->userRoleNames($target));
    }

    private function seedRoleManagementPermissions(): void
    {
        $this->createPermission('system.role.update', ['is_system' => true]);
        $this->createPermission('system.role.delete', ['is_system' => true]);
    }

    private function seedUserRoleManagementPermission(): void
    {
        $this->createPermission('system.user.assign-role', ['is_system' => true]);
    }

    private function bindFailingActivityRecorder(): void
    {
        $this->app->instance(AdminActivityRecorder::class, new class extends AdminActivityRecorder
        {
            public function record(Model $subject, string $event, array $properties = []): ?Activity
            {
                throw new RuntimeException('Audit recorder failed');
            }
        });
    }

    private function assertAuditFailure(callable $request): void
    {
        $this->withoutExceptionHandling();

        try {
            $request();
            $this->fail('Expected audit recorder failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Audit recorder failed', $exception->getMessage());
        }
    }

    /**
     * @return array<int, string>
     */
    private function rolePermissionNames(Role $role): array
    {
        return $role->refresh()
            ->permissions()
            ->pluck('name')
            ->sort()
            ->values()
            ->all();
    }

    /**
     * @return array<int, string>
     */
    private function userRoleNames(User $user): array
    {
        return $user->refresh()
            ->roles()
            ->pluck('name')
            ->sort()
            ->values()
            ->all();
    }
}
