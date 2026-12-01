<?php

use Illuminate\Support\Facades\Route;
use Sewaka\Core\Http\Controllers\AuthController;
use Sewaka\Core\Http\Controllers\MeController;
use Sewaka\Core\Http\Controllers\UserController;

/*
| Rute API Core (/api/v1). Dimuat CoreServiceProvider dengan grup middleware 'api'.
| Login & aktivasi tanpa token; sisanya auth:sanctum + sewaka.active.
| Rute per hotel memakai sewaka.hotel (header X-Hotel-Id) lalu sewaka.can:<izin>.
*/

Route::post('auth/login', [AuthController::class, 'login'])->name('core.auth.login');
Route::post('auth/mfa/verify', [AuthController::class, 'verifyMfa'])->name('core.auth.mfa.verify');
Route::post('invitations/{token}/accept', [AuthController::class, 'acceptInvitation'])
    ->where('token', '[A-Za-z0-9]{20,100}')->middleware('throttle:10,1')->name('core.invitations.accept');

Route::middleware(['auth:sanctum', 'sewaka.active'])->group(function () {
    Route::post('auth/logout', [AuthController::class, 'logout'])->name('core.auth.logout');

    Route::get('me', [MeController::class, 'show'])->name('core.me');
    Route::get('me/access', [MeController::class, 'access'])->name('core.me.access');
    Route::post('me/mfa', [MeController::class, 'beginMfa'])->name('core.me.mfa.begin');
    Route::post('me/mfa/confirm', [MeController::class, 'confirmMfa'])->name('core.me.mfa.confirm');
    Route::delete('me/mfa', [MeController::class, 'disableMfa'])->name('core.me.mfa.disable');
    Route::post('me/mfa/step-up', [MeController::class, 'stepUp'])->name('core.me.mfa.step_up');
    Route::get('me/tokens', [MeController::class, 'tokens'])->name('core.me.tokens');
    Route::delete('me/tokens/{id}', [MeController::class, 'revokeToken'])->whereNumber('id')->name('core.me.tokens.revoke');

    Route::middleware('sewaka.hotel')->group(function () {
        Route::get('users', [UserController::class, 'index'])->name('core.users.index');
        Route::post('users/invitations', [UserController::class, 'invite'])
            ->middleware(['sewaka.can:core.user.invite', 'sewaka.idempotent:required'])->name('core.users.invite');
        Route::post('users/{id}/invitations/resend', [UserController::class, 'resend'])
            ->middleware(['sewaka.can:core.user.invite', 'sewaka.idempotent'])->name('core.users.invite.resend');
        Route::post('users/{id}/status', [UserController::class, 'status'])
            ->middleware(['sewaka.can:core.user.status.change', 'sewaka.mfa', 'sewaka.idempotent:required'])->name('core.users.status');
        Route::post('users/{id}/mfa/reset', [UserController::class, 'resetMfa'])
            ->middleware(['sewaka.can:core.user.mfa.reset', 'sewaka.mfa', 'sewaka.idempotent:required'])->name('core.users.mfa.reset');
    });
});
