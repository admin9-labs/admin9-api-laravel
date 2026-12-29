<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StorePermissionRequest;
use App\Http\Requests\Admin\UpdatePermissionRequest;
use App\Http\Resources\Admin\PermissionResource;
use App\Http\Resources\Admin\PermissionResourceCollection;
use App\Models\Permission;
use App\Support\Admin\UniqueField;
use App\Support\Audit\AdminActivityRecorder;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;

class PermissionController extends Controller
{
    private const ADMIN_GUARD = 'admin';

    private const MENU_REFERENCE_CONFLICT = 'Permissions used by menus cannot be deleted. Detach the menus first.';

    public function __construct(private AdminActivityRecorder $activityRecorder) {}

    /**
     * Return the complete bounded RBAC permission catalog for configuration UIs.
     */
    public function index(): PermissionResourceCollection
    {
        $permissions = Permission::query()
            ->where('guard_name', self::ADMIN_GUARD)
            ->orderBy('group')
            ->orderBy('sort')
            ->orderBy('name')
            ->get();

        return new PermissionResourceCollection($permissions);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(StorePermissionRequest $request): PermissionResource
    {
        $validated = $request->validated();

        $permission = DB::transaction(function () use ($validated): Permission {
            $permission = UniqueField::save(new Permission($this->permissionAttributes($validated, creating: true)), 'name', 'guard_name');

            $this->activityRecorder->record($permission, 'created', [
                'attributes' => $this->auditableAttributes($permission),
            ]);

            app(PermissionRegistrar::class)->forgetCachedPermissions();
            DB::afterCommit(fn () => app(PermissionRegistrar::class)->forgetCachedPermissions());

            return $permission;
        });

        return PermissionResource::make($permission->refresh());
    }

    /**
     * Display the specified resource.
     */
    public function show(Permission $permission): PermissionResource
    {
        $this->abortIfNotAdminGuard($permission);

        return PermissionResource::make($permission);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UpdatePermissionRequest $request, Permission $permission): PermissionResource
    {
        $this->abortIfNotAdminGuard($permission);
        $validated = $request->validated();

        DB::transaction(function () use ($validated, $permission): void {
            $permission = Permission::query()->whereKey($permission->getKey())->lockForUpdate()->firstOrFail();
            $this->abortIfNotAdminGuard($permission);
            $old = $this->auditableAttributes($permission);
            $attributes = $this->permissionAttributes($validated, creating: false);

            if ($this->isSystemPermission($permission) && isset($attributes['name']) && $attributes['name'] !== $permission->name) {
                throw ValidationException::withMessages([
                    'name' => ['System permissions cannot be renamed.'],
                ]);
            }

            if ($attributes !== []) {
                UniqueField::save($permission->fill($attributes), 'name', 'guard_name');
            }

            $this->activityRecorder->record($permission, 'updated', [
                'attributes' => $this->auditableAttributes($permission->refresh()),
                'old' => $old,
            ]);

            app(PermissionRegistrar::class)->forgetCachedPermissions();
            DB::afterCommit(fn () => app(PermissionRegistrar::class)->forgetCachedPermissions());
        });

        return PermissionResource::make($permission->refresh());
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Permission $permission): JsonResponse
    {
        $this->abortIfNotAdminGuard($permission);

        try {
            DB::transaction(function () use ($permission): void {
                $lockedPermission = Permission::query()
                    ->whereKey($permission->getKey())
                    ->lockForUpdate()
                    ->first();

                abort_if($lockedPermission === null, 404, 'Permission not found');
                $this->abortIfNotAdminGuard($lockedPermission);

                abort_if($this->isSystemPermission($lockedPermission), 409, 'System permissions cannot be deleted.');
                abort_if($lockedPermission->menus()->exists(), 409, self::MENU_REFERENCE_CONFLICT);
                abort_if($lockedPermission->roles()->exists() || $lockedPermission->users()->exists(), 409, 'Assigned permissions cannot be deleted.');

                $old = $this->auditableAttributes($lockedPermission);
                $lockedPermission->delete();
                $this->activityRecorder->record($lockedPermission, 'deleted', ['old' => $old]);
                app(PermissionRegistrar::class)->forgetCachedPermissions();
                DB::afterCommit(fn () => app(PermissionRegistrar::class)->forgetCachedPermissions());
            });
        } catch (QueryException $exception) {
            abort_if($permission->menus()->exists(), 409, self::MENU_REFERENCE_CONFLICT);

            throw $exception;
        }

        return $this->success(message: 'deleted');
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function permissionAttributes(array $validated, bool $creating): array
    {
        $attributes = Arr::only($validated, [
            'name',
            'display_name',
            'group',
            'description',
            'sort',
            'is_active',
        ]);

        $attributes['guard_name'] = self::ADMIN_GUARD;

        if ($creating) {
            $attributes['is_system'] = false;
        }

        return $attributes;
    }

    private function isSystemPermission(Permission $permission): bool
    {
        return (bool) $permission->getAttribute('is_system');
    }

    /**
     * @return array<string, mixed>
     */
    private function auditableAttributes(Permission $permission): array
    {
        return Arr::only($permission->getAttributes(), [
            'name',
            'guard_name',
            'display_name',
            'group',
            'description',
            'sort',
            'is_system',
            'is_active',
        ]);
    }

    private function abortIfNotAdminGuard(Permission $permission): void
    {
        abort_if($permission->guard_name !== self::ADMIN_GUARD, 404, 'Permission not found');
    }
}
