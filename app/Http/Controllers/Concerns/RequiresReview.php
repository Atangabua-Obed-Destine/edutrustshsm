<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * A posting action is confirmed from the review dialog, which adds reviewed=1
 * only once the preview passed and the person ticked that they checked it.
 * Refusing the action without it means the review cannot be skipped by
 * submitting the form some other way.
 */
trait RequiresReview
{
    protected function requireReview(Request $request): void
    {
        if (! $request->boolean('reviewed')) {
            throw ValidationException::withMessages([
                'reviewed' => __('Review what will be posted, tick that you checked it, then confirm.'),
            ]);
        }
    }

    /** The preview, rendered for the dialog. */
    protected function previewResponse(array $preview)
    {
        return response()->view('admin.accounting.partials.preview', ['p' => $preview]);
    }
}
