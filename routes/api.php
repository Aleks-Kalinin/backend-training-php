<?php

use App\Http\Controllers\Api\V1\Admin\Rbac\GrantController;
use App\Http\Controllers\Api\V1\Admin\Rbac\PermissionController;
use App\Http\Controllers\Api\V1\Admin\Rbac\RoleController;
use App\Http\Controllers\Api\V1\Auth\RegisterController;
use App\Http\Controllers\Api\V1\PingController;
use Illuminate\Support\Facades\Route;

// Every route in this file is prefixed with /api/v1 (see bootstrap/app.php).

Route::get('/ping', PingController::class);

// Spec: specs-php/01-registration/spec.md
// The named limiters live in App\Providers\AppServiceProvider.
Route::prefix('auth')->group(function (): void {
    Route::post('/register', [RegisterController::class, 'store'])
        ->middleware('throttle:register');

    Route::post('/register/verify', [RegisterController::class, 'verify'])
        ->middleware('throttle:register-verify');

    Route::post('/register/resend', [RegisterController::class, 'resend'])
        ->middleware('throttle:register-resend');
});

// Spec: specs-php/02-rbac/spec.md section 3.2.
//
// Every route needs an authenticated session (`auth`) and CSRF protection for
// the state-changing verbs (`csrf`, attached here rather than to the whole API
// so the public registration endpoints above keep their contract).
//
// The action after the comma is checked against the permission's own action
// list, so a grant can hand out read-only policy access without the right to
// change anything.
Route::prefix('admin/rbac')
    ->middleware(['auth', 'csrf'])
    ->group(function (): void {
        $admin = config('rbac.administration_permission');

        Route::middleware("permission:$admin,read")->group(function (): void {
            Route::get('/roles', [RoleController::class, 'index']);
            Route::get('/permissions', [PermissionController::class, 'index']);
            Route::get('/grants', [GrantController::class, 'index']);
        });

        Route::middleware("permission:$admin,create")->group(function (): void {
            Route::post('/roles', [RoleController::class, 'store']);
            Route::post('/permissions', [PermissionController::class, 'store']);
            Route::post('/grants', [GrantController::class, 'store']);
        });

        Route::middleware("permission:$admin,update")->group(function (): void {
            Route::put('/roles/{role}', [RoleController::class, 'update']);
            Route::put('/permissions/{permission}', [PermissionController::class, 'update']);
            Route::put('/grants/{grant}', [GrantController::class, 'update']);
        });

        Route::middleware("permission:$admin,delete")->group(function (): void {
            Route::delete('/roles/{role}', [RoleController::class, 'destroy']);
            Route::delete('/permissions/{permission}', [PermissionController::class, 'destroy']);
            Route::delete('/grants/{grant}', [GrantController::class, 'destroy']);
        });
    })
    ->whereUuid(['role', 'permission', 'grant']);
