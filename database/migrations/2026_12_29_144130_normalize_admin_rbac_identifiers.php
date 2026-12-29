<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    private const PERMISSION_NAMES = [
        'system.member.reset_password' => 'system.member.reset-password',
        'system.member.invalidate_sessions' => 'system.member.invalidate-sessions',
    ];

    private const MENU_CODES = [
        'SystemMember' => 'system.members',
        'SystemMember.create' => 'system.members.create',
        'SystemMember.update' => 'system.members.update',
        'SystemMember.status' => 'system.members.status',
        'SystemMember.reset_password' => 'system.members.reset-password',
        'SystemMember.invalidate_sessions' => 'system.members.invalidate-sessions',
        'system.file' => 'system.files',
        'system.file.create' => 'system.files.create',
        'system.file.update' => 'system.files.update',
        'system.file.delete' => 'system.files.delete',
        'system.configs' => 'system.settings',
        'system.configs.update' => 'system.settings.update',
    ];

    public function up(): void
    {
        $connection = DB::connection($this->getConnection());

        $connection->transaction(function () use ($connection): void {
            $permissions = [];
            foreach (self::PERMISSION_NAMES as $old => $new) {
                $matches = $connection->table('permissions')
                    ->where('guard_name', 'admin')
                    ->whereIn('name', [$old, $new])
                    ->lockForUpdate()
                    ->get(['id', 'name', 'guard_name', 'is_system']);

                if ($matches->isEmpty()) {
                    continue;
                }

                $permission = $matches->first();
                if ($matches->count() !== 1 || ! $permission->is_system || $permission->guard_name !== 'admin' || ! in_array($permission->name, [$old, $new], true)) {
                    throw new LogicException("Cannot rename admin permission [{$old}] to [{$new}]: conflicting permission identity.");
                }

                if ($permission->name === $old) {
                    $permissions[$permission->id] = $new;
                }
            }

            $menus = [];
            foreach (self::MENU_CODES as $old => $new) {
                $seedKey = "admin9.core.{$new}";
                $menu = $connection->table('menus')->where('seed_key', $seedKey)->lockForUpdate()->first(['id', 'seed_key', 'code']);
                if ($menu && $menu->seed_key !== $seedKey) {
                    throw new LogicException("Cannot establish the identity of seeded menu [{$seedKey}].");
                }

                if ($menu?->code !== $old) {
                    continue;
                }

                if ($connection->table('menus')->where('code', $new)->lockForUpdate()->exists()) {
                    throw new LogicException("Cannot rename seeded menu [{$seedKey}]: code [{$new}] is already in use.");
                }

                $menus[$menu->id] = $new;
            }

            foreach ($permissions as $id => $name) {
                $connection->table('permissions')->where('id', $id)->update(['name' => $name]);
            }

            foreach ($menus as $id => $code) {
                $connection->table('menus')->where('id', $id)->update(['code' => $code]);
            }

            $connection->afterCommit(fn () => app(PermissionRegistrar::class)->forgetCachedPermissions());
        });
    }

    /** Reversing a rename could take over an identifier reused after the upgrade. */
    public function down(): void {}
};
