<?php

// Loaded inside the accounting group of routes/web.php (auth, role, admin. prefix).

use Illuminate\Support\Facades\Route;

// Suppliers, their bills and the payments that settle them (account 401).
// Approving, voiding and paying go through the review dialog: each has a
// preview that runs the real action and rolls it back.

Route::get('suppliers', [\App\Http\Controllers\Admin\SupplierController::class, 'index'])->name('suppliers.index');
Route::get('suppliers/create', [\App\Http\Controllers\Admin\SupplierController::class, 'create'])->name('suppliers.create');
Route::post('suppliers', [\App\Http\Controllers\Admin\SupplierController::class, 'store'])->name('suppliers.store');
Route::get('suppliers/{supplier}/edit', [\App\Http\Controllers\Admin\SupplierController::class, 'edit'])->name('suppliers.edit');
Route::put('suppliers/{supplier}', [\App\Http\Controllers\Admin\SupplierController::class, 'update'])->name('suppliers.update');
Route::get('suppliers/{supplier}/statement', [\App\Http\Controllers\Admin\SupplierController::class, 'statement'])->name('suppliers.statement');

Route::get('supplier-bills/aging', [\App\Http\Controllers\Admin\SupplierBillController::class, 'aging'])->name('supplier-bills.aging');
Route::get('supplier-bills', [\App\Http\Controllers\Admin\SupplierBillController::class, 'index'])->name('supplier-bills.index');
Route::get('supplier-bills/create', [\App\Http\Controllers\Admin\SupplierBillController::class, 'create'])->name('supplier-bills.create');
Route::post('supplier-bills', [\App\Http\Controllers\Admin\SupplierBillController::class, 'store'])->name('supplier-bills.store');
Route::get('supplier-bills/{bill}', [\App\Http\Controllers\Admin\SupplierBillController::class, 'show'])->name('supplier-bills.show');
Route::get('supplier-bills/{bill}/edit', [\App\Http\Controllers\Admin\SupplierBillController::class, 'edit'])->name('supplier-bills.edit');
Route::put('supplier-bills/{bill}', [\App\Http\Controllers\Admin\SupplierBillController::class, 'update'])->name('supplier-bills.update');
Route::delete('supplier-bills/{bill}', [\App\Http\Controllers\Admin\SupplierBillController::class, 'destroy'])->name('supplier-bills.destroy');
Route::get('supplier-bills/{bill}/preview/approve', [\App\Http\Controllers\Admin\SupplierBillController::class, 'previewApprove'])->name('supplier-bills.preview-approve');
Route::post('supplier-bills/{bill}/approve', [\App\Http\Controllers\Admin\SupplierBillController::class, 'approve'])->name('supplier-bills.approve');
Route::get('supplier-bills/{bill}/preview/void', [\App\Http\Controllers\Admin\SupplierBillController::class, 'previewVoid'])->name('supplier-bills.preview-void');
Route::post('supplier-bills/{bill}/void', [\App\Http\Controllers\Admin\SupplierBillController::class, 'void'])->name('supplier-bills.void');

Route::get('supplier-payments', [\App\Http\Controllers\Admin\SupplierPaymentController::class, 'index'])->name('supplier-payments.index');
Route::get('supplier-payments/create', [\App\Http\Controllers\Admin\SupplierPaymentController::class, 'create'])->name('supplier-payments.create');
Route::post('supplier-payments/preview', [\App\Http\Controllers\Admin\SupplierPaymentController::class, 'preview'])->name('supplier-payments.preview');
Route::post('supplier-payments', [\App\Http\Controllers\Admin\SupplierPaymentController::class, 'store'])->name('supplier-payments.store');
Route::get('supplier-payments/{payment}', [\App\Http\Controllers\Admin\SupplierPaymentController::class, 'show'])->name('supplier-payments.show');
Route::get('supplier-payments/{payment}/preview/void', [\App\Http\Controllers\Admin\SupplierPaymentController::class, 'previewVoid'])->name('supplier-payments.preview-void');
Route::post('supplier-payments/{payment}/void', [\App\Http\Controllers\Admin\SupplierPaymentController::class, 'void'])->name('supplier-payments.void');
