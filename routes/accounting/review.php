<?php

// Loaded inside the accounting group of routes/web.php (auth, role, admin. prefix).

use Illuminate\Support\Facades\Route;

use App\Http\Controllers\Admin\ReviewController;

// The review dialog's dry run: any action in config('review.routes'), replayed
// as the same user inside a transaction that is rolled back.
Route::post('review/dry-run', [ReviewController::class, 'dryRun'])->name('review.dry-run');
