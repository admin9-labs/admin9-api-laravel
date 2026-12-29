<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ListPaginatedRequest;
use App\Http\Requests\Admin\ResetUserPasswordRequest;
use App\Http\Requests\Admin\StoreUserRequest;
use App\Http\Requests\Admin\UpdateUserRequest;
use App\Http\Resources\Admin\UserResource;
use App\Http\Resources\Admin\UserResourceCollection;
use App\Models\User;
use App\Support\Admin\ReservedAdminRole;
use App\Support\Admin\UniqueField;
use App\Support\Audit\SecurityActivityRecorder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UserController extends Controller
{
    public function __construct(private SecurityActivityRecorder $activityRecorder) {}

    /**
     * Display a listing of the resource.
     */
    public function index(ListPaginatedRequest $request): UserResourceCollection
    {
        return new UserResourceCollection(
            User::query()
                ->with('roles')
                ->orderByDesc('id')
                ->paginate(...$request->pagination())
        );
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(StoreUserRequest $request): UserResource
    {
        $user = DB::transaction(fn (): User => UniqueField::save(new User($request->validated()), 'email'));

        return UserResource::make($user->load('roles'));
    }

    /**
     * Display the specified resource.
     */
    public function show(User $user): UserResource
    {
        return UserResource::make($user->load('roles'));
    }

    /**
     * Update an administrator profile.
     *
     * Use the separate password reset operation. Supplying password here returns 422.
     */
    public function update(UpdateUserRequest $request, User $user): UserResource
    {
        $validated = $request->validated();

        $user = DB::transaction(function () use ($request, $user, $validated): User {
            $activeSuperAdminIds = ReservedAdminRole::activeSuperAdminIdsForUpdate();
            $user = ReservedAdminRole::lockUserForUpdate($user);

            if (array_key_exists('is_active', $validated) && ! (bool) $validated['is_active']) {
                $this->assertUserCanBeDisabled($request, $user, $activeSuperAdminIds);
            }

            $this->assertReservedRoleHolderCanBeManaged($request, $user, $activeSuperAdminIds);
            $user->fill($validated);

            $authenticationMustBeInvalidated = $user->isDirty('email')
                || ($user->isDirty('is_active') && ! $user->is_active);

            if ($authenticationMustBeInvalidated) {
                $user->forceFill([
                    'auth_version' => $user->auth_version + 1,
                ]);
            }

            UniqueField::save($user, 'email');

            return $user;
        }, attempts: 3);

        return UserResource::make($user->refresh()->load('roles'));
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Request $request, User $user): JsonResponse
    {
        DB::transaction(function () use ($request, $user): void {
            $activeSuperAdminIds = ReservedAdminRole::activeSuperAdminIdsForUpdate();
            $user = ReservedAdminRole::lockUserForUpdate($user);

            $this->assertUserCanBeDeleted($request, $user, $activeSuperAdminIds);
            $user->delete();
        }, attempts: 3);

        return $this->success(message: 'deleted');
    }

    public function resetPassword(ResetUserPasswordRequest $request, User $user): JsonResponse
    {
        /** @var User|null $actor */
        $actor = $request->user('admin');
        $password = $request->validated('password');

        DB::transaction(function () use ($actor, $password, $request, $user): void {
            $activeSuperAdminIds = ReservedAdminRole::activeSuperAdminIdsForUpdate();
            $user = ReservedAdminRole::lockUserForUpdate($user);

            if ($this->isCurrentAdmin($request, $user)) {
                throw ValidationException::withMessages([
                    'user' => ['Use the current-password change endpoint for your own account.'],
                ]);
            }

            $this->assertReservedRoleHolderCanBeManaged($request, $user, $activeSuperAdminIds);

            $user->forceFill([
                'password' => $password,
                'auth_version' => $user->auth_version + 1,
            ])->save();

            if ($actor instanceof User) {
                $this->activityRecorder->record($user, $actor, 'admin', 'password_reset');
            }
        }, attempts: 3);

        return $this->success(message: 'password reset');
    }

    /**
     * @param  Collection<int, int>  $activeSuperAdminIds
     */
    private function assertUserCanBeDisabled(UpdateUserRequest $request, User $user, Collection $activeSuperAdminIds): void
    {
        if ($this->isCurrentAdmin($request, $user)) {
            throw ValidationException::withMessages([
                'is_active' => ['You cannot disable your own admin account.'],
            ]);
        }

        abort_if(ReservedAdminRole::isLastActiveSuperAdmin($user, $activeSuperAdminIds), 409, 'The last active super-admin cannot be disabled.');
    }

    /**
     * @param  Collection<int, int>  $activeSuperAdminIds
     */
    private function assertUserCanBeDeleted(Request $request, User $user, Collection $activeSuperAdminIds): void
    {
        if ($this->isCurrentAdmin($request, $user)) {
            throw ValidationException::withMessages([
                'user' => ['You cannot delete your own admin account.'],
            ]);
        }

        abort_if(ReservedAdminRole::isLastActiveSuperAdmin($user, $activeSuperAdminIds), 409, 'The last active super-admin cannot be deleted.');

        $this->assertReservedRoleHolderCanBeManaged($request, $user, $activeSuperAdminIds);
    }

    private function isCurrentAdmin(Request $request, User $user): bool
    {
        return $request->user('admin') instanceof User
            && $request->user('admin')->is($user);
    }

    /**
     * @param  Collection<int, int>  $activeSuperAdminIds
     */
    private function assertReservedRoleHolderCanBeManaged(Request $request, User $user, Collection $activeSuperAdminIds): void
    {
        $actor = $request->user('admin');

        if ((! $actor instanceof User || ! $activeSuperAdminIds->contains($actor->getKey()))
            && ReservedAdminRole::userHasReservedRole($user)) {
            throw ValidationException::withMessages([
                'user' => ['Only super-admin users may manage accounts with reserved admin roles.'],
            ]);
        }
    }
}
