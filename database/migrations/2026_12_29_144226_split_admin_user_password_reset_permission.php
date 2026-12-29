<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    private const RESET = 'system.user.reset-password';

    private const RESET_METADATA = [
        'display_name' => '用户重置密码',
        'group' => 'system.user',
        'description' => '重置后台用户密码',
        'sort' => 160,
    ];

    private const PAGE = 'admin9.core.system.users';

    private const BUTTON = 'admin9.core.system.users.reset-password';

    private const CODE = 'system.users.reset-password';

    public function up(): void
    {
        $connection = DB::connection($this->getConnection());

        $connection->transaction(function () use ($connection): void {
            $update = $this->permission($connection, 'system.user.update');
            $reset = $this->permission($connection, self::RESET);
            $page = $connection->table('menus')->where('seed_key', self::PAGE)->lockForUpdate()->first();
            $buttons = $connection->table('menus')->where('seed_key', self::BUTTON)->orWhere('code', self::CODE)
                ->lockForUpdate()->get();
            $deleted = $connection->table('menu_seed_tombstones')->whereIn('seed_key', [self::PAGE, self::BUTTON])
                ->lockForUpdate()->pluck('seed_key');
            if ($deleted->diff([self::PAGE, self::BUTTON])->isNotEmpty()) {
                throw new LogicException('Cannot establish the identity of a deleted users menu.');
            }

            $reservedRoles = $connection->table('roles')->where('guard_name', 'admin')
                ->whereIn('name', ['system-admin', 'super-admin'])->lockForUpdate()->get(['id', 'name', 'guard_name']);
            foreach ($reservedRoles as $role) {
                if ($role->guard_name !== 'admin' || ! in_array($role->name, ['system-admin', 'super-admin'], true)) {
                    throw new LogicException('Cannot establish the identity of a reserved admin role.');
                }
            }

            if (! $update) {
                if ($reset || $page || $buttons->isNotEmpty() || $deleted->isNotEmpty() || $reservedRoles->isNotEmpty()) {
                    throw new LogicException('Cannot split administrator password resets without the original system.user.update permission.');
                }

                return;
            }

            $connection->afterCommit(fn () => app(PermissionRegistrar::class)->forgetCachedPermissions());

            $pageDeleted = $deleted->containsStrict(self::PAGE);
            $buttonDeleted = $deleted->containsStrict(self::BUTTON);
            if (! $page && ! $pageDeleted) {
                throw new LogicException('The users page is missing without a deletion record.');
            }

            if ($page && ($pageDeleted || $page->type !== 'page' || $page->seed_key !== self::PAGE)) {
                throw new LogicException('Cannot establish the identity or type of the users page.');
            }

            if ($buttons->isNotEmpty()) {
                $button = $buttons->first();
                if ($buttons->count() !== 1 || ! $reset || $buttonDeleted || $button->seed_key !== self::BUTTON || $button->type !== 'button'
                    || ! $connection->table('menu_permission')->where('menu_id', $button->id)->where('permission_id', $reset->id)->exists()) {
                    throw new LogicException('Cannot establish ownership of the system.users.reset-password button.');
                }

                return;
            }

            if ($reset) {
                $systemRoleId = $reservedRoles->firstWhere('name', 'system-admin')?->id;
                if ((! $pageDeleted && ! $buttonDeleted) || ! $this->isSafeReplayWithoutButton($connection, $update, $reset, $systemRoleId)) {
                    throw new LogicException('Cannot establish ownership of the existing system.user.reset-password permission.');
                }

                return;
            }

            $systemRoleId = $this->reviewUpdateGrants($connection, $update->id);
            $resetId = $connection->table('permissions')->insertGetId([
                'name' => self::RESET,
                'guard_name' => 'admin',
                ...self::RESET_METADATA,
                'is_system' => true,
                'is_active' => (bool) $update->is_active,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if ($systemRoleId !== null && $update->is_active) {
                $connection->table('role_has_permissions')->insert(['role_id' => $systemRoleId, 'permission_id' => $resetId]);
            }

            if ($page && ! $buttonDeleted) {
                $buttonId = $connection->table('menus')->insertGetId([
                    'parent_id' => $page->id,
                    'seed_key' => self::BUTTON,
                    'code' => self::CODE,
                    'name' => '重置密码',
                    'type' => 'button',
                    'sort' => 50,
                    'is_visible' => false,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $connection->table('menu_permission')->insert(['menu_id' => $buttonId, 'permission_id' => $resetId]);
            }
        });
    }

    private function permission(Connection $connection, string $name): ?stdClass
    {
        $permission = $connection->table('permissions')->where('guard_name', 'admin')->where('name', $name)->lockForUpdate()->first();
        if ($permission && (! $permission->is_system || $permission->guard_name !== 'admin' || $permission->name !== $name)) {
            throw new LogicException("Conflicting identity for admin permission [{$name}].");
        }

        return $permission;
    }

    private function isSafeReplayWithoutButton(Connection $connection, stdClass $update, stdClass $reset, ?int $systemRoleId): bool
    {
        if (array_diff_assoc(self::RESET_METADATA, (array) $reset)
            || ($reset->is_active && ! $update->is_active)
            || $connection->table('model_has_permissions')->where('permission_id', $reset->id)->lockForUpdate()->exists()) {
            return false;
        }

        $roleIds = $connection->table('role_has_permissions')->where('permission_id', $reset->id)->lockForUpdate()->pluck('role_id');

        return $roleIds->isEmpty() || ($roleIds->all() === [$systemRoleId] && $update->is_active
            && $connection->table('role_has_permissions')->where('permission_id', $update->id)->where('role_id', $systemRoleId)->lockForUpdate()->exists());
    }

    private function reviewUpdateGrants(Connection $connection, int $permissionId): ?int
    {
        $roles = $connection->table('role_has_permissions')
            ->join('roles', 'roles.id', '=', 'role_has_permissions.role_id')
            ->where('role_has_permissions.permission_id', $permissionId)
            ->where('roles.guard_name', 'admin')
            ->orderBy('roles.id')
            ->lockForUpdate()
            ->get(['roles.id', 'roles.name', 'roles.guard_name'])
            ->whereStrict('guard_name', 'admin');
        $customRoleIds = $roles->whereNotIn('name', ['super-admin', 'system-admin'])->pluck('id');
        $userIds = $connection->table('model_has_permissions')
            ->where('permission_id', $permissionId)
            ->where('model_type', 'App\Models\User')
            ->orderBy('model_id')
            ->lockForUpdate()
            ->pluck('model_id');

        if ($customRoleIds->isNotEmpty() || $userIds->isNotEmpty()) {
            Log::warning('Review system.user.update grants excluded from system.user.reset-password.', [
                'role_ids' => $customRoleIds->all(),
                'direct_user_ids' => $userIds->all(),
            ]);
        }

        return $roles->firstWhere('name', 'system-admin')?->id;
    }

    /** Never remove credentials-related grants or restore broad update access on rollback. */
    public function down(): void {}
};
