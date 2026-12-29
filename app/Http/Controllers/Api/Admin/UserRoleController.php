<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SyncUserRolesRequest;
use App\Http\Resources\Admin\UserResource;
use App\Models\User;
use App\Support\Admin\ReservedAdminRole;
use App\Support\Audit\AdminActivityRecorder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

class UserRoleController extends Controller
{
    public function __construct(private AdminActivityRecorder $activityRecorder) {}

    public function update(SyncUserRolesRequest $request, User $user): UserResource
    {
        $roleIds = $request->validated('role_ids');
        $actor = $request->user('admin');

        $user = DB::transaction(function () use ($actor, $roleIds, $user): User {
            $activeSuperAdminIds = ReservedAdminRole::activeSuperAdminIdsForUpdate();
            $user = ReservedAdminRole::lockUserForUpdate($user);
            $selectedRoles = Role::query()
                ->where('guard_name', 'admin')
                ->whereKey($roleIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($selectedRoles->count() !== count($roleIds)) {
                throw ValidationException::withMessages([
                    'role_ids' => ['One or more selected roles are unavailable.'],
                ]);
            }

            $roles = $selectedRoles->pluck('name')->all();
            $this->assertLastSuperAdminKeepsRole($user, $roles, $activeSuperAdminIds);

            if (! $actor instanceof User || ! $activeSuperAdminIds->contains($actor->getKey())) {
                if (ReservedAdminRole::userHasReservedRole($user)) {
                    throw ValidationException::withMessages([
                        'role_ids' => ['Only super-admin users may manage accounts with reserved admin roles.'],
                    ]);
                }

                if (array_intersect($roles, ReservedAdminRole::names()) !== []) {
                    throw ValidationException::withMessages([
                        'role_ids' => ['Only super-admin users may grant or remove reserved admin roles.'],
                    ]);
                }
            }

            $oldRoles = $user->roles()->pluck('name')->all();
            $user->syncRoles($selectedRoles);
            $user = $user->refresh()->load('roles');
            $this->activityRecorder->record($user, 'roles_synced', [
                'old' => ['roles' => $oldRoles],
                'attributes' => [
                    'roles' => $user->roles->pluck('name')->values()->all(),
                ],
            ]);

            return $user;
        }, attempts: 3);

        return UserResource::make($user);
    }

    /**
     * @param  array<int, string>  $roles
     * @param  Collection<int, int>  $activeSuperAdminIds
     */
    private function assertLastSuperAdminKeepsRole(User $user, array $roles, Collection $activeSuperAdminIds): void
    {
        if (in_array(ReservedAdminRole::SUPER_ADMIN, $roles, true)) {
            return;
        }

        if (ReservedAdminRole::isLastActiveSuperAdmin($user, $activeSuperAdminIds)) {
            throw ValidationException::withMessages([
                'role_ids' => ['The last active super-admin cannot lose the super-admin role.'],
            ]);
        }
    }
}
