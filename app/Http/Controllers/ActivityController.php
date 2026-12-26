<?php

namespace App\Http\Controllers;

use App\Services\Activity\Activity;
use App\Services\Activity\AskService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * The activity bubble's two calls, once per portal: its list (polled) and
 * "Ask". The portal comes from the route, the person from that portal's own
 * sign-in, never from anything the page sends.
 */
class ActivityController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        [$portal, $person] = $this->who($request);

        return response()->json(['on' => true] + Activity::build($portal, $person, $request->boolean('fresh')))->header('Cache-Control', 'no-store');
    }

    public function ask(Request $request, AskService $ask): JsonResponse
    {
        [$portal, $person] = $this->who($request);
        $request->validate([
            'question' => ['required', 'string', 'max:'.AskService::LONGEST],
            'history' => ['nullable', 'array', 'max:3'],
            'page' => ['nullable', 'string', 'max:200'],
        ]);

        return response()->json($ask->ask($portal, $person, (string) $request->input('question'), (array) $request->input('history', []), (string) $request->input('page', '')));
    }

    /** @return array{0: string, 1: \Illuminate\Contracts\Auth\Authenticatable} */
    private function who(Request $request): array
    {
        $portal = $request->route()->defaults['portal'];
        $person = Auth::guard(Activity::GUARDS[$portal])->user();
        abort_unless($person !== null, 401);

        return [$portal, $person];
    }
}
