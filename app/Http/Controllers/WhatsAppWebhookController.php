<?php

namespace App\Http\Controllers;

use App\Models\WhatsAppAccount;
use App\Services\WhatsApp\Incoming;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Where Meta reports: /whatsapp/webhook. Public, no sign-in and no form token.
 *
 *   GET   Meta tries the address once, with the word the school was given;
 *         it wants its own number back.
 *   POST  news, signed with the school's app secret. Unsigned news is refused.
 */
class WhatsAppWebhookController extends Controller
{
    public function verify(Request $request)
    {
        // PHP writes "hub.mode" as "hub_mode".
        $word = (string) $request->query('hub_verify_token');
        $account = WhatsAppAccount::query()->orderBy('id')->first();
        if ($request->query('hub_mode') !== 'subscribe' || $word === '' || ! $account || ! hash_equals((string) $account->verify_token, $word)) {
            return response('Forbidden', 403);
        }
        $account->forceFill(['webhook_verified_at' => now()])->save();

        return response((string) $request->query('hub_challenge'), 200)->header('Content-Type', 'text/plain');
    }

    public function receive(Request $request, Incoming $incoming)
    {
        $raw = $request->getContent();
        $account = WhatsAppAccount::query()->orderBy('id')->first();
        if (! $account || ! Incoming::signed($account, $raw, $request->header('X-Hub-Signature-256'))) {
            Log::warning('WhatsApp webhook: unsigned or wrongly signed call refused', ['ip' => $request->ip()]);

            return response('Forbidden', 403);
        }
        $payload = json_decode($raw, true);
        if (! is_array($payload)) {
            return response('Bad request', 400);
        }
        $incoming->handle($account, $payload);

        return response('EVENT_RECEIVED', 200);
    }
}
