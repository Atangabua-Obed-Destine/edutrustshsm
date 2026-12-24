<?php

// Loaded inside the accounting group of routes/web.php (auth, role, admin. prefix).

use Illuminate\Support\Facades\Route;

// Bank reconciliation: a class 5 account's statement ticked against the ledger.
Route::prefix('bank-reconciliations')->name('bank-reconciliations.')->group(function () {
    Route::get('/', [\App\Http\Controllers\Admin\BankReconciliationController::class, 'index'])->name('index');
    Route::get('create', [\App\Http\Controllers\Admin\BankReconciliationController::class, 'create'])->name('create');
    Route::post('/', [\App\Http\Controllers\Admin\BankReconciliationController::class, 'store'])->name('store');
    Route::get('{bankReconciliation}', [\App\Http\Controllers\Admin\BankReconciliationController::class, 'show'])->name('show');
    Route::post('{bankReconciliation}/ticks', [\App\Http\Controllers\Admin\BankReconciliationController::class, 'saveTicks'])->name('ticks');
    Route::post('{bankReconciliation}/adjustment/preview', [\App\Http\Controllers\Admin\BankReconciliationController::class, 'previewAdjustment'])->name('adjustment.preview');
    Route::post('{bankReconciliation}/adjustment', [\App\Http\Controllers\Admin\BankReconciliationController::class, 'postAdjustment'])->name('adjustment');
    Route::get('{bankReconciliation}/complete/preview', [\App\Http\Controllers\Admin\BankReconciliationController::class, 'previewComplete'])->name('complete.preview');
    Route::post('{bankReconciliation}/complete', [\App\Http\Controllers\Admin\BankReconciliationController::class, 'complete'])->name('complete');
    Route::get('{bankReconciliation}/report', [\App\Http\Controllers\Admin\BankReconciliationController::class, 'report'])->name('report');
    Route::delete('{bankReconciliation}', [\App\Http\Controllers\Admin\BankReconciliationController::class, 'destroy'])->name('destroy');
});
