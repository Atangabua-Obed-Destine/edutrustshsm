<?php

namespace App\Http\Middleware;

use App\Support\GceCentre;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps outside candidates to a school that is an approved GCE centre.
 *
 *   gce-centre:enter  entering or changing an outside candidate: only while
 *                     the school is a centre
 *   gce-centre:read   reading their records, receipts and certificates: while
 *                     the school is a centre, or while any are kept, so turning
 *                     the switch off never locks records away
 */
class RequiresGceCentre
{
    public function handle(Request $request, Closure $next, string $mode = 'enter'): Response
    {
        $open = $mode === 'read' ? GceCentre::readable() : GceCentre::enabled();

        abort_unless($open, 404);

        return $next($request);
    }
}
