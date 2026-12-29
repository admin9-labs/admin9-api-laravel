<?php

namespace Tests\Feature;

use App\Models\Menu;
use App\Models\SystemConfig;
use App\Models\User;
use App\Support\ApiRouting;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\Feature\Concerns\InteractsWithAdminRbac;
use Tests\TestCase;

class AdminCoreApiContractTest extends TestCase
{
    use InteractsWithAdminRbac;
    use LazilyRefreshDatabase;

    /**
     * @param  callable(self): void  $seedResource
     * @param  array<int, string>  $itemKeys
     */
    #[DataProvider('coreCatalogEndpoints')]
    public function test_core_catalog_indexes_keep_stable_resource_shapes(
        string $permissionName,
        string $path,
        callable $seedResource,
        array $itemKeys
    ): void {
        $seedResource($this);
        $token = $this->managerTokenFor([$permissionName]);

        $response = $this->getJson(ApiRouting::path($path), ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertHeader('X-Request-Id');

        $payload = $response->json();
        $this->assertSame($this->unpaginatedTopLevelKeys(), array_keys($payload));
        $this->assertArrayNotHasKey('meta', $payload);
        $this->assertArrayNotHasKey('links', $payload);

        $item = $response->json('data.0');
        $this->assertIsArray($item);
        $this->assertSame($itemKeys, array_keys($item));
        $this->assertNoLegacyPermissionRouteFields($item);
    }

    public function test_user_index_keeps_paginated_resource_shape(): void
    {
        $token = $this->managerTokenFor(['system.user.view']);
        User::factory()->count(3)->create();

        $response = $this->getJson(ApiRouting::path('/admin/users?page_size=2'), ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('meta.pagination', 'page')
            ->assertJsonPath('meta.page', 1)
            ->assertJsonPath('meta.page_size', 2)
            ->assertJsonPath('meta.has_more', true)
            ->assertJsonPath('meta.total', 4)
            ->assertHeader('X-Request-Id');

        $payload = $response->json();
        $this->assertSame(['success', 'code', 'message', 'data', 'meta', 'request_id'], array_keys($payload));

        $user = $response->json('data.0');
        $this->assertIsArray($user);
        $this->assertSame($this->userResourceKeys(), array_keys($user));
        $this->assertArrayNotHasKey('password', $user);
        $this->assertNoLegacyPermissionRouteFields($user);
    }

    public function test_menu_responses_return_flat_resources(): void
    {
        $permission = $this->createAdminPermission('system.contract.menu');
        $token = $this->managerTokenFor([
            'system.menu.create',
            'system.menu.view',
            'system.menu.update',
        ]);
        $directory = Menu::factory()->directory()->create(['code' => 'contract']);
        $buttonParent = Menu::factory()->create([
            'parent_id' => $directory->id,
            'code' => 'contract.actions',
        ]);

        $create = $this->postJson(ApiRouting::path('/admin/menus'), [
            'name' => 'Contract Menu',
            'code' => 'contract.menu',
            'parent_id' => $directory->id,
            'path' => '/contract/menu',
            'component' => 'contract/menu/index',
            'type' => Menu::TYPE_PAGE,
            'permission_ids' => [$permission->id],
        ], ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.type', Menu::TYPE_PAGE)
            ->assertJsonPath('data.permissions', [[
                'id' => $permission->id,
                'name' => $permission->name,
                'display_name' => $permission->display_name,
                'is_active' => true,
            ]]);

        $this->assertResourceShape($create, $this->menuResourceKeys());

        $menuId = $create->json('data.id');
        $this->assertIsInt($menuId);

        $show = $this->getJson(ApiRouting::path('/admin/menus/').$menuId, ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('success', true);
        $this->assertResourceShape($show, $this->menuResourceKeys());

        $update = $this->patchJson(ApiRouting::path('/admin/menus/').$menuId, [
            'type' => Menu::TYPE_BUTTON,
            'parent_id' => $buttonParent->id,
            'path' => null,
            'component' => null,
            'is_visible' => false,
        ], ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.type', Menu::TYPE_BUTTON)
            ->assertJsonPath('data.parent_id', $buttonParent->id)
            ->assertJsonPath('data.is_visible', false);
        $this->assertResourceShape($update, $this->menuResourceKeys());
    }

    public function test_permission_responses_return_flat_resources(): void
    {
        $token = $this->managerTokenFor([
            'system.permission.create',
            'system.permission.view',
            'system.permission.update',
        ]);

        $create = $this->postJson(ApiRouting::path('/admin/permissions'), [
            'name' => 'dynamic.contract.view',
            'display_name' => 'Contract View',
            'group' => 'dynamic.contract',
            'description' => 'View contract resources',
            'sort' => 70,
            'is_active' => true,
        ], ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.guard_name', 'admin')
            ->assertJsonPath('data.is_system', false);

        $this->assertResourceShape($create, $this->permissionResourceKeys());

        $permissionId = $create->json('data.id');
        $this->assertIsInt($permissionId);

        $show = $this->getJson(ApiRouting::path('/admin/permissions/').$permissionId, ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('success', true);
        $this->assertResourceShape($show, $this->permissionResourceKeys());

        $update = $this->patchJson(ApiRouting::path('/admin/permissions/').$permissionId, [
            'display_name' => 'Contract Read',
            'is_active' => false,
        ], ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.display_name', 'Contract Read')
            ->assertJsonPath('data.is_active', false);
        $this->assertResourceShape($update, $this->permissionResourceKeys());
    }

    public function test_role_responses_return_flat_resources_and_patch_can_clear_permissions(): void
    {
        $permission = $this->createAdminPermission('dynamic.contract.role');
        $token = $this->managerTokenFor([
            'system.role.create',
            'system.role.view',
            'system.role.update',
        ]);

        $create = $this->postJson(ApiRouting::path('/admin/roles'), [
            'name' => 'contract-role',
            'permission_ids' => [$permission->id],
        ], ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.guard_name', 'admin')
            ->assertJsonPath('data.permissions.0.name', $permission->name);

        $this->assertResourceShape($create, $this->roleResourceKeys());
        $this->assertPermissionCollectionShape($create->json('data.permissions'));

        $roleId = $create->json('data.id');
        $this->assertIsInt($roleId);

        $show = $this->getJson(ApiRouting::path('/admin/roles/').$roleId, ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('success', true);
        $this->assertResourceShape($show, $this->roleResourceKeys());

        $update = $this->patchJson(ApiRouting::path('/admin/roles/').$roleId, [
            'name' => 'renamed-contract-role',
        ], ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.name', 'renamed-contract-role')
            ->assertJsonPath('data.permissions.0.name', $permission->name);
        $this->assertResourceShape($update, $this->roleResourceKeys());

        $sync = $this->patchJson(ApiRouting::path('/admin/roles/').$roleId, [
            'permission_ids' => [],
        ], ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.name', 'renamed-contract-role')
            ->assertJsonPath('data.permissions', []);
        $this->assertResourceShape($sync, $this->roleResourceKeys());
        $this->assertDatabaseMissing('role_has_permissions', ['role_id' => $roleId]);
    }

    public function test_user_and_role_sync_responses_return_flat_resources(): void
    {
        $role = Role::findOrCreate('contract-user-role', 'admin');
        $token = $this->managerTokenFor([
            'system.user.create',
            'system.user.view',
            'system.user.update',
            'system.user.assign-role',
        ]);

        $create = $this->postJson(ApiRouting::path('/admin/users'), [
            'name' => 'Contract User',
            'email' => 'contract-user@example.com',
            'password' => 'password',
            'is_active' => true,
        ], ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.email', 'contract-user@example.com');

        $this->assertResourceShape($create, $this->userResourceKeys());
        $this->assertArrayNotHasKey('password', $create->json('data'));

        $userId = $create->json('data.id');
        $this->assertIsInt($userId);

        $show = $this->getJson(ApiRouting::path('/admin/users/').$userId, ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('success', true);
        $this->assertResourceShape($show, $this->userResourceKeys());

        $update = $this->patchJson(ApiRouting::path('/admin/users/').$userId, [
            'name' => 'Contract User Updated',
        ], ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.name', 'Contract User Updated');
        $this->assertResourceShape($update, $this->userResourceKeys());

        $sync = $this->putJson(ApiRouting::path('/admin/users/').$userId.'/roles', [
            'role_ids' => [$role->id],
        ], ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.roles.0.name', 'contract-user-role');
        $this->assertResourceShape($sync, $this->userResourceKeys());
    }

    #[DataProvider('partialUpdateResources')]
    public function test_partial_updates_reject_put_with_405_and_advertise_patch(string $resource): void
    {
        $response = $this->putJson(ApiRouting::path("/admin/{$resource}/1"))
            ->assertMethodNotAllowed()
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 405);

        $this->assertStringContainsString('PATCH', implode(', ', $response->headers->all('Allow')));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function partialUpdateResources(): array
    {
        return [
            'dictionary types' => ['dictionary-types'],
            'dictionary items' => ['dictionary-items'],
            'system configs' => ['system-configs'],
            'menus' => ['menus'],
            'roles' => ['roles'],
            'permissions' => ['permissions'],
            'users' => ['users'],
            'members' => ['members'],
            'files' => ['files'],
        ];
    }

    public function test_dictionary_type_responses_return_flat_resources(): void
    {
        $token = $this->managerTokenFor([
            'system.dictionary.create',
            'system.dictionary.view',
            'system.dictionary.update',
        ]);

        $create = $this->postJson(ApiRouting::path('/admin/dictionary-types'), [
            'name' => 'Contract Status',
            'code' => 'contract_status',
            'description' => 'Contract status values',
            'sort' => 10,
            'is_active' => true,
        ], ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.items_count', 0);

        $this->assertResourceShape($create, $this->dictionaryTypeResourceKeys());

        $typeId = $create->json('data.id');
        $this->assertIsInt($typeId);

        $show = $this->getJson(ApiRouting::path('/admin/dictionary-types/').$typeId, ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('success', true);
        $this->assertResourceShape($show, $this->dictionaryTypeResourceKeys());

        $update = $this->patchJson(ApiRouting::path('/admin/dictionary-types/').$typeId, [
            'name' => 'Contract Status Updated',
        ], ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.name', 'Contract Status Updated')
            ->assertJsonPath('data.code', 'contract_status');
        $this->assertResourceShape($update, $this->dictionaryTypeResourceKeys());
        $this->assertDatabaseHas('dictionary_types', [
            'id' => $typeId,
            'name' => 'Contract Status Updated',
            'code' => 'contract_status',
        ]);
    }

    public function test_dictionary_item_responses_return_flat_resources(): void
    {
        $token = $this->managerTokenFor([
            'system.dictionary.create',
            'system.dictionary.view',
            'system.dictionary.update',
        ]);
        $typeId = $this->postJson(ApiRouting::path('/admin/dictionary-types'), [
            'name' => 'Item Contract Type',
            'code' => 'item_contract_type',
        ], ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->json('data.id');
        $this->assertIsInt($typeId);

        $create = $this->postJson(ApiRouting::path('/admin/dictionary-items'), [
            'dictionary_type_id' => $typeId,
            'name' => 'Enabled',
            'code' => 'enabled',
            'value' => '1',
            'meta' => ['color' => 'green'],
            'sort' => 10,
            'is_active' => true,
        ], ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.type.id', $typeId);

        $this->assertResourceShape($create, $this->dictionaryItemResourceKeys());
        $this->assertSame($this->nestedDictionaryTypeResourceKeys(), array_keys($create->json('data.type')));

        $itemId = $create->json('data.id');
        $this->assertIsInt($itemId);

        $show = $this->getJson(ApiRouting::path('/admin/dictionary-items/').$itemId, ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('success', true);
        $this->assertResourceShape($show, $this->dictionaryItemResourceKeys());

        $update = $this->patchJson(ApiRouting::path('/admin/dictionary-items/').$itemId, [
            'name' => 'Enabled Updated',
        ], ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.name', 'Enabled Updated');
        $this->assertResourceShape($update, $this->dictionaryItemResourceKeys());
    }

    public function test_system_config_responses_return_flat_resources(): void
    {
        $token = $this->managerTokenFor([
            'system.config.create',
            'system.config.view',
            'system.config.update',
        ]);

        $create = $this->postJson(ApiRouting::path('/admin/system-configs'), [
            'name' => 'Contract Config',
            'key' => 'contract.config',
            'value' => '{"enabled":true}',
            'type' => SystemConfig::TYPE_JSON,
            'config_group' => 'contract',
            'description' => 'Contract config payload',
            'is_public' => true,
            'is_active' => true,
            'sort' => 10,
        ], ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.value.enabled', true);

        $this->assertResourceShape($create, $this->systemConfigResourceKeys());

        $configId = $create->json('data.id');
        $this->assertIsInt($configId);

        $show = $this->getJson(ApiRouting::path('/admin/system-configs/').$configId, ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('success', true);
        $this->assertResourceShape($show, $this->systemConfigResourceKeys());

        $update = $this->patchJson(ApiRouting::path('/admin/system-configs/').$configId, [
            'name' => 'Contract Config Updated',
        ], ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.name', 'Contract Config Updated');
        $this->assertResourceShape($update, $this->systemConfigResourceKeys());
    }

    /**
     * @return array<string, array{permissionName: string, path: string, seedResource: callable(self): void, itemKeys: array<int, string>}>
     */
    public static function coreCatalogEndpoints(): array
    {
        return [
            'menus catalog' => [
                'permissionName' => 'system.menu.view',
                'path' => '/admin/menus?page_size=1',
                'seedResource' => static function (self $test): void {
                    $permission = $test->createAdminPermission('system.contract.menu.view');

                    $menu = Menu::factory()->create([
                        'code' => 'contract.menu.catalog',
                    ]);
                    $menu->permissions()->sync([$permission->id]);
                },
                'itemKeys' => self::menuResourceKeys(),
            ],
            'permissions catalog' => [
                'permissionName' => 'system.permission.view',
                'path' => '/admin/permissions?page_size=1',
                'seedResource' => static function (self $test): void {
                    $test->createAdminPermission('dynamic.contract.catalog', [
                        'display_name' => 'Contract Catalog',
                        'group' => 'dynamic.contract',
                    ]);
                },
                'itemKeys' => self::permissionResourceKeys(),
            ],
            'roles catalog' => [
                'permissionName' => 'system.role.view',
                'path' => '/admin/roles?page_size=1',
                'seedResource' => static function (): void {
                    Role::findOrCreate('contract-catalog-role', 'admin');
                },
                'itemKeys' => self::roleResourceKeys(),
            ],
        ];
    }

    /**
     * @return array<int, string>
     */
    private static function menuResourceKeys(): array
    {
        return [
            'id',
            'parent_id',
            'name',
            'code',
            'path',
            'component',
            'icon',
            'type',
            'permissions',
            'sort',
            'is_visible',
            'is_active',
            'created_at',
            'updated_at',
        ];
    }

    /**
     * @return array<int, string>
     */
    private static function permissionResourceKeys(): array
    {
        return [
            'id',
            'name',
            'guard_name',
            'display_name',
            'group',
            'description',
            'sort',
            'is_system',
            'is_active',
            'created_at',
            'updated_at',
        ];
    }

    /**
     * @return array<int, string>
     */
    private static function roleResourceKeys(): array
    {
        return [
            'id',
            'name',
            'guard_name',
            'permissions',
            'created_at',
            'updated_at',
        ];
    }

    /**
     * @return array<int, string>
     */
    private static function userResourceKeys(): array
    {
        return [
            'id',
            'name',
            'email',
            'is_active',
            'last_login_at',
            'last_login_ip',
            'roles',
            'created_at',
            'updated_at',
        ];
    }

    /**
     * @return array<int, string>
     */
    private static function dictionaryTypeResourceKeys(): array
    {
        return [
            'id',
            'name',
            'code',
            'description',
            'sort',
            'is_active',
            'items_count',
            'items',
            'created_at',
            'updated_at',
        ];
    }

    /**
     * @return array<int, string>
     */
    private static function nestedDictionaryTypeResourceKeys(): array
    {
        return [
            'id',
            'name',
            'code',
            'description',
            'sort',
            'is_active',
            'created_at',
            'updated_at',
        ];
    }

    /**
     * @return array<int, string>
     */
    private static function dictionaryItemResourceKeys(): array
    {
        return [
            'id',
            'dictionary_type_id',
            'name',
            'code',
            'value',
            'description',
            'meta',
            'sort',
            'is_active',
            'type',
            'created_at',
            'updated_at',
        ];
    }

    /**
     * @return array<int, string>
     */
    private static function systemConfigResourceKeys(): array
    {
        return [
            'id',
            'name',
            'key',
            'value',
            'type',
            'config_group',
            'description',
            'is_public',
            'is_active',
            'sort',
            'created_at',
            'updated_at',
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $permissions
     */
    private function assertPermissionCollectionShape(array $permissions): void
    {
        foreach ($permissions as $permission) {
            $this->assertSame(self::permissionResourceKeys(), array_keys($permission));
            $this->assertNoLegacyPermissionRouteFields($permission);
        }
    }

    /**
     * @param  array<int|string, mixed>  $item
     */
    private function assertNoLegacyPermissionRouteFields(array $item): void
    {
        $this->assertArrayNotHasKey('routes', $item);
        $this->assertArrayNotHasKey('route_names', $item);
        $this->assertArrayNotHasKey('admin_permission_routes', $item);
    }

    /**
     * @param  array<int, string>  $resourceKeys
     */
    private function assertResourceShape(TestResponse $response, array $resourceKeys): void
    {
        $payload = $response->json();

        $this->assertSame($this->unpaginatedTopLevelKeys(), array_keys($payload));
        $this->assertSame($resourceKeys, array_keys($payload['data']));
        $this->assertNoLegacyPermissionRouteFields($payload['data']);
    }

    /**
     * @return array<int, string>
     */
    private function unpaginatedTopLevelKeys(): array
    {
        return ['success', 'code', 'message', 'data', 'request_id'];
    }
}
