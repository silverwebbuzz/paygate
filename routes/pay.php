<?php

use App\Http\Checkout\CheckoutController;
use App\Http\Checkout\WithdrawalLinkController;
use App\Http\Shared\Legal\LegalPageController;
use Illuminate\Support\Facades\Route;

/*
| Public payer pages — served on pay.paygate.local. The token in the URL is
| the only key (PaymentSession); each action is throttled per IP and page
| (named limiters in AppServiceProvider).
*/

Route::get('/', fn () => abort(404))->name('home');

// Published content pages (terms, privacy, help), linked from the payment page.
Route::get('legal/{slug}', [LegalPageController::class, 'show'])->name('legal.show');

Route::controller(CheckoutController::class)->prefix('p/{token}')->name('checkout.')->group(function () {
    Route::get('/', 'show')->middleware('throttle:checkout')->name('show');
    Route::post('method', 'method')->middleware('throttle:checkout-method')->name('method');
    Route::post('change-account', 'changeAccount')->middleware('throttle:checkout-method')->name('change-account');
    Route::post('proof', 'proof')->middleware('throttle:checkout-proof')->name('proof');
});

// Withdrawal links (offline partners): the customer enters where to be paid.
Route::controller(WithdrawalLinkController::class)->prefix('w/{token}')->name('withdraw.')->group(function () {
    Route::get('/', 'show')->middleware('throttle:checkout')->name('show');
    Route::post('/', 'submit')->middleware('throttle:checkout-proof')->name('submit');
});
