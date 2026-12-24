<?php

// Loaded inside the accounting group of routes/web.php (auth, role, admin. prefix).

use Illuminate\Support\Facades\Route;

// Financial health and the budget sheet against the ledger: read-only
// reports, gated by accounting-report.view in the controller.
Route::get('financial-health', [\App\Http\Controllers\Admin\FinancialHealthController::class, 'index'])
    ->name('financial-health.index');
Route::get('financial-health/budget-reconciliation', [\App\Http\Controllers\Admin\FinancialHealthController::class, 'budgetReconciliation'])
    ->name('financial-health.budget-reconciliation');
