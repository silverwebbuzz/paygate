<?php

use App\Http\Partner\Accounts\AccountController;
use App\Http\Partner\Balance\BalanceController;
use App\Http\Partner\Developers\ApiLogController;
use App\Http\Partner\Developers\DeveloperController;
use App\Http\Partner\PaymentLinks\PaymentLinkController;
use App\Http\Partner\Profile\BusinessProfileController;
use App\Http\Shared\Accounts\AccountLogController;
use App\Http\Shared\Dashboard\DashboardController;
use App\Http\Shared\Reports\ReportController;
use App\Http\Shared\Settlements\SettlementController;
use App\Http\Shared\Settlements\SettlementDashboardController;
use App\Http\Shared\Transactions\PayoutReturnController;
use App\Http\Shared\Transactions\TransactionController;
use App\Http\Shared\Users\UserController;
use Illuminate\Support\Facades\Route;

/*
| Partner portal — /partner/*, only for partner users (see routes/web.php).
*/

Route::get('/', [DashboardController::class, 'show'])->name('dashboard');

// Reports: preview and CSV / Excel exports prepared in the background.
Route::get('reports', [ReportController::class, 'index'])->name('reports.index');
Route::get('reports/{report}', [ReportController::class, 'show'])->where('report', '[a-z_]+')->name('reports.show');
Route::post('reports/export', [ReportController::class, 'export'])->middleware('throttle:20,1')->name('reports.export');

Route::get('profile', [BusinessProfileController::class, 'show'])->name('profile');

// The partner's pay-ins (status, timeline, webhooks + resend).
Route::get('payins', [TransactionController::class, 'index'])->name('payins.index');
// Download (Excel / CSV) of the list as filtered on the screen.
Route::get('payins/export', [TransactionController::class, 'export'])->middleware('throttle:20,1')->name('payins.export');
// Approved chargebacks on the partner's deposits (a Section rollout item).
Route::get('chargebacks', [TransactionController::class, 'index'])->defaults('group', 'chargeback')->name('chargebacks.index');
Route::get('payouts', [TransactionController::class, 'index'])->defaults('direction', 'payout')->name('payouts.index');
Route::get('payouts/export', [TransactionController::class, 'export'])->defaults('direction', 'payout')->middleware('throttle:20,1')->name('payouts.export');
// The customer says a paid payout never arrived: the branch checks and confirms.
// Under payout-returns/ so Section rollout opens and closes them as one item.
Route::get('payout-returns', [TransactionController::class, 'index'])->defaults('direction', 'payout')->defaults('group', 'return')->name('payout-returns.index');
Route::post('payout-returns/payouts/{transaction}', [PayoutReturnController::class, 'store'])->name('payouts.return');
// Payment Links (offline partners only): deposit and withdrawal links.
Route::controller(PaymentLinkController::class)->prefix('payment-links')->name('payment-links.')->group(function () {
    Route::get('/', 'index')->name('index');
    Route::post('/', 'store')->middleware('throttle:30,1')->name('store');
    Route::post('{link}/cancel', 'cancel')->name('cancel');
});
Route::get('balance', [BalanceController::class, 'show'])->name('balance');
Route::get('accounts', [AccountController::class, 'index'])->name('accounts.index');
// Short log of those accounts: active / inactive and bank / UPI changes (client request 2026-11-19).
Route::controller(AccountLogController::class)->prefix('accounts/logs')->name('accounts.logs.')->group(function () {
    Route::get('/', 'index')->name('index');
    Route::get('export', 'export')->name('export');
});
Route::get('settlements', [SettlementController::class, 'index'])->name('settlements.index');
Route::get('settlement-dashboard', [SettlementDashboardController::class, 'show'])->name('settlement-dashboard');
Route::post('webhooks/{event}/resend', [TransactionController::class, 'resendWebhook'])->name('webhooks.resend');

// API documentation and the partner's own API call log.
Route::get('api-docs', [ApiLogController::class, 'docs'])->name('api-docs');
Route::get('api-logs', [ApiLogController::class, 'index'])->name('api-logs');

// API & Webhooks: credentials, endpoints, allowed IPs.
Route::controller(DeveloperController::class)->prefix('developers')->name('developers.')->group(function () {
    Route::get('/', 'show')->name('show');
    Route::get('integration-file', 'integrationFile')->name('integration-file');
    Route::get('integration-file/issued', 'issuedIntegrationFile')->name('integration-file.issued');
    Route::post('api-keys', 'issueKey')->middleware('throttle:10,1')->name('api-keys.store');
    Route::delete('api-keys/{key}', 'revokeKey')->middleware('throttle:10,1')->name('api-keys.destroy');
    Route::put('endpoints', 'updateEndpoints')->name('endpoints');
    Route::put('ip-rules', 'updateIps')->name('ip-rules');
});

// Users (shared controller; UserPolicy limits partner/branch owners to their own organisation).
Route::controller(UserController::class)->prefix('users')->name('users.')->group(function () {
    Route::get('/', 'index')->name('index');
    Route::post('/', 'store')->name('store');
    Route::put('{user}', 'update')->name('update');
    Route::put('{user}/status', 'status')->name('status');
    Route::put('{user}/password', 'setPassword')->name('password');
    // Reset 2FA is Admin only (client request 2026-11-27): see routes/portals/admin.php.
});
