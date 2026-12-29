<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreRoleRequest;
use App\Http\Requests\Admin\UpdateRoleRequest;
use App\Http\Resources\Admin\RoleResource;
use App\Http\Resources\Admin\RoleResourceCollection;
use App\Models\Permission;
use App\Support\Admin\ReservedAdminRole;
use App\Support\Admin\UniqueField;
use App\Support\Audit\AdminActivityRecorder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RoleController extends Controller
{
    public function __construct(private AdminActivityRecorder $activityRecorder) {}

    /**
     * Return the complete bounded admin role catalog for assignment UIs.
     */
    public function index(): RoleResourceCollection
    {
        return new RoleResourceCollection(
            Role::query()->where('guard_name', 'admin')->with('permissions')->orderBy('id')->get()
        );
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(StoreRoleRequest $request): RoleResource
    {
        return RoleResource::make($this->saveRole($request->validated()));
    }

    /**
     * Display the specified resource.
     */
    public function show(Role $role): RoleResource
    {
        $this->abortIfNotAdminGuard($role);

        return RoleResource::make($role->load('permissions'));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UpdateRoleRequest $request, Role $role): RoleResource
    {
        $this->abortIfNotAdminGuard($role);
        $this->abortIfReservedRole($role);

        return RoleResource::make($this->saveRole($request->validated(), $role));
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Role $role): JsonResponse
    {
        $this->abortIfNotAdminGuard($role);
        $this->abortIfReservedRole($role);

        DB::transaction(function () use ($role): void {
            $role = $this->lockRoleForUpdate($role);
            $attributes = ['name' => $role->name, 'guard_name' => $role->guard_name];
            $role->delete();
            $this->activityRecorder->record($role, 'deleted', ['old' => $attributes]);
            DB::afterCommit(fn () => app(PermissionRegistrar::class)->forgetCachedPermissions());
        }, 3);

        return $this->success(message: 'deleted');
    }

    /**
     * @param  array{name?: string, permission_ids?: list<int>}  $attributes
     */
    private function saveRole(array $attributes, ?Role $role = null): Role
    {
        return DB::transaction(function () use ($attributes, $role): Role {
            $permissions = null;
            if (isset($attributes['permission_ids'])) {
                $permissions = Permission::query()
                    ->admin()
                    ->whereKey($attributes['permission_ids'])
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                if ($permissions->count() !== count($attributes['permission_ids'])) {
                    throw ValidationException::withMessages([
                        'permission_ids' => ['One or more selected permissions no longer exist.'],
                    ]);
                }
            }

            $properties = [];
            if ($role === null) {
                $role = UniqueField::save(new Role(['name' => $attributes['name'], 'guard_name' => 'admin']), 'name', 'guard_name');
                $event = 'created';
            } else {
                $role = $this->lockRoleForUpdate($role)->load('permissions');
                $properties['old'] = $this->auditAttributes($role);
                if (isset($attributes['name'])) {
                    UniqueField::save($role->fill(['name' => $attributes['name']]), 'name', 'guard_name');
                }
                $event = 'updated';
            }

            if ($permissions !== null) {
                $role->syncPermissions($permissions);
            }

            $role->loadMissing('permissions');
            $properties['attributes'] = $this->auditAttributes($role);
            $this->activityRecorder->record($role, $event, $properties);
            DB::afterCommit(fn () => app(PermissionRegistrar::class)->forgetCachedPermissions());

            return $role;
        }, attempts: 3);
    }

    /**
     * @return array{name: string, guard_name: string, permissions: list<string>}
     */
    private function auditAttributes(Role $role): array
    {
        return [
            'name' => $role->name,
            'guard_name' => $role->guard_name,
            'permissions' => $role->permissions->pluck('name')->values()->all(),
        ];
    }

    private function lockRoleForUpdate(Role $role): Role
    {
        $role = Role::query()->whereKey($role->getKey())->lockForUpdate()->firstOrFail();
        $this->abortIfNotAdminGuard($role);
        $this->abortIfReservedRole($role);

        return $role;
    }

    private function abortIfNotAdminGuard(Role $role): void
    {
        abort_if($role->guard_name !== 'admin', 404, 'Role not found');
    }

    private function abortIfReservedRole(Role $role): void
    {
        abort_if(ReservedAdminRole::isReserved($role), 409, 'Reserved roles cannot be modified.');
    }
}
