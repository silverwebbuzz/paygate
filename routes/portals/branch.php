<?php

use App\Http\Branch\Accounts\AccountController;
use App\Http\Branch\Balance\BranchBalanceController;
use App\Http\Branch\Guide\GuideController;
use App\Http\Branch\Statements\ExtensionController as StatementExtensionController;
use App\Http\Shared\Accounts\AccountLogController;
use App\Http\Shared\Audit\AuditLogController;
use App\Http\Shared\Dashboard\DashboardController;
use App\Http\Shared\Reconciliation\CaseController;
use App\Http\Shared\Reconciliation\DailyStatementController;
use App\Http\Shared\Reconciliation\ReconciliationController;
use App\Http\Shared\Reconciliation\StatementController;
use App\Http\Shared\Reconciliation\StatementImportController;
use App\Http\Shared\Reports\ReportController;
use App\Http\Shared\Settlements\SettlementController;
use App\Http\Shared\Settlements\SettlementDashboardController;
use App\Http\Shared\Transactions\ChargebackRequestController;
use App\Http\Shared\Transactions\DepositQueueController;
use App\Http\Shared\Transactions\PayoutQueueController;
use App\Http\Shared\Transactions\PayoutReturnController;
use App\Http\Shared\Transactions\TransactionController;
use App\Http\Shared\Users\UserController;
use Illuminate\Support\Facades\Route;

/*
| Branch portal — /branch/*, only for branch users (see routes/web.php).
*/

Route::get('/', [DashboardController::class, 'show'])->name('dashboard');

// Guide: how to use the branch portal, step by step with screenshots (every branch user).
Route::get('guide', [GuideController::class, 'show'])->name('guide');

// Reports: preview and CSV / Excel exports prepared in the background.
Route::get('reports', [ReportController::class, 'index'])->name('reports.index');
Route::get('reports/{report}', [ReportController::class, 'show'])->where('report', '[a-z_]+')->name('reports.show');
Route::post('reports/export', [ReportController::class, 'export'])->middleware('throttle:20,1')->name('reports.export');

// Manual Deposit: approve / hold / decline pay-ins paid into this branch.
Route::controller(DepositQueueController::class)->prefix('deposits')->name('deposits.')->group(function () {
    Route::get('/', 'index')->name('index');
    Route::post('{transaction}/approve', 'approve')->name('approve');
    Route::post('{transaction}/hold', 'hold')->name('hold');
    Route::post('{transaction}/decline', 'decline')->name('decline');
    Route::post('{transaction}/not-in-bank', 'notInBank')->name('not-in-bank');
});
Route::get('payins', [TransactionController::class, 'index'])->name('payins.index');
// Download (Excel / CSV) of the list as filtered on the screen.
Route::get('payins/export', [TransactionController::class, 'export'])->middleware('throttle:20,1')->name('payins.export');
// Chargeback: the customer's bank took back an approved deposit (Admin approves).
// Chargebacks page and raising one: under chargebacks/ so Section rollout opens and closes them as one item.
Route::get('chargebacks', [TransactionController::class, 'index'])->defaults('group', 'chargeback')->name('chargebacks.index');
Route::post('chargebacks/payins/{transaction}', [ChargebackRequestController::class, 'store'])->name('payins.chargeback');
Route::get('payout-history', [TransactionController::class, 'index'])->defaults('direction', 'payout')->name('payouts.history');
Route::get('payout-history/export', [TransactionController::class, 'export'])->defaults('direction', 'payout')->middleware('throttle:20,1')->name('payouts.export');
// Payout returns: a paid payout came back to the branch's bank (record, or confirm / reject what the partner raised).
// Under payout-returns/ so Section rollout opens and closes them as one item.
Route::get('payout-returns', [TransactionController::class, 'index'])->defaults('direction', 'payout')->defaults('group', 'return')->name('payout-returns.index');
Route::post('payout-returns/payouts/{transaction}', [PayoutReturnController::class, 'record'])->name('payouts.return');
Route::post('payout-returns/{payoutReturn}/confirm', [PayoutReturnController::class, 'confirm'])->name('payout-returns.confirm');
Route::post('payout-returns/{payoutReturn}/reject', [PayoutReturnController::class, 'reject'])->name('payout-returns.reject');

// Manual Payout: withdrawals waiting to be paid (pay with UTR / fail).
Route::controller(PayoutQueueController::class)->prefix('payouts')->name('payouts.')->group(function () {
    Route::get('/', 'index')->name('index');
    Route::post('{transaction}/start', 'start')->name('start');
    Route::post('{transaction}/complete', 'complete')->name('complete');
    Route::post('{transaction}/fail', 'fail')->name('fail');
});

// Reconciliation: bank statement lines (typed in / imported), their import
// history, the unsettled queue (cases) and the transaction-side view.
Route::controller(StatementController::class)->prefix('statements')->name('statements.')->group(function () {
    Route::get('/', 'index')->name('index');
    Route::post('/', 'store')->name('store');
    Route::get('export', 'export')->name('export');
});
Route::controller(StatementImportController::class)->prefix('statements/imports')->name('statement-imports.')->group(function () {
    Route::get('/', 'index')->name('index');
    Route::post('preview', 'preview')->middleware('throttle:20,1')->name('preview');
    Route::post('lines', 'lines')->middleware('throttle:30,1')->name('lines');
    Route::post('/', 'store')->name('store');
    Route::delete('{token}', 'cancel')->name('cancel');
});
// The statement Chrome extension (UX-82): the branch's token and the "to check" list.
Route::controller(StatementExtensionController::class)->prefix('statements/extension')->name('statement-extension.')->group(function () {
    Route::post('token', 'storeToken')->middleware('throttle:10,1')->name('token.store');
    Route::delete('token', 'destroyToken')->name('token.destroy');
    Route::post('lines/{line}/approve', 'approve')->name('approve');
    Route::post('lines/{line}/skip', 'skip')->name('skip');
    Route::delete('lines/{line}', 'destroy')->name('destroy');
});
// Daily Statements: the bank's statement file of each account and date, for Admin to check (UX-87).
Route::controller(DailyStatementController::class)->prefix('daily-statements')->name('daily-statements.')->group(function () {
    Route::get('/', 'index')->name('index');
    Route::post('/', 'store')->middleware('throttle:60,1')->name('store');
});
Route::controller(CaseController::class)->prefix('unsettled')->name('cases.')->group(function () {
    Route::get('/', 'index')->name('index');
    Route::post('{case}/link', 'link')->name('link');
    Route::post('{case}/close', 'close')->name('close');
    Route::post('{case}/move-line', 'moveLine')->name('move-line');
});
Route::get('utr-reconciliation', [ReconciliationController::class, 'index'])->name('reconciliation.index');

// Settlements with the platform (read-only) and the current position.
Route::get('settlements', [SettlementController::class, 'index'])->name('settlements.index');
Route::get('settlement-dashboard', [SettlementDashboardController::class, 'show'])->name('settlement-dashboard');
Route::get('balance', [BranchBalanceController::class, 'show'])->name('balance');

// What the branch's own users did (read-only).
Route::get('audit-logs', [AuditLogController::class, 'index'])->name('audit-logs.index');

// The branch's own bank & UPI accounts, and their change log.
Route::controller(AccountLogController::class)->prefix('accounts/logs')->name('accounts.logs.')->group(function () {
    Route::get('/', 'index')->name('index');
    Route::get('export', 'export')->name('export');
});

Route::controller(AccountController::class)->prefix('accounts')->name('accounts.')->group(function () {
    Route::get('/', 'index')->name('index');
    Route::post('/', 'store')->name('store');
    Route::put('{account}', 'update')->name('update');
    Route::put('{account}/status', 'status')->name('status');
    Route::put('{account}/pause', 'pause')->name('pause');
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
