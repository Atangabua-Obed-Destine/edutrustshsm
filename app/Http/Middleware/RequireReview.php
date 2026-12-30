<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every action that moves money in the books goes through the review dialog
 * first (paxhitestbed parity, 2026-11-25).
 *
 * The dialog (admin.accounting.partials.review-dialog) shows what the action
 * would write, built by running it for real and rolling it back
 * (Admin\ReviewController::dryRun), and confirming adds reviewed=1. For the
 * routes in config('review.routes'), a submission without it is refused, so
 * the review cannot be skipped by posting the form some other way.
 *
 * config('review.only_when') narrows a route to the submissions that post:
 * bulk payroll is reviewed only when it pays.
 *
 * Screens with a review of their own (supplier bills and payments, bank
 * reconciliation, month close, journal reversal) enforce it in their
 * controllers (Concerns\RequiresReview) and are not listed.
 */
class RequireReview
{
    public function handle(Request $request, Closure $next): Response
    {
        if (static::required($request) && ! $request->boolean('reviewed')) {
            // The same key and words as Concerns\RequiresReview.
            $message = __('Review what will be posted, tick that you checked it, then confirm.');

            if ($request->expectsJson()) {
                return response()->json(['message' => $message, 'errors' => ['reviewed' => [$message]]], 422);
            }

            return redirect()->back()->withInput()->withErrors(['reviewed' => $message]);
        }

        return $next($request);
    }

    /** Whether this submission must carry reviewed=1. */
    public static function required(Request $request): bool
    {
        // A page is never blocked, and a guest is left to the login check.
        if ($request->isMethodSafe() || ! $request->user()) {
            return false;
        }

        $name = $request->route()?->getName();
        if (! $name || ! array_key_exists($name, (array) config('review.routes', []))) {
            return false;
        }

        // Route names hold dots, so the list is read whole, not by dot path.
        $when = ((array) config('review.only_when', []))[$name] ?? null;
        if (is_array($when) && count($when) === 2) {
            [$field, $value] = array_values($when);

            $sent = $request->input($field);

            return is_scalar($sent) && (string) $sent === (string) $value;
        }

        return true;
    }
}
