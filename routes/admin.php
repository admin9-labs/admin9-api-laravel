<?php

use App\Http\Controllers\Api\Admin\ActivityLogController;
use App\Http\Controllers\Api\Admin\AuthController;
use App\Http\Controllers\Api\Admin\DictionaryItemController;
use App\Http\Controllers\Api\Admin\DictionaryTypeController;
use App\Http\Controllers\Api\Admin\FileController;
use App\Http\Controllers\Api\Admin\FileDirectoryController;
use App\Http\Controllers\Api\Admin\LoginLogController;
use App\Http\Controllers\Api\Admin\MemberController;
use App\Http\Controllers\Api\Admin\MenuController;
use App\Http\Controllers\Api\Admin\PermissionController;
use App\Http\Controllers\Api\Admin\RoleController;
use App\Http\Controllers\Api\Admin\SystemConfigController;
use App\Http\Controllers\Api\Admin\SystemSettingsController;
use App\Http\Controllers\Api\Admin\UserController;
use App\Http\Controllers\Api\Admin\UserRoleController;
use Illuminate\Support\Facades\Route;

$adminPermission = static fn (string $permission): string => "permission:{$permission},admin";

Route::name('admin.')->group(function () use ($adminPermission): void {
    Route::post('/auth/login', [AuthController::class, 'login'])
        ->middleware('throttle:admin-login')
        ->name('auth.login');
    Route::post('/auth/refresh', [AuthController::class, 'refresh'])->name('auth.refresh');

    Route::middleware(['auth:admin', 'jwt.version:admin', 'account.active:admin'])->group(function () use ($adminPermission): void {
        Route::get('/auth/me', [AuthController::class, 'me'])->name('auth.me');
        Route::put('/auth/password', [AuthController::class, 'changePassword'])->name('auth.password.update');
        Route::post('/auth/logout', [AuthController::class, 'logout'])->name('auth.logout');

        Route::get('/menus/tree', [MenuController::class, 'tree'])->name('menus.tree');
        Route::apiResource('menus', MenuController::class)
            ->except('update')
            ->middlewareFor(['index', 'show'], $adminPermission('system.menu.view'))
            ->middlewareFor('store', $adminPermission('system.menu.create'))
            ->middlewareFor('destroy', $adminPermission('system.menu.delete'));
        Route::patch('/menus/{menu}', [MenuController::class, 'update'])
            ->middleware($adminPermission('system.menu.update'))
            ->name('menus.update');

        Route::apiResource('roles', RoleController::class)
            ->except('update')
            ->middlewareFor(['index', 'show'], $adminPermission('system.role.view'))
            ->middlewareFor('store', $adminPermission('system.role.create'))
            ->middlewareFor('destroy', $adminPermission('system.role.delete'));
        Route::patch('/roles/{role}', [RoleController::class, 'update'])
            ->middleware($adminPermission('system.role.update'))
            ->name('roles.update');
        Route::put('/roles/{role}/permissions', [RoleController::class, 'syncPermissions'])
            ->middleware($adminPermission('system.role.update'))
            ->name('roles.permissions.update');

        Route::apiResource('permissions', PermissionController::class)
            ->except('update')
            ->middlewareFor(['index', 'show'], $adminPermission('system.permission.view'))
            ->middlewareFor('store', $adminPermission('system.permission.create'))
            ->middlewareFor('destroy', $adminPermission('system.permission.delete'));
        Route::patch('/permissions/{permission}', [PermissionController::class, 'update'])
            ->middleware($adminPermission('system.permission.update'))
            ->name('permissions.update');

        Route::apiResource('users', UserController::class)
            ->except('update')
            ->middlewareFor(['index', 'show'], $adminPermission('system.user.view'))
            ->middlewareFor('store', $adminPermission('system.user.create'))
            ->middlewareFor('destroy', $adminPermission('system.user.delete'));
        Route::patch('/users/{user}', [UserController::class, 'update'])
            ->middleware($adminPermission('system.user.update'))
            ->name('users.update');
        Route::put('/users/{user}/roles', [UserRoleController::class, 'update'])
            ->middleware($adminPermission('system.user.assign-role'))
            ->name('users.roles.update');
        Route::put('/users/{user}/password', [UserController::class, 'resetPassword'])
            ->middleware($adminPermission('system.user.reset-password'))
            ->name('users.password.update');

        Route::apiResource('members', MemberController::class)
            ->only(['index', 'store', 'show'])
            ->middlewareFor(['index', 'show'], $adminPermission('system.member.view'))
            ->middlewareFor('store', $adminPermission('system.member.create'));
        Route::patch('/members/{member}', [MemberController::class, 'update'])
            ->middleware($adminPermission('system.member.update'))
            ->name('members.update');
        Route::put('/members/{member}/status', [MemberController::class, 'updateStatus'])
            ->middleware($adminPermission('system.member.status'))
            ->name('members.update-status');
        Route::put('/members/{member}/password', [MemberController::class, 'resetPassword'])
            ->middleware($adminPermission('system.member.reset-password'))
            ->name('members.reset-password');
        Route::post('/members/{member}/invalidate-sessions', [MemberController::class, 'invalidateSessions'])
            ->middleware($adminPermission('system.member.invalidate-sessions'))
            ->name('members.invalidate-sessions');

        Route::put('/files/by-url', [FileController::class, 'updateByUrl'])
            ->middleware($adminPermission('system.file.update'))->name('files.by-url.update');
        Route::delete('/files/by-url', [FileController::class, 'destroyByUrl'])
            ->middleware($adminPermission('system.file.delete'))->name('files.by-url.destroy');
        Route::apiResource('file-directories', FileDirectoryController::class)
            ->only(['index', 'store', 'destroy'])
            ->middlewareFor('index', $adminPermission('system.file.view'))
            ->middlewareFor('store', $adminPermission('system.file.create'))
            ->middlewareFor('destroy', $adminPermission('system.file.delete'))
            ->parameters(['file-directories' => 'fileDirectory']);
        Route::apiResource('files', FileController::class)
            ->only(['index', 'store', 'destroy'])
            ->middlewareFor('index', $adminPermission('system.file.view'))
            ->middlewareFor('store', [
                $adminPermission('system.file.create'),
                'throttle:admin-file-upload',
            ])
            ->middlewareFor('destroy', $adminPermission('system.file.delete'))
            ->parameters(['files' => 'file']);
        Route::patch('/files/{file}', [FileController::class, 'update'])
            ->middleware($adminPermission('system.file.update'))
            ->name('files.update');

        Route::apiResource('dictionary-types', DictionaryTypeController::class)
            ->except('update')
            ->middlewareFor(['index', 'show'], $adminPermission('system.dictionary.view'))
            ->middlewareFor('store', $adminPermission('system.dictionary.create'))
            ->middlewareFor('destroy', $adminPermission('system.dictionary.delete'))
            ->parameters(['dictionary-types' => 'dictionary_type']);
        Route::patch('/dictionary-types/{dictionary_type}', [DictionaryTypeController::class, 'update'])
            ->middleware($adminPermission('system.dictionary.update'))
            ->name('dictionary-types.update');

        Route::apiResource('dictionary-items', DictionaryItemController::class)
            ->except('update')
            ->middlewareFor(['index', 'show'], $adminPermission('system.dictionary.view'))
            ->middlewareFor('store', $adminPermission('system.dictionary.create'))
            ->middlewareFor('destroy', $adminPermission('system.dictionary.delete'))
            ->parameters(['dictionary-items' => 'dictionary_item']);
        Route::patch('/dictionary-items/{dictionary_item}', [DictionaryItemController::class, 'update'])
            ->middleware($adminPermission('system.dictionary.update'))
            ->name('dictionary-items.update');

        Route::apiResource('system-configs', SystemConfigController::class)
            ->except('update')
            ->middlewareFor(['index', 'show'], $adminPermission('system.config.view'))
            ->middlewareFor('store', $adminPermission('system.config.create'))
            ->middlewareFor('destroy', $adminPermission('system.config.delete'))
            ->parameters(['system-configs' => 'system_config']);
        Route::patch('/system-configs/{system_config}', [SystemConfigController::class, 'update'])
            ->middleware($adminPermission('system.config.update'))
            ->name('system-configs.update');

        Route::get('/system-settings', [SystemSettingsController::class, 'show'])
            ->middleware($adminPermission('system.config.view'))
            ->name('system-settings.show');
        Route::put('/system-settings/basic', [SystemSettingsController::class, 'updateBasic'])
            ->middleware($adminPermission('system.config.update'))
            ->name('system-settings.basic.update');
        Route::put('/system-settings/branding', [SystemSettingsController::class, 'updateBranding'])
            ->middleware($adminPermission('system.config.update'))
            ->name('system-settings.branding.update');

        Route::get('/activity-logs', [ActivityLogController::class, 'index'])
            ->middleware($adminPermission('system.activity-log.view'))
            ->name('activity-logs.index');
        Route::get('/login-logs', [LoginLogController::class, 'index'])
            ->middleware($adminPermission('system.login-log.view'))
            ->name('login-logs.index');
    });
});
