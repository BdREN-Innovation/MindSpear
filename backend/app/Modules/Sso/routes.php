<?php

use App\Modules\Sso\Http\Controllers\PlanUsageController;
use App\Modules\Sso\Http\Controllers\SsoController;
use Illuminate\Support\Facades\Route;

// Mounted at /api/v1/sso by SsoServiceProvider.

Route::name('sso.')->group(function () {
    Route::get('config', [SsoController::class, 'config'])->name('config');
    Route::post('login', [SsoController::class, 'login'])->middleware('throttle:sso')->name('login');
    Route::post('callback', [SsoController::class, 'callback'])->middleware('throttle:sso')->name('callback');
    // Not throttled: every notice comes from BDREN's server, and a dropped one would leave a sign-in open.
    Route::post('backchannel-logout', [SsoController::class, 'backchannelLogout'])->name('backchannel-logout');

    Route::middleware('auth:sanctum')->group(function () {
        Route::get('status', [SsoController::class, 'status'])->name('status');
        Route::post('link', [SsoController::class, 'link'])->middleware('throttle:sso')->name('link');
        Route::delete('link', [SsoController::class, 'unlink'])->name('unlink');
        Route::get('entitlements', [SsoController::class, 'entitlements'])->name('entitlements');

        // The BDREN plan's Mindspear limits; the AI server meters each generation here.
        Route::get('plan', [PlanUsageController::class, 'show'])->name('plan');
        Route::post('plan/generations', [PlanUsageController::class, 'start'])->name('plan.generations.start');
        Route::post('plan/generations/{token}', [PlanUsageController::class, 'done'])->whereUlid('token')->name('plan.generations.done');
        Route::delete('plan/generations/{token}', [PlanUsageController::class, 'cancel'])->whereUlid('token')->name('plan.generations.cancel');
    });
});
