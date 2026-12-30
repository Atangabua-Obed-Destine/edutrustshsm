<?php

namespace App\Services\EdutrustPay;

use EdutrustPay\Contract\Signer;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Asks the console whether a branch's key works, and whose key it is.
 *
 * A check-in rather than a report: it carries no figures, is signed exactly as
 * a report is, and tells the body this school is alive.
 *
 * It names the institution reference of the settings. A good key with another
 * school's reference used to pass the test, and every report after it was
 * refused. A console that looks at the reference answers with the school's name,
 * or refuses; one that does not yet accepts as before, and says so.
 */
final class ConnectionCheck
{
    /** The console knows these notes and puts them in its own words. */
    public const FROM_THE_PAGE = 'Connection test from the school settings screen.';

    public const FROM_THE_DOCTOR = 'Credential check from edutrustpay:doctor.';

    /**
     * @param  array{endpoint: string, institution_ref: string, key_id: string, secret: string}  $settings
     * @return array{ok: bool, reached: bool, school: ?string, message: string}
     */
    public static function run(array $settings, string $note): array
    {
        $body = (string) json_encode(['note' => $note, 'institution_ref' => $settings['institution_ref']]);
        $timestamp = gmdate('Y-m-d\TH:i:s\Z');
        $at = ['endpoint' => $settings['endpoint']];

        try {
            $response = Http::withHeaders([
                'X-Edutrust-Key-Id' => $settings['key_id'],
                'X-Edutrust-Timestamp' => $timestamp,
                'X-Edutrust-Signature' => Signer::signRaw($body, $timestamp, $settings['secret']),
                'Accept' => 'application/json',
            ])->withBody($body, 'application/json')
                ->timeout(15)
                ->post(rtrim($settings['endpoint'], '/').'/api/v1/heartbeat');
        } catch (Throwable) {
            return self::answer(false, __('Could not reach :endpoint. Reports will queue locally and retry, so this is not necessarily a problem with the credentials.', $at), reached: false);
        }

        $said = new ConsoleAnswer($response->status(), (string) $response->body());
        $school = self::text($response->json('institution.name'));
        $ref = self::text($response->json('institution.ref'));

        if ($said->switchedOff()) {
            return self::answer(false, $said->whyNothingIsTaken());
        }

        if ($response->status() === 401) {
            /*
             * The console answers an unknown key and a bad signature
             * identically, on purpose, so that live key ids cannot be
             * enumerated. Say what to check rather than guessing which it was.
             */
            return self::answer(false, __('Rejected. The key id or secret is wrong, or the key has been rotated or revoked on the platform. Ask the operator to reissue and paste the new values here.'));
        }

        // The console refuses another school's reference; or it only says whose
        // key it is, and the comparison is made here.
        if ($response->status() === 422 || ($response->successful() && $ref !== null && strcasecmp($ref, trim($settings['institution_ref'])) !== 0)) {
            return self::answer(false, $school !== null
                ? __('The key works, but it belongs to :school, and the institution reference written here is not that school’s. Reports would be refused. Copy the reference and the key again, both from the same school on the console.', ['school' => $school])
                : __('The key works, but the institution reference written here is not the one the key was given for. Reports would be refused. Copy the reference and the key again, both from the same school on the console.'), $school);
        }

        if (! $said->received('heartbeat')) {
            return self::answer(false, match (true) {
                $said->isSomethingElse() => ConsoleAnswer::notTheConsole(),
                $response->status() === 403 && $said->sentence() !== null => $said->sentence(),
                default => __('Unexpected response (HTTP :status) from :endpoint.', ['status' => $response->status()] + $at),
            });
        }

        return self::answer(true, $school !== null
            ? __('Connected as :school. The key and the reference are those of this school on the console, and a check-in was recorded for it.', ['school' => $school])
            : __('Accepted by :endpoint. A check-in was recorded for the school this key belongs to. This console does not say which school that is, so compare the institution reference with the one you were given.', $at), $school);
    }

    private static function answer(bool $ok, string $message, ?string $school = null, bool $reached = true): array
    {
        return ['ok' => $ok, 'reached' => $reached, 'school' => $school, 'message' => $message];
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? mb_substr(trim($value), 0, 150) : null;
    }
}
