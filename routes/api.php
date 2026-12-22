<?php

use App\Http\Api\Extension\ExtensionController;
use App\Http\Api\Middleware\AuthenticateExtension;
use App\Http\Api\Middleware\AuthenticatePartner;
use App\Http\Api\Middleware\LogApiRequest;
use App\Http\Api\Middleware\StampEnvironment;
use App\Http\Api\V1\PayinController;
use App\Http\Api\V1\PayoutController;
use Illuminate\Support\Facades\Route;

/*
| Partner API — served on api.paygate.local, stateless, JSON only.
| Documentation for partners: the partner portal › API documentation
| (resources/js/pages/partner/api-docs.tsx); design: Architecture.md §10.
| Every answer says which server gave it (StampEnvironment: live / sandbox).
*/

Route::prefix('v1')->name('v1.')->middleware([LogApiRequest::class, StampEnvironment::class])->group(function () {
    Route::get('ping', fn () => response()->json([
        'status' => 'ok',
        'time' => now()->toIso8601String(),
    ]))->name('ping');

    Route::middleware(AuthenticatePartner::class)->group(function () {
        Route::post('payins', [PayinController::class, 'store'])->name('payins.store');
        Route::post('payins/status', [PayinController::class, 'status'])->name('payins.status');
        Route::get('payins', [PayinController::class, 'show'])->name('payins.lookup');
        Route::get('payins/{reference}', [PayinController::class, 'show'])->name('payins.show');

        Route::post('payouts', [PayoutController::class, 'store'])->name('payouts.store');
        Route::post('payouts/status', [PayoutController::class, 'status'])->name('payouts.status');
        Route::get('payouts', [PayoutController::class, 'show'])->name('payouts.lookup');
        Route::get('payouts/{reference}', [PayoutController::class, 'show'])->name('payouts.show');
        Route::get('balance', [PayoutController::class, 'balance'])->name('balance');
    });
});

// The statement Chrome extension (UX-82): a branch's token, not a partner key.
Route::prefix('extension/v1')->name('extension.')->middleware([StampEnvironment::class, AuthenticateExtension::class])->group(function () {
    Route::get('hello', [ExtensionController::class, 'hello'])->name('hello');
    Route::post('lines', [ExtensionController::class, 'lines'])->name('lines');
});
