<?php

// Loaded inside the accounting group of routes/web.php (auth, role, admin. prefix).

use Illuminate\Support\Facades\Route;

use App\Http\Controllers\Admin\AccountingPeriodController;

// Months: closed in order, reopened newest first with a reason, each through
// the review dialog. Reversing a manual entry on a chosen date.
Route::get('fiscal-years/{fiscalYear}/months', [AccountingPeriodController::class, 'index'])->name('accounting-periods.index');
Route::get('accounting-periods/{period}/preview/close', [AccountingPeriodController::class, 'previewClose'])->name('accounting-periods.preview-close');
Route::post('accounting-periods/{period}/close', [AccountingPeriodController::class, 'close'])->name('accounting-periods.close');
Route::get('accounting-periods/{period}/preview/reopen', [AccountingPeriodController::class, 'previewReopen'])->name('accounting-periods.preview-reopen');
Route::post('accounting-periods/{period}/reopen', [AccountingPeriodController::class, 'reopen'])->name('accounting-periods.reopen');
Route::post('journal-entries/{journal_entry}/preview/reverse', [AccountingPeriodController::class, 'previewReverse'])->name('journal-entries.preview-reverse');
Route::post('journal-entries/{journal_entry}/reverse', [AccountingPeriodController::class, 'reverse'])->name('journal-entries.reverse');
