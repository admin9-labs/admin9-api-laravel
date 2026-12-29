<?php

namespace Tests\Integration\MySql;

use App\Models\Menu;
use App\Models\Permission;
use App\Models\User;
use App\Support\Admin\MenuHierarchyValidator;
use App\Support\Admin\ReservedAdminRole;
use App\Support\ApiRouting;
use Database\Seeders\AdminAuditLogMenuSeeder;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPOpenSourceSaver\JWTAuth\JWTGuard;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Tests\Feature\Concerns\InteractsWithAdminRbac;
use Tests\Support\MySqlConcurrencyDatabaseGuard;
use Tests\TestCase;

#[Group('mysql-concurrency')]
class AdminSuperAdminConcurrencyTest extends TestCase
{
    use InteractsWithAdminRbac;

    private const PROCESS_TIMEOUT_SECONDS = 20;

    private const SYNCHRONIZATION_TIMEOUT_SECONDS = 10;

    /**
     * @var array{database: string, version: string, version_comment: string}
     */
    private array $databaseMetadata;

    private static bool $environmentReported = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->databaseMetadata = MySqlConcurrencyDatabaseGuard::assertSafe();
        $this->reportEnvironment();
    }

    public function test_concurrent_disables_preserve_an_active_super_admin(): void
    {
        foreach (range(1, $this->rounds()) as $round) {
            $this->resetDatabase();
            $this->createPermission('system.user.update');

            $firstSuperAdmin = $this->createSuperAdmin("disable-first-{$round}@example.com");
            $secondSuperAdmin = $this->createSuperAdmin("disable-second-{$round}@example.com");
            $firstToken = $this->tokenFor($firstSuperAdmin);
            $secondToken = $this->tokenFor($secondSuperAdmin);

            $results = $this->raceRequests(
                scenario: "disable-round-{$round}",
                targetIds: [$firstSuperAdmin->id, $secondSuperAdmin->id],
                requests: [
                    $this->request('PATCH', ApiRouting::path("/admin/users/{$secondSuperAdmin->id}"), $firstToken, ['is_active' => false]),
                    $this->request('PATCH', ApiRouting::path("/admin/users/{$firstSuperAdmin->id}"), $secondToken, ['is_active' => false]),
                ],
            );

            $this->assertSerializedOutcome($results, 409, 'last active super-admin cannot be disabled');
            $this->assertCount(1, $this->activeSuperAdminIds());
            $this->assertSame(1, User::query()
                ->whereKey([$firstSuperAdmin->id, $secondSuperAdmin->id])
                ->where('is_active', true)
                ->count());
        }
    }

    public function test_revoking_super_admin_while_reserved_account_writes_wait_returns_422_without_mutation_or_audit(): void
    {
        foreach (range(1, $this->rounds()) as $round) {
            $this->resetDatabase();
            $this->createPermission('system.user.update');
            $this->createPermission('system.user.delete');
            $this->createPermission('system.user.reset-password');
            $actor = $this->createSuperAdmin('revoked-admin@example.com');
            $target = $this->createSuperAdmin('protected-admin@example.com');
            $this->createSuperAdmin('remaining-admin@example.com');
            $token = $this->tokenFor($actor);
            $url = ApiRouting::adminPath("/users/{$target->id}");
            $auditCount = DB::table('activity_log')->count();

            $results = $this->raceRequests(
                scenario: "revoke-super-admin-round-{$round}",
                targetIds: [$actor->id, $target->id],
                requests: [
                    $this->request('PATCH', $url, $token, ['email' => 'denied@example.com']),
                    $this->request('DELETE', $url, $token),
                    $this->request('PUT', $url.'/password', $token, [
                        'password' => 'denied-change',
                        'password_confirmation' => 'denied-change',
                    ]),
                ],
                revokeSuperAdmin: $actor,
            );

            foreach ($results as $result) {
                $this->assertSame(422, $result['status']);
                $this->assertSame('Only super-admin users may manage accounts with reserved admin roles.', $result['body']['errors']['user'][0] ?? null);
            }
            $this->assertFalse($actor->fresh()->hasRole('super-admin'));
            $this->assertTrue($target->refresh()->hasRole('super-admin'));
            $this->assertSame('protected-admin@example.com', $target->email);
            $this->assertSame(1, $target->auth_version);
            $this->assertTrue(Hash::check('password', $target->password));
            $this->assertDatabaseCount('activity_log', $auditCount);
        }
    }

    public function test_collation_equivalent_role_does_not_authorize_reserved_account_writes(): void
    {
        $this->resetDatabase();
        $actor = User::factory()->create();
        $actor->assignRole(Role::findOrCreate('Super-Admin', 'admin'));
        $actor->givePermissionTo($this->createPermission('system.user.delete'));
        $target = User::factory()->create();
        $target->assignRole(Role::findOrCreate('system-admin', 'admin'));

        $this->deleteJson(ApiRouting::adminPath("/users/{$target->id}"), [], ['Authorization' => 'Bearer '.$this->tokenFor($actor)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('user');

        $this->assertModelExists($target);
    }

    public function test_case_insensitive_reserved_role_names_cannot_elevate_an_ordinary_admin(): void
    {
        $this->resetDatabase();
        $this->createPermission('system.user.assign-role');
        $this->createSuperAdmin('canonical-super-admin@example.com');
        Role::findOrCreate('system-admin', 'admin');
        $manager = User::factory()->create();
        $manager->givePermissionTo('system.user.assign-role');
        $target = User::factory()->create();
        $token = $this->tokenFor($manager);

        foreach (['SUPER-ADMIN', 'SYSTEM-ADMIN', 'súper-admin'] as $roleName) {
            $role = Role::query()->where('guard_name', 'admin')->where('name', $roleName)->firstOrFail();
            $this->putJson(ApiRouting::path("/admin/users/{$target->id}/roles"), [
                'role_ids' => [$role->id],
            ], ['Authorization' => 'Bearer '.$token])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('role_ids');

            $this->putJson(ApiRouting::path("/admin/users/{$target->id}/roles"), [
                'role_ids' => [$roleName],
            ], ['Authorization' => 'Bearer '.$token])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('role_ids.0');

            $this->assertFalse($target->refresh()->roles()->exists());
        }
    }

    public function test_concurrent_deletes_preserve_an_active_super_admin(): void
    {
        foreach (range(1, $this->rounds()) as $round) {
            $this->resetDatabase();
            $this->createPermission('system.user.delete');

            $firstSuperAdmin = $this->createSuperAdmin("delete-first-{$round}@example.com");
            $secondSuperAdmin = $this->createSuperAdmin("delete-second-{$round}@example.com");
            $firstToken = $this->tokenFor($firstSuperAdmin);
            $secondToken = $this->tokenFor($secondSuperAdmin);

            $results = $this->raceRequests(
                scenario: "delete-round-{$round}",
                targetIds: [$firstSuperAdmin->id, $secondSuperAdmin->id],
                requests: [
                    $this->request('DELETE', ApiRouting::path("/admin/users/{$secondSuperAdmin->id}"), $firstToken),
                    $this->request('DELETE', ApiRouting::path("/admin/users/{$firstSuperAdmin->id}"), $secondToken),
                ],
            );

            $this->assertSerializedOutcome($results, 409, 'last active super-admin cannot be deleted');
            $this->assertCount(1, $this->activeSuperAdminIds());
            $this->assertSame(1, User::query()
                ->whereKey([$firstSuperAdmin->id, $secondSuperAdmin->id])
                ->count());
        }
    }

    public function test_concurrent_role_removals_preserve_an_active_super_admin(): void
    {
        foreach (range(1, $this->rounds()) as $round) {
            $this->resetDatabase();
            $this->createPermission('system.user.assign-role');

            $firstSuperAdmin = $this->createSuperAdmin("role-first-{$round}@example.com");
            $secondSuperAdmin = $this->createSuperAdmin("role-second-{$round}@example.com");
            $firstToken = $this->tokenFor($firstSuperAdmin);
            $secondToken = $this->tokenFor($secondSuperAdmin);

            $results = $this->raceRequests(
                scenario: "role-round-{$round}",
                targetIds: [$firstSuperAdmin->id, $secondSuperAdmin->id],
                requests: [
                    $this->request('PUT', ApiRouting::path("/admin/users/{$secondSuperAdmin->id}/roles"), $firstToken, ['role_ids' => []]),
                    $this->request('PUT', ApiRouting::path("/admin/users/{$firstSuperAdmin->id}/roles"), $secondToken, ['role_ids' => []]),
                ],
            );

            $this->assertSerializedOutcome($results, 409, 'last active super-admin cannot lose the super-admin role');
            $this->assertCount(1, $this->activeSuperAdminIds());
            $this->assertSame(2, User::query()
                ->whereKey([$firstSuperAdmin->id, $secondSuperAdmin->id])
                ->where('is_active', true)
                ->count());
        }
    }

    public function test_permission_deletion_serializes_concurrent_role_creation(): void
    {
        foreach (range(1, $this->rounds()) as $round) {
            $this->resetDatabase();
            $this->createPermission('system.permission.delete');
            $this->createPermission('system.role.create');

            $permission = $this->createPermission("dynamic.concurrent.create.{$round}");
            $roleName = "concurrent-created-role-{$round}";
            $directUser = User::factory()->create(['email' => "concurrent-create-direct-{$round}@example.com"]);
            $manager = User::factory()->create(['email' => "concurrent-create-manager-{$round}@example.com"]);
            $manager->givePermissionTo(['system.permission.delete', 'system.role.create']);
            $token = $this->tokenFor($manager);

            $results = $this->racePermissionDeletionWithRoleWrite(
                scenario: "permission-role-create-round-{$round}",
                permission: $permission,
                token: $token,
                roleRequest: $this->request('POST', ApiRouting::path('/admin/roles'), $token, [
                    'name' => $roleName,
                    'permission_ids' => [$permission->id],
                ]),
                directUser: $directUser,
            );

            $this->assertPermissionDeletionConflict($results, "role-create-round-{$round}");
            $this->assertDatabaseMissing('permissions', ['id' => $permission->id]);
            $this->assertDatabaseMissing('roles', [
                'name' => $roleName,
                'guard_name' => 'admin',
            ]);
            $this->assertDatabaseMissing('role_has_permissions', [
                'permission_id' => $permission->id,
            ]);
            $this->assertDatabaseMissing('model_has_permissions', [
                'permission_id' => $permission->id,
                'model_id' => $directUser->id,
                'model_type' => User::class,
            ]);
        }
    }

    public function test_concurrent_permission_syncs_preserve_one_complete_role_assignment(): void
    {
        foreach (range(1, $this->rounds()) as $round) {
            $this->resetDatabase();
            $this->createPermission('system.role.update');
            $firstPermission = $this->createPermission('dynamic.concurrent.first');
            $secondPermission = $this->createPermission('dynamic.concurrent.second');
            $role = Role::findOrCreate('concurrent-empty-role', 'admin');
            $manager = User::factory()->create();
            $manager->givePermissionTo('system.role.update');
            $token = $this->tokenFor($manager);

            $results = $this->raceRequests(
                scenario: "role-sync-round-{$round}",
                targetIds: [$manager->id],
                requests: [
                    $this->request('PATCH', ApiRouting::path("/admin/roles/{$role->id}"), $token, [
                        'permission_ids' => [$firstPermission->id],
                    ]),
                    $this->request('PATCH', ApiRouting::path("/admin/roles/{$role->id}"), $token, [
                        'permission_ids' => [$secondPermission->id],
                    ]),
                ],
                role: $role,
            );

            $this->assertSame([200, 200], array_column($results, 'status'), json_encode($results, JSON_THROW_ON_ERROR));
            $permissionNames = $role->refresh()->permissions()->pluck('name')->all();
            $this->assertCount(1, $permissionNames);
            $this->assertContains($permissionNames[0], [$firstPermission->name, $secondPermission->name]);
        }
    }

    public function test_role_writes_use_ids_even_when_permission_names_match_under_database_collation(): void
    {
        $this->resetDatabase();
        $this->createPermission('system.role.create');
        $this->createPermission('system.role.update');
        $permission = $this->createPermission('dynamic.canonical.view');
        $memberPermission = $this->createPermission('DYNAMIC.CANONICAL.VIEW', guardName: 'member');
        $manager = User::factory()->create();
        $manager->givePermissionTo(['system.role.create', 'system.role.update']);
        $headers = ['Authorization' => 'Bearer '.$this->tokenFor($manager)];

        $created = $this->postJson(ApiRouting::path('/admin/roles'), [
            'name' => 'canonical-permission-role',
            'permission_ids' => [$permission->id],
        ], $headers)->assertOk()->assertJsonPath('data.permissions.0.name', $permission->name);
        $roleId = $created->json('data.id');

        $this->patchJson(ApiRouting::path("/admin/roles/{$roleId}"), [
            'permission_ids' => [$memberPermission->id],
        ], $headers)->assertUnprocessable()->assertJsonValidationErrors('permission_ids');

        $this->patchJson(ApiRouting::path("/admin/roles/{$roleId}"), [
            'permission_ids' => ['DYNAMIC.CANONICAL.VIEW'],
        ], $headers)->assertUnprocessable()->assertJsonValidationErrors('permission_ids.0');
        $this->assertDatabaseHas('role_has_permissions', ['role_id' => $roleId, 'permission_id' => $permission->id]);
        $this->assertDatabaseMissing('role_has_permissions', ['role_id' => $roleId, 'permission_id' => $memberPermission->id]);
    }

    public function test_permission_deletion_serializes_concurrent_role_update(): void
    {
        foreach (range(1, $this->rounds()) as $round) {
            $this->resetDatabase();
            $this->createPermission('system.permission.delete');
            $this->createPermission('system.role.update');

            $permission = $this->createPermission("dynamic.concurrent.update.{$round}");
            $retainedPermission = $this->createPermission("dynamic.concurrent.update.retained.{$round}");
            $originalRoleName = "concurrent-original-role-{$round}";
            $updatedRoleName = "concurrent-updated-role-{$round}";
            $role = Role::findOrCreate($originalRoleName, 'admin');
            $role->givePermissionTo($retainedPermission);
            $directUser = User::factory()->create(['email' => "concurrent-update-direct-{$round}@example.com"]);
            $manager = User::factory()->create(['email' => "concurrent-update-manager-{$round}@example.com"]);
            $manager->givePermissionTo(['system.permission.delete', 'system.role.update']);
            $token = $this->tokenFor($manager);

            $results = $this->racePermissionDeletionWithRoleWrite(
                scenario: "permission-role-update-round-{$round}",
                permission: $permission,
                token: $token,
                roleRequest: $this->request('PATCH', ApiRouting::path("/admin/roles/{$role->id}"), $token, [
                    'name' => $updatedRoleName,
                    'permission_ids' => [$permission->id],
                ]),
                directUser: $directUser,
            );

            $this->assertPermissionDeletionConflict($results, "role-update-round-{$round}");
            $this->assertDatabaseMissing('permissions', ['id' => $permission->id]);
            $this->assertDatabaseHas('roles', [
                'id' => $role->id,
                'name' => $originalRoleName,
                'guard_name' => 'admin',
            ]);
            $this->assertDatabaseMissing('roles', [
                'id' => $role->id,
                'name' => $updatedRoleName,
            ]);
            $this->assertDatabaseMissing('role_has_permissions', [
                'permission_id' => $permission->id,
                'role_id' => $role->id,
            ]);
            $this->assertDatabaseHas('role_has_permissions', [
                'permission_id' => $retainedPermission->id,
                'role_id' => $role->id,
            ]);
            $this->assertDatabaseMissing('model_has_permissions', [
                'permission_id' => $permission->id,
                'model_id' => $directUser->id,
                'model_type' => User::class,
            ]);
        }
    }

    public function test_permission_deletion_serializes_concurrent_role_permission_sync_and_direct_user_assignment(): void
    {
        foreach (range(1, $this->rounds()) as $round) {
            $this->resetDatabase();
            $this->createPermission('system.permission.delete');
            $this->createPermission('system.role.update');

            $permission = $this->createPermission("dynamic.concurrent.sync.{$round}");
            $retainedPermission = $this->createPermission("dynamic.concurrent.sync.retained.{$round}");
            $role = Role::findOrCreate("concurrent-sync-role-{$round}", 'admin');
            $role->givePermissionTo($retainedPermission);
            $directUser = User::factory()->create(['email' => "concurrent-sync-direct-{$round}@example.com"]);
            $manager = User::factory()->create(['email' => "concurrent-sync-manager-{$round}@example.com"]);
            $manager->givePermissionTo(['system.permission.delete', 'system.role.update']);
            $token = $this->tokenFor($manager);

            $results = $this->racePermissionDeletionWithRoleWrite(
                scenario: "permission-role-sync-round-{$round}",
                permission: $permission,
                token: $token,
                roleRequest: $this->request(
                    'PATCH',
                    ApiRouting::path("/admin/roles/{$role->id}"),
                    $token,
                    ['permission_ids' => [$permission->id]],
                ),
                directUser: $directUser,
            );

            $this->assertPermissionDeletionConflict($results, "role-sync-round-{$round}");
            $this->assertDatabaseMissing('permissions', ['id' => $permission->id]);
            $this->assertDatabaseMissing('role_has_permissions', [
                'permission_id' => $permission->id,
                'role_id' => $role->id,
            ]);
            $this->assertDatabaseHas('role_has_permissions', [
                'permission_id' => $retainedPermission->id,
                'role_id' => $role->id,
            ]);
            $this->assertDatabaseMissing('model_has_permissions', [
                'permission_id' => $permission->id,
                'model_id' => $directUser->id,
                'model_type' => User::class,
            ]);
        }
    }

    public function test_concurrent_menu_parent_updates_cannot_commit_a_cycle(): void
    {
        foreach (range(1, $this->rounds()) as $round) {
            $this->resetDatabase();
            $this->createPermission('system.menu.update');

            $root = Menu::factory()->directory()->create(['code' => "concurrent-menu-root-{$round}"]);
            $page = Menu::factory()->create([
                'parent_id' => $root->id,
                'code' => "concurrent-menu-page-{$round}",
                'type' => Menu::TYPE_PAGE,
            ]);
            $directory = Menu::factory()->directory()->create(['code' => "concurrent-menu-directory-{$round}"]);
            $manager = User::factory()->create(['email' => "concurrent-menu-cycle-manager-{$round}@example.com"]);
            $manager->givePermissionTo('system.menu.update');
            $token = $this->tokenFor($manager);

            $results = $this->raceMenuParentRequests(
                scenario: "menu-cycle-round-{$round}",
                targetIds: [$page->id, $directory->id],
                requests: [
                    $this->request('PATCH', ApiRouting::path("/admin/menus/{$page->id}"), $token, [
                        'type' => Menu::TYPE_PAGE,
                        'parent_id' => $directory->id,
                    ]),
                    $this->request('PATCH', ApiRouting::path("/admin/menus/{$directory->id}"), $token, [
                        'type' => Menu::TYPE_BUTTON,
                        'parent_id' => $page->id,
                    ]),
                ],
            );

            $this->assertSerializedOutcome(
                $results,
                422,
                strtolower(MenuHierarchyValidator::DESCENDANT_PARENT_MESSAGE),
            );
            $rejection = collect($results)->firstWhere('status', 422);
            $this->assertIsArray($rejection);
            $this->assertContains(
                MenuHierarchyValidator::DESCENDANT_PARENT_MESSAGE,
                $rejection['body']['errors']['parent_id'] ?? [],
            );

            $page->refresh();
            $directory->refresh();

            $pageMoveCommitted = $page->parent_id === $directory->id
                && $directory->parent_id === null
                && $directory->type === Menu::TYPE_DIRECTORY;
            $directoryMoveCommitted = $page->parent_id === $root->id
                && $directory->parent_id === $page->id
                && $directory->type === Menu::TYPE_BUTTON;

            $this->assertTrue($pageMoveCommitted || $directoryMoveCommitted);
        }
    }

    public function test_menu_parent_delete_serializes_concurrent_child_creation(): void
    {
        foreach (range(1, $this->rounds()) as $round) {
            $this->resetDatabase();
            $this->createPermission('system.menu.create');
            $this->createPermission('system.menu.delete');

            $parent = Menu::factory()->directory()->create(['code' => "concurrent-menu-parent-{$round}"]);
            $childCode = "concurrent-menu-child-{$round}";
            $manager = User::factory()->create(['email' => "concurrent-menu-manager-{$round}@example.com"]);
            $manager->givePermissionTo(['system.menu.create', 'system.menu.delete']);
            $token = $this->tokenFor($manager);

            $results = $this->raceMenuParentRequests(
                scenario: "menu-delete-create-round-{$round}",
                targetIds: [$parent->id],
                requests: [
                    $this->request('DELETE', ApiRouting::path("/admin/menus/{$parent->id}"), $token),
                    $this->request('POST', ApiRouting::path('/admin/menus'), $token, [
                        'name' => "Concurrent Child {$round}",
                        'code' => $childCode,
                        'type' => Menu::TYPE_PAGE,
                        'parent_id' => $parent->id,
                    ]),
                ],
            );

            $parentExists = Menu::query()->whereKey($parent->id)->exists();
            $child = Menu::query()->where('code', $childCode)->first();

            if ($parentExists) {
                $this->assertSame([409, 200], array_column($results, 'status'), json_encode($results, JSON_THROW_ON_ERROR));
                $this->assertInstanceOf(Menu::class, $child);
                $this->assertSame($parent->id, $child->parent_id);
            } else {
                $this->assertSame([200, 422], array_column($results, 'status'), json_encode($results, JSON_THROW_ON_ERROR));
                $this->assertNotEmpty($results[1]['body']['errors']['parent_id']);
                $this->assertNull($child);
            }
        }
    }

    public function test_menu_parent_delete_serializes_concurrent_structure_update(): void
    {
        foreach (range(1, $this->rounds()) as $round) {
            $this->resetDatabase();
            $this->createPermission('system.menu.update');
            $this->createPermission('system.menu.delete');

            $originalParent = Menu::factory()->directory()->create(['code' => "concurrent-original-parent-{$round}"]);
            $targetParent = Menu::factory()->directory()->create(['code' => "concurrent-target-parent-{$round}"]);
            $page = Menu::factory()->create([
                'parent_id' => $originalParent->id,
                'code' => "concurrent-reparent-page-{$round}",
                'type' => Menu::TYPE_PAGE,
            ]);
            $manager = User::factory()->create(['email' => "concurrent-reparent-manager-{$round}@example.com"]);
            $manager->givePermissionTo(['system.menu.update', 'system.menu.delete']);
            $token = $this->tokenFor($manager);

            $results = $this->raceMenuParentRequests(
                scenario: "menu-delete-reparent-round-{$round}",
                targetIds: [$targetParent->id],
                requests: [
                    $this->request('PATCH', ApiRouting::path("/admin/menus/{$page->id}"), $token, [
                        'parent_id' => $targetParent->id,
                    ]),
                    $this->request('DELETE', ApiRouting::path("/admin/menus/{$targetParent->id}"), $token),
                ],
            );

            $page->refresh();
            $this->assertTrue(Menu::query()
                ->whereKey($page->parent_id)
                ->where('type', Menu::TYPE_DIRECTORY)
                ->exists());

            if (Menu::query()->whereKey($targetParent->id)->exists()) {
                $this->assertSame([200, 409], array_column($results, 'status'), json_encode($results, JSON_THROW_ON_ERROR));
                $this->assertSame($targetParent->id, $page->parent_id);
            } else {
                $this->assertSame([422, 200], array_column($results, 'status'), json_encode($results, JSON_THROW_ON_ERROR));
                $this->assertNotEmpty($results[0]['body']['errors']['parent_id']);
                $this->assertSame($originalParent->id, $page->parent_id);
            }
        }
    }

    public function test_concurrent_seeded_menu_deletes_create_one_tombstone(): void
    {
        foreach (range(1, $this->rounds()) as $round) {
            $this->resetDatabase();
            $this->createPermission('system.menu.delete');

            $menu = Menu::factory()->directory()->create(['code' => "concurrent-seeded-delete-{$round}"]);
            $seedKey = "admin9.test.concurrent-delete-{$round}";
            $menu->setAttribute('seed_key', $seedKey);
            $menu->save();
            $manager = User::factory()->create(['email' => "concurrent-menu-delete-manager-{$round}@example.com"]);
            $manager->givePermissionTo('system.menu.delete');
            $token = $this->tokenFor($manager);

            $results = $this->raceMenuParentRequests(
                scenario: "menu-double-delete-round-{$round}",
                targetIds: [$menu->id],
                requests: [
                    $this->request('DELETE', ApiRouting::path("/admin/menus/{$menu->id}"), $token),
                    $this->request('DELETE', ApiRouting::path("/admin/menus/{$menu->id}"), $token),
                ],
            );

            $this->assertSame([200, 200], array_column($results, 'status'), json_encode($results, JSON_THROW_ON_ERROR));
            $this->assertDatabaseMissing('menus', ['id' => $menu->id]);
            $this->assertSame(1, DB::table('menu_seed_tombstones')->where('seed_key', $seedKey)->count());
        }
    }

    public function test_seeded_menu_delete_serializes_with_seeder_rerun(): void
    {
        foreach (range(1, $this->rounds()) as $round) {
            $this->resetDatabase();
            $this->createPermission('system.activity-log.view');
            $this->createPermission('system.login-log.view');
            $this->createPermission('system.menu.delete');
            $system = Menu::factory()->directory()->create(['code' => 'system']);
            $system->setAttribute('seed_key', 'admin9.core.system');
            $system->save();
            (new AdminAuditLogMenuSeeder)->run();
            $logs = Menu::query()->where('seed_key', 'admin9.core.system.logs')->firstOrFail();
            $manager = User::factory()->create(['email' => "concurrent-seeder-manager-{$round}@example.com"]);
            $manager->givePermissionTo('system.menu.delete');
            $request = $this->request(
                'DELETE',
                ApiRouting::path("/admin/menus/{$logs->id}"),
                $this->tokenFor($manager),
            );

            $results = $this->raceMenuDeletionWithSeeder(
                "menu-seeder-delete-round-{$round}",
                $logs,
                $request,
            );

            $this->assertSame([200, 200], array_column($results, 'status'), json_encode($results, JSON_THROW_ON_ERROR));
            $this->assertDatabaseMissing('menus', ['seed_key' => 'admin9.core.system.logs']);
            $this->assertSame(1, DB::table('menu_seed_tombstones')
                ->where('seed_key', 'admin9.core.system.logs')
                ->count());
        }
    }

    /**
     * @param  array{method: string, uri: string, token: string, payload: array<string, mixed>}  $roleRequest
     * @return array<int, array{status: int, body: array<string, mixed>, connection_id: int}>
     */
    private function racePermissionDeletionWithRoleWrite(
        string $scenario,
        Permission $permission,
        string $token,
        array $roleRequest,
        User $directUser,
    ): array {
        $temporaryDirectory = $this->createTemporaryDirectory($scenario);
        $pausedFile = $temporaryDirectory.'/permission-delete-paused';
        $releaseFile = $temporaryDirectory.'/permission-delete-release';
        $processes = [];

        try {
            $deleteReadyFile = $temporaryDirectory.'/delete-worker.json';
            $deleteProcess = $this->startRequestProcess(
                $this->request('DELETE', ApiRouting::path("/admin/permissions/{$permission->id}"), $token),
                $deleteReadyFile,
                [
                    'MYSQL_CONCURRENCY_PERMISSION_DELETE_ID' => (string) $permission->id,
                    'MYSQL_CONCURRENCY_PERMISSION_DELETE_PAUSED_FILE' => $pausedFile,
                    'MYSQL_CONCURRENCY_PERMISSION_DELETE_RELEASE_FILE' => $releaseFile,
                ],
            );
            $processes[] = ['process' => $deleteProcess, 'ready_file' => $deleteReadyFile];
            $deleteConnectionId = $this->waitForReadyWorkers($processes)[0];
            $this->waitForBarrierFile($pausedFile, $deleteProcess);

            $roleReadyFile = $temporaryDirectory.'/role-write-worker.json';
            $roleWriteProcess = $this->startRequestProcess($roleRequest, $roleReadyFile);
            $directReadyFile = $temporaryDirectory.'/direct-assignment-worker.json';
            $directAssignmentProcess = $this->startDirectPermissionAssignmentProcess(
                $directUser->id,
                $permission->id,
                $directReadyFile,
            );
            $assignmentProcesses = [
                ['process' => $roleWriteProcess, 'ready_file' => $roleReadyFile],
                ['process' => $directAssignmentProcess, 'ready_file' => $directReadyFile],
            ];
            $processes = [...$processes, ...$assignmentProcesses];

            $assignmentConnectionIds = $this->waitForReadyWorkers($assignmentProcesses);
            $parentConnectionId = $this->connectionId(DB::connection());
            $this->assertCount(4, array_unique([
                $parentConnectionId,
                $deleteConnectionId,
                ...$assignmentConnectionIds,
            ]));
            $this->waitForLockWaits(DB::connection(), $assignmentConnectionIds, $assignmentProcesses);
            $this->assertPermissionDeletionBlocksAssignments(DB::connection(), $assignmentConnectionIds, $deleteConnectionId);

            $this->assertNotFalse(file_put_contents($releaseFile, 'release', LOCK_EX));

            return $this->waitForResults($processes);
        } finally {
            if (! is_file($releaseFile)) {
                file_put_contents($releaseFile, 'release', LOCK_EX);
            }

            $this->stopProcesses($processes);
            $this->removeTemporaryDirectory($temporaryDirectory);
        }
    }

    /**
     * @param  array<int, array{status: int, body: array<string, mixed>, connection_id: int}>  $results
     */
    private function assertPermissionDeletionConflict(array $results, string $scenario): void
    {
        $this->assertCount(3, $results);
        [$deleteResult, $roleWriteResult, $directAssignmentResult] = $results;
        $resultDiagnostics = json_encode([
            'scenario' => $scenario,
            'delete' => $deleteResult,
            'role_write' => $roleWriteResult,
            'direct_assignment' => $directAssignmentResult,
        ], JSON_THROW_ON_ERROR);

        $this->assertSame(200, $deleteResult['status'], $resultDiagnostics);
        $this->assertTrue($deleteResult['body']['success'] ?? false, $resultDiagnostics);
        $this->assertSame('deleted', $deleteResult['body']['message'] ?? null, $resultDiagnostics);
        $this->assertSame(422, $roleWriteResult['status'], $resultDiagnostics);
        $this->assertFalse($roleWriteResult['body']['success'] ?? true, $resultDiagnostics);
        $this->assertSame(422, $roleWriteResult['body']['code'] ?? null, $resultDiagnostics);
        $this->assertSame(
            'One or more selected permissions no longer exist.',
            $roleWriteResult['body']['message'] ?? null,
            $resultDiagnostics,
        );
        $this->assertSame([$roleWriteResult['body']['message']], $roleWriteResult['body']['errors']['permission_ids'] ?? null, $resultDiagnostics);
        $this->assertSame(409, $directAssignmentResult['status'], $resultDiagnostics);
        $this->assertFalse($directAssignmentResult['body']['success'] ?? true, $resultDiagnostics);
        $this->assertSame('23000', $directAssignmentResult['body']['sql_state'] ?? null, $resultDiagnostics);
        $this->assertSame(1452, $directAssignmentResult['body']['driver_code'] ?? null, $resultDiagnostics);
    }

    private function resetDatabase(): void
    {
        $this->artisan('migrate:fresh', [
            '--force' => true,
            '--no-interaction' => true,
        ])->assertSuccessful();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * @param  array<int, int>  $targetIds
     * @param  array<int, array{method: string, uri: string, token: string, payload: array<string, mixed>}>  $requests
     * @return array<int, array{status: int, body: array<string, mixed>, connection_id: int}>
     */
    private function raceRequests(
        string $scenario,
        array $targetIds,
        array $requests,
        ?Role $role = null,
        ?User $revokeSuperAdmin = null,
    ): array {
        $connection = DB::connection();
        $temporaryDirectory = $this->createTemporaryDirectory($scenario);
        $processes = [];

        $connection->beginTransaction();

        try {
            $this->assertSame($this->sortedIntegers($targetIds), User::query()
                ->whereKey($targetIds)
                ->orderBy('id')
                ->pluck('id')
                ->map(fn (mixed $id): int => (int) $id)
                ->all());

            $lockedRole = Role::query()
                ->when(
                    $role instanceof Role,
                    fn ($query) => $query->whereKey($role->getKey()),
                    fn ($query) => $query->where('name', ReservedAdminRole::SUPER_ADMIN),
                )
                ->where('guard_name', 'admin')
                ->lockForUpdate()
                ->first(['id']);

            $this->assertInstanceOf(Role::class, $lockedRole);

            $parentConnectionId = $this->connectionId($connection);

            foreach ($requests as $index => $request) {
                $readyFile = $temporaryDirectory.'/worker-'.($index + 1).'.json';
                $process = $this->startRequestProcess($request, $readyFile);
                $processes[] = [
                    'process' => $process,
                    'ready_file' => $readyFile,
                ];
            }

            $workerConnectionIds = $this->waitForReadyWorkers($processes);
            $this->assertCount(count($requests) + 1, array_unique([$parentConnectionId, ...$workerConnectionIds]));
            $this->waitForLockWaits($connection, $workerConnectionIds, $processes);

            $revokeSuperAdmin?->removeRole(ReservedAdminRole::SUPER_ADMIN);
            $connection->commit();

            return $this->waitForResults($processes);
        } finally {
            if ($connection->transactionLevel() > 0) {
                $connection->rollBack();
            }

            $this->stopProcesses($processes);
            $this->removeTemporaryDirectory($temporaryDirectory);
        }
    }

    /**
     * @param  array<int, int>  $targetIds
     * @param  array<int, array{method: string, uri: string, token: string, payload: array<string, mixed>}>  $requests
     * @return array<int, array{status: int, body: array<string, mixed>, connection_id: int}>
     */
    private function raceMenuParentRequests(string $scenario, array $targetIds, array $requests): array
    {
        $connection = DB::connection();
        $temporaryDirectory = $this->createTemporaryDirectory($scenario);
        $processes = [];

        $connection->beginTransaction();

        try {
            $this->assertSame($this->sortedIntegers($targetIds), Menu::query()
                ->whereKey($targetIds)
                ->orderBy('id')
                ->pluck('id')
                ->map(fn (mixed $id): int => (int) $id)
                ->all());

            Menu::query()
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['id']);
            $parentConnectionId = $this->connectionId($connection);

            foreach ($requests as $index => $request) {
                $readyFile = $temporaryDirectory.'/worker-'.($index + 1).'.json';
                $process = $this->startRequestProcess($request, $readyFile);
                $processes[] = [
                    'process' => $process,
                    'ready_file' => $readyFile,
                ];
            }

            $workerConnectionIds = $this->waitForReadyWorkers($processes);
            $this->assertCount(3, array_unique([$parentConnectionId, ...$workerConnectionIds]));
            $this->waitForLockWaits($connection, $workerConnectionIds, $processes);
            $this->assertSame(
                2,
                count(array_filter(
                    $this->blockingConnectionIds($connection, 'menus', $workerConnectionIds),
                    static fn (int $blockingConnectionId): bool => $blockingConnectionId === $parentConnectionId,
                )),
            );

            $connection->commit();

            return $this->waitForResults($processes);
        } finally {
            if ($connection->transactionLevel() > 0) {
                $connection->rollBack();
            }

            $this->stopProcesses($processes);
            $this->removeTemporaryDirectory($temporaryDirectory);
        }
    }

    /**
     * @param  array{method: string, uri: string, token: string, payload: array<string, mixed>}  $request
     * @return array<int, array{status: int, body: array<string, mixed>, connection_id: int}>
     */
    private function raceMenuDeletionWithSeeder(string $scenario, Menu $menu, array $request): array
    {
        $connection = DB::connection();
        $temporaryDirectory = $this->createTemporaryDirectory($scenario);
        $processes = [];
        $connection->beginTransaction();

        try {
            $lockedMenu = Menu::query()->whereKey($menu->getKey())->lockForUpdate()->first(['id']);
            $this->assertInstanceOf(Menu::class, $lockedMenu);

            $requestReadyFile = $temporaryDirectory.'/request.json';
            $seederReadyFile = $temporaryDirectory.'/seeder.json';
            $processes = [
                ['process' => $this->startRequestProcess($request, $requestReadyFile), 'ready_file' => $requestReadyFile],
                ['process' => $this->startMenuSeederProcess($request, $seederReadyFile), 'ready_file' => $seederReadyFile],
            ];

            $workerConnectionIds = $this->waitForReadyWorkers($processes);
            $this->waitForLockWaits($connection, $workerConnectionIds, $processes);
            $connection->commit();

            return $this->waitForResults($processes);
        } finally {
            if ($connection->transactionLevel() > 0) {
                $connection->rollBack();
            }

            $this->stopProcesses($processes);
            $this->removeTemporaryDirectory($temporaryDirectory);
        }
    }

    /**
     * @param  array{method: string, uri: string, token: string, payload: array<string, mixed>}  $request
     * @param  array<string, string>  $environmentOverrides
     */
    private function startRequestProcess(array $request, string $readyFile, array $environmentOverrides = []): Process
    {
        $process = new Process(
            [PHP_BINARY, base_path('tests/Support/mysql-concurrency-request.php')],
            base_path(),
            [...$this->workerEnvironment($request, $readyFile), ...$environmentOverrides],
        );
        $process->setTimeout(self::PROCESS_TIMEOUT_SECONDS);
        $process->start();

        return $process;
    }

    /**
     * @param  array{method: string, uri: string, token: string, payload: array<string, mixed>}  $request
     */
    private function startMenuSeederProcess(array $request, string $readyFile): Process
    {
        $process = new Process(
            [PHP_BINARY, base_path('tests/Support/mysql-concurrency-menu-seeder.php')],
            base_path(),
            $this->workerEnvironment($request, $readyFile),
        );
        $process->setTimeout(self::PROCESS_TIMEOUT_SECONDS);
        $process->start();

        return $process;
    }

    private function startDirectPermissionAssignmentProcess(int $userId, int $permissionId, string $readyFile): Process
    {
        $process = new Process(
            [PHP_BINARY, base_path('tests/Support/mysql-concurrency-direct-permission.php')],
            base_path(),
            [
                ...$this->workerEnvironment($this->request('POST', '/', 'unused'), $readyFile),
                'MYSQL_CONCURRENCY_PERMISSION_ID' => (string) $permissionId,
                'MYSQL_CONCURRENCY_USER_ID' => (string) $userId,
            ],
        );
        $process->setTimeout(self::PROCESS_TIMEOUT_SECONDS);
        $process->start();

        return $process;
    }

    private function waitForBarrierFile(string $path, Process $process): void
    {
        $deadline = microtime(true) + self::SYNCHRONIZATION_TIMEOUT_SECONDS;

        do {
            if (is_file($path)) {
                return;
            }

            if (! $process->isRunning()) {
                $this->fail('MySQL concurrency worker exited before reaching the permission deletion barrier: '.$this->processDiagnostics($process));
            }
        } while ($this->pollUntil($deadline));

        $this->fail('Timed out waiting for the permission deletion barrier.');
    }

    /**
     * @param  array<int, array{process: Process, ready_file: string}>  $processes
     * @return array<int, int>
     */
    private function waitForReadyWorkers(array $processes): array
    {
        $deadline = microtime(true) + self::SYNCHRONIZATION_TIMEOUT_SECONDS;

        do {
            $connectionIds = [];

            foreach ($processes as $worker) {
                if (! is_file($worker['ready_file'])) {
                    if (! $worker['process']->isRunning()) {
                        $this->fail('MySQL concurrency worker exited before reaching the barrier: '.$this->processDiagnostics($worker['process']));
                    }

                    continue 2;
                }

                $ready = json_decode((string) file_get_contents($worker['ready_file']), true);

                if (! is_array($ready) || ! is_int($ready['connection_id'] ?? null)) {
                    continue 2;
                }

                $connectionIds[] = $ready['connection_id'];
            }

            return $connectionIds;
        } while ($this->pollUntil($deadline));

        $this->fail('Timed out waiting for MySQL concurrency workers to reach the request barrier.');
    }

    /**
     * @param  array<int, int>  $workerConnectionIds
     * @param  array<int, array{process: Process, ready_file: string}>  $processes
     */
    private function waitForLockWaits(Connection $connection, array $workerConnectionIds, array $processes): void
    {
        $deadline = microtime(true) + self::SYNCHRONIZATION_TIMEOUT_SECONDS;

        do {
            foreach ($processes as $worker) {
                if (! $worker['process']->isRunning()) {
                    $this->fail('MySQL concurrency worker exited before entering lock wait: '.$this->processDiagnostics($worker['process']));
                }
            }

            $waitingConnectionIds = $this->lockWaitingConnectionIds($connection, $workerConnectionIds);

            if ($waitingConnectionIds === $this->sortedIntegers($workerConnectionIds)) {
                foreach ($processes as $worker) {
                    $this->assertTrue($worker['process']->isRunning(), 'A worker completed before the lock holder released its transaction.');
                }

                return;
            }
        } while ($this->pollUntil($deadline));

        $processList = $connection->table('information_schema.processlist')
            ->whereIn('id', $workerConnectionIds)
            ->get(['id', 'command', 'time', 'state', 'info']);

        $this->fail('Workers did not enter MySQL lock wait before timeout: '.json_encode([
            'processlist' => $processList,
            'processes' => array_map(
                fn (array $worker): string => $this->processDiagnostics($worker['process']),
                $processes,
            ),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<int, int>  $workerConnectionIds
     * @return array<int, int>
     */
    private function lockWaitingConnectionIds(Connection $connection, array $workerConnectionIds): array
    {
        $rows = $connection->table('performance_schema.data_lock_waits as lock_wait')
            ->join('performance_schema.threads as requesting_thread', 'requesting_thread.thread_id', '=', 'lock_wait.requesting_thread_id')
            ->whereIn('requesting_thread.processlist_id', $workerConnectionIds)
            ->distinct()
            ->get(['requesting_thread.processlist_id as connection_id'])
            ->all();

        return $this->sortedIntegers(array_map(
            fn (object $row): int => (int) $row->connection_id,
            $rows,
        ));
    }

    /**
     * @param  array<int, int>  $workerConnectionIds
     */
    private function assertPermissionDeletionBlocksAssignments(Connection $connection, array $workerConnectionIds, int $deleteConnectionId): void
    {
        $edges = $this->blockingConnectionEdges($connection, 'permissions', $workerConnectionIds);
        $blockedConnections = [$deleteConnectionId];

        do {
            $previousCount = count($blockedConnections);

            foreach ($edges as $edge) {
                if (in_array($edge['blocking_connection_id'], $blockedConnections, true)
                    && ! in_array($edge['requesting_connection_id'], $blockedConnections, true)) {
                    $blockedConnections[] = $edge['requesting_connection_id'];
                }
            }
        } while (count($blockedConnections) !== $previousCount);

        foreach ($workerConnectionIds as $workerConnectionId) {
            $this->assertContains($workerConnectionId, $blockedConnections, json_encode($edges, JSON_THROW_ON_ERROR));
        }
    }

    /**
     * @param  array<int, int>  $workerConnectionIds
     * @return array<int, int>
     */
    private function blockingConnectionIds(Connection $connection, string $table, array $workerConnectionIds): array
    {
        return array_column($this->blockingConnectionEdges($connection, $table, $workerConnectionIds), 'blocking_connection_id');
    }

    /**
     * @param  array<int, int>  $workerConnectionIds
     * @return array<int, array{requesting_connection_id: int, blocking_connection_id: int}>
     */
    private function blockingConnectionEdges(Connection $connection, string $table, array $workerConnectionIds): array
    {
        $rows = $connection->select(
            <<<'SQL'
                select distinct
                    requesting_thread.processlist_id as requesting_connection_id,
                    blocking_thread.processlist_id as blocking_connection_id
                from performance_schema.data_lock_waits as lock_wait
                inner join performance_schema.data_locks as requesting_lock
                    on requesting_lock.engine_lock_id = lock_wait.requesting_engine_lock_id
                inner join performance_schema.threads as requesting_thread
                    on requesting_thread.thread_id = lock_wait.requesting_thread_id
                inner join performance_schema.threads as blocking_thread
                    on blocking_thread.thread_id = lock_wait.blocking_thread_id
                where requesting_lock.object_schema = ?
                    and requesting_lock.object_name = ?
                    and requesting_lock.index_name = 'PRIMARY'
                    and requesting_thread.processlist_id in (?, ?)
                order by requesting_connection_id
                SQL,
            [$this->databaseMetadata['database'], $table, ...$workerConnectionIds],
        );

        return array_map(
            fn (object $row): array => [
                'requesting_connection_id' => (int) $row->requesting_connection_id,
                'blocking_connection_id' => (int) $row->blocking_connection_id,
            ],
            $rows,
        );
    }

    /**
     * @param  array<int, array{process: Process, ready_file: string}>  $processes
     * @return array<int, array{status: int, body: array<string, mixed>, connection_id: int}>
     */
    private function waitForResults(array $processes): array
    {
        $results = [];

        foreach ($processes as $worker) {
            $process = $worker['process'];

            try {
                $process->wait();
            } catch (ProcessTimedOutException $exception) {
                $this->fail($exception->getMessage().' '.$this->processDiagnostics($process));
            }

            $this->assertSame(0, $process->getExitCode(), $this->processDiagnostics($process));
            $result = json_decode(trim($process->getOutput()), true);
            $this->assertIsArray($result, $this->processDiagnostics($process));
            $this->assertIsInt($result['status'] ?? null);
            $this->assertIsArray($result['body'] ?? null);
            $this->assertIsInt($result['connection_id'] ?? null);
            $results[] = $result;
        }

        return $results;
    }

    /**
     * @param  array<int, array{status: int, body: array<string, mixed>, connection_id: int}>  $results
     */
    private function assertSerializedOutcome(array $results, int $expectedStatus, string $expectedMessage): void
    {
        $statuses = array_column($results, 'status');
        sort($statuses);

        $this->assertSame([200, $expectedStatus], $statuses);

        $rejection = collect($results)->firstWhere('status', $expectedStatus);
        $this->assertIsArray($rejection);
        $this->assertFalse($rejection['body']['success'] ?? null);
        $this->assertSame($expectedStatus, $rejection['body']['code'] ?? null);
        $this->assertStringContainsString(
            $expectedMessage,
            strtolower(json_encode($rejection['body'], JSON_THROW_ON_ERROR)),
        );
    }

    /**
     * @return array<int, int>
     */
    private function activeSuperAdminIds(): array
    {
        return User::query()
            ->where('is_active', true)
            ->whereHas('roles', fn ($query) => $query
                ->where('name', ReservedAdminRole::SUPER_ADMIN)
                ->where('guard_name', 'admin')
            )
            ->orderBy('id')
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{method: string, uri: string, token: string, payload: array<string, mixed>}
     */
    private function request(string $method, string $uri, string $token, array $payload = []): array
    {
        return compact('method', 'uri', 'token', 'payload');
    }

    /**
     * @param  array{method: string, uri: string, token: string, payload: array<string, mixed>}  $request
     * @return array<string, string>
     */
    private function workerEnvironment(array $request, string $readyFile): array
    {
        $database = config('database.connections.mysql');

        if (! is_array($database)) {
            throw new RuntimeException('The mysql database connection is not configured.');
        }

        return [
            'APP_ENV' => 'testing',
            'APP_KEY' => (string) config('app.key'),
            'APP_URL' => 'http://localhost',
            'BCRYPT_ROUNDS' => '4',
            'CACHE_STORE' => 'array',
            'DB_CONNECTION' => 'mysql',
            'DB_DATABASE' => (string) $database['database'],
            'DB_HOST' => (string) $database['host'],
            'DB_PASSWORD' => (string) $database['password'],
            'DB_PORT' => (string) $database['port'],
            'DB_SOCKET' => (string) $database['unix_socket'],
            'DB_URL' => '',
            'DB_USERNAME' => (string) $database['username'],
            'JWT_SECRET' => (string) config('jwt.secret'),
            'LOG_CHANNEL' => 'stderr',
            'MAIL_MAILER' => 'array',
            'MYSQL_CONCURRENCY_DATABASE' => $this->databaseMetadata['database'],
            'MYSQL_CONCURRENCY_METHOD' => $request['method'],
            'MYSQL_CONCURRENCY_PAYLOAD' => json_encode($request['payload'], JSON_THROW_ON_ERROR),
            'MYSQL_CONCURRENCY_READY_FILE' => $readyFile,
            'MYSQL_CONCURRENCY_TOKEN' => $request['token'],
            'MYSQL_CONCURRENCY_URI' => $request['uri'],
            'QUEUE_CONNECTION' => 'sync',
            'SESSION_DRIVER' => 'array',
        ];
    }

    private function connectionId(Connection $connection): int
    {
        $row = $connection->selectOne('select connection_id() as connection_id');

        return (int) $row->connection_id;
    }

    private function tokenFor(User $user): string
    {
        $guard = Auth::guard('admin');
        $this->assertInstanceOf(JWTGuard::class, $guard);
        $token = $guard->login($user);
        $this->assertIsString($token);
        Auth::forgetGuards();

        return $token;
    }

    private function rounds(): int
    {
        $configuredRounds = $_SERVER['MYSQL_CONCURRENCY_ROUNDS']
            ?? $_ENV['MYSQL_CONCURRENCY_ROUNDS']
            ?? getenv('MYSQL_CONCURRENCY_ROUNDS')
            ?: 3;
        $rounds = filter_var($configuredRounds, FILTER_VALIDATE_INT);

        if (! is_int($rounds) || $rounds < 2 || $rounds > 10) {
            throw new RuntimeException('MYSQL_CONCURRENCY_ROUNDS must be an integer between 2 and 10.');
        }

        return $rounds;
    }

    private function reportEnvironment(): void
    {
        if (self::$environmentReported) {
            return;
        }

        fwrite(STDOUT, sprintf(
            "\nMySQL concurrency: server=%s (%s), database=%s, rounds=%d\n",
            $this->databaseMetadata['version'],
            $this->databaseMetadata['version_comment'],
            $this->databaseMetadata['database'],
            $this->rounds(),
        ));
        self::$environmentReported = true;
    }

    private function createTemporaryDirectory(string $scenario): string
    {
        $path = sys_get_temp_dir().'/admin9-mysql-concurrency-'.$scenario.'-'.bin2hex(random_bytes(6));

        if (! mkdir($path, 0700) && ! is_dir($path)) {
            throw new RuntimeException("Unable to create temporary directory [{$path}].");
        }

        return $path;
    }

    private function removeTemporaryDirectory(string $path): void
    {
        foreach (glob($path.'/*') ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        if (is_dir($path)) {
            rmdir($path);
        }
    }

    /**
     * @param  array<int, array{process: Process, ready_file: string}>  $processes
     */
    private function stopProcesses(array $processes): void
    {
        foreach ($processes as $worker) {
            if ($worker['process']->isRunning()) {
                $worker['process']->stop(1);
            }
        }
    }

    private function processDiagnostics(Process $process): string
    {
        return json_encode([
            'exit_code' => $process->getExitCode(),
            'stdout' => $process->getOutput(),
            'stderr' => $process->getErrorOutput(),
        ], JSON_THROW_ON_ERROR);
    }

    private function pollUntil(float $deadline): bool
    {
        if (microtime(true) >= $deadline) {
            return false;
        }

        usleep(10_000);

        return true;
    }

    /**
     * @param  array<int, int>  $values
     * @return array<int, int>
     */
    private function sortedIntegers(array $values): array
    {
        $values = array_map(fn (mixed $value): int => (int) $value, $values);
        sort($values);

        return $values;
    }
}
