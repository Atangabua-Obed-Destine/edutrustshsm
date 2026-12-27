<?php

namespace App\Services\WhatsApp;

use App\Models\WhatsAppAccount;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * The only place that talks to Meta (WhatsApp Business Platform, Cloud API).
 *
 * Every answer comes back as [ok, json, code, words, what], where "what" says
 * what to do about a refusal:
 *
 *   retry   try again later (Meta is busy, the line is down)
 *   stop    nothing can go until a person puts it right (token, bank card)
 *   text    this kind of message cannot go (its text is not approved)
 *   person  this person cannot be reached; the others can
 *   unsure  no answer came: it may have gone, so it is not sent again
 *
 * A practice system never calls: its numbers are made up, and one of them
 * could be somebody's.
 */
class Meta
{
    private const RETRY = ['1', '2', '4', '17', '32', '613', '80007', '130429', '131000', '131016', '131056', '131064', '133004', '500', '502', '503', '504', '429'];

    private const STOP = ['0', '10', '190', '200', '368', '131005', '131031', '131042', '131045', '131048', '133010', '401', '403'];

    private const TEXT = ['132000', '132001', '132005', '132007', '132012', '132015', '132016', '132068', '132069'];

    public function __construct(protected ?WhatsAppAccount $account = null)
    {
        $this->account ??= WhatsAppAccount::current();
    }

    /** @return array{ok: bool, json: array, code: ?string, words: ?string, what: ?string} */
    public function call(string $method, string $path, array $data = []): array
    {
        if (WhatsAppAccount::practice()) {
            return $this->no('practice', __('This is a practice system: it never talks to WhatsApp.'), 'stop');
        }
        $token = $this->account->token();
        if (! $token) {
            return $this->no('token', __('The access token is missing, or was saved on another server. Paste it again on the settings page.'), 'stop');
        }

        $url = rtrim(config('whatsapp.graph'), '/').'/'.config('whatsapp.version').'/'.ltrim($path, '/');
        try {
            $http = Http::withToken($token)->acceptJson()->connectTimeout(8)->timeout(25);
            $res = $method === 'GET' ? $http->get($url, $data) : $http->asJson()->post($url, $data);
        } catch (ConnectionException $e) {
            // Never reached Meta (no line, no address): safe to try again.
            // Reached but not answered: it may well have gone.
            $never = preg_match('/cURL error (5|6|7|35|60)\b/', $e->getMessage())
                || (str_contains($e->getMessage(), 'cURL error 28') && stripos($e->getMessage(), 'connect') !== false);

            return $this->no('network', __('WhatsApp could not be reached. The internet line of the server may be down.'), $never || $method === 'GET' ? 'retry' : 'unsure');
        }

        $json = $res->json();
        $json = is_array($json) ? $json : [];
        if ($res->successful() && empty($json['error'])) {
            return ['ok' => true, 'json' => $json, 'code' => null, 'words' => null, 'what' => null];
        }

        $error = is_array($json['error'] ?? null) ? $json['error'] : [];
        $code = (string) ($error['code'] ?? $res->status());
        $said = trim(($error['error_user_msg'] ?? '') ?: ($error['error_data']['details'] ?? '') ?: ($error['message'] ?? ''));

        return ['json' => $json] + $this->no($code, self::explain($code, $said), self::what($code, (int) ($error['error_subcode'] ?? 0)));
    }

    /** A text approved by Meta, with its values. */
    public function sendTemplate(string $to, string $kind, string $language, array $values): array
    {
        return $this->send($to, ['type' => 'template', 'template' => [
            'name' => Texts::name($kind),
            'language' => ['code' => $language],
            'components' => [[
                'type' => 'body',
                'parameters' => array_map(fn ($v) => ['type' => 'text', 'text' => Texts::clean($v)], array_values($values)),
            ]],
        ]]);
    }

    /** Free words: only within a day of their last message to the school. */
    public function sendText(string $to, string $text): array
    {
        return $this->send($to, ['type' => 'text', 'text' => ['preview_url' => false, 'body' => mb_substr($text, 0, 4000)]]);
    }

    private function send(string $to, array $message): array
    {
        $answer = $this->call('POST', $this->account->phone_number_id.'/messages',
            ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => $to] + $message);

        if ($answer['ok'] && empty($answer['json']['messages'][0]['id'])) {
            return ['json' => $answer['json']] + $this->no('answer', __('WhatsApp answered without saying whether it took the message.'), 'unsure');
        }

        return $answer;
    }

    /**
     * Is everything in place? Reads the number and the texts, writes down what
     * it finds, and lets sending start again when a problem is gone.
     *
     * @return array{ok: bool, words: string}
     */
    public function check(): array
    {
        if (WhatsAppAccount::practice()) {
            return ['ok' => false, 'words' => __('This is a practice system: it never talks to WhatsApp.')];
        }
        if (! $this->account->connected()) {
            return ['ok' => false, 'words' => __('Fill in the phone number ID, the account ID and the access token first.')];
        }
        $number = $this->call('GET', $this->account->phone_number_id,
            ['fields' => 'display_phone_number,verified_name,quality_rating,whatsapp_business_manager_messaging_limit']);
        if (! $number['ok']) {
            if ($number['what'] !== 'retry') {
                $this->account->stop($number['code'], $number['words']);
            }

            return ['ok' => false, 'words' => $number['words']];
        }
        $texts = $this->readTexts();
        if (! $texts['ok']) {
            return ['ok' => false, 'words' => __('The number works, but the account ID does not: :why', ['why' => $texts['words']])];
        }
        // News of what became of each message only comes when the app listens.
        $listens = $this->call('POST', $this->account->waba_id.'/subscribed_apps');

        $n = $number['json'];
        $this->account->forceFill([
            'display_number' => $n['display_phone_number'] ?? null,
            'verified_name' => $n['verified_name'] ?? null,
            'quality' => $n['quality_rating'] ?? null,
            'limit_tier' => $n['whatsapp_business_manager_messaging_limit'] ?? $this->account->limit_tier,
            'home' => WhatsAppAccount::home(),
            'checked_at' => now(),
            'problem_code' => null,
            'problem' => null,
        ])->save();

        return ['ok' => true, 'words' => __('Connected to :number (:name).', ['number' => $this->account->display_number ?: '—', 'name' => $this->account->verified_name ?: '—'])
            .($listens['ok'] ? '' : ' '.__('But WhatsApp will not report back yet: :why', ['why' => $listens['words']]))];
    }

    /** Once per number, before its first message. The six digits protect it from being taken over. */
    public function register(string $pin): array
    {
        return $this->call('POST', $this->account->phone_number_id.'/register', ['messaging_product' => 'whatsapp', 'pin' => $pin]);
    }

    /** Which texts Meta has, and what it thinks of them. */
    public function readTexts(): array
    {
        $found = [];
        $after = null;
        $pages = 0;
        do {
            $page = $this->call('GET', $this->account->waba_id.'/message_templates',
                array_filter(['fields' => 'name,status,category,language,rejected_reason', 'limit' => 100, 'after' => $after]));
            if (! $page['ok']) {
                return $page;
            }
            foreach ($page['json']['data'] ?? [] as $t) {
                $found[($t['name'] ?? '').'|'.($t['language'] ?? '')] = $t;
            }
            $after = isset($page['json']['paging']['next']) ? ($page['json']['paging']['cursors']['after'] ?? null) : null;
        } while ($after && ++$pages < 20);

        foreach ($this->each() as [$kind, $language]) {
            $t = $found[Texts::name($kind).'|'.$language] ?? null;
            $reason = $t['rejected_reason'] ?? null;
            $this->account->setTemplate($kind, $language, [
                'name' => Texts::name($kind), 'status' => $t['status'] ?? null, 'category' => $t['category'] ?? null,
                'reason' => $reason && $reason !== 'NONE' ? $reason : null,
            ]);
        }
        $this->account->save();

        return $page;
    }

    /** Hands Meta every text it does not have yet. @return array{sent: int, problems: array<int, string>} */
    public function askApproval(): array
    {
        $sent = 0;
        $problems = [];
        $read = $this->readTexts();
        if (! $read['ok']) {
            return ['sent' => 0, 'problems' => [$read['words']]];
        }
        foreach ($this->each() as [$kind, $language]) {
            if ($this->account->template($kind, $language)['status'] !== null) {
                continue;
            }
            $answer = $this->call('POST', $this->account->waba_id.'/message_templates', Texts::forApproval($kind, $language));
            if ($answer['ok']) {
                $sent++;
                $this->account->setTemplate($kind, $language, ['name' => Texts::name($kind), 'status' => $answer['json']['status'] ?? 'PENDING',
                    'category' => $answer['json']['category'] ?? null, 'reason' => null]);
                $this->account->save();
            } else {
                $problems[] = Texts::label($kind).' ('.strtoupper($language).'): '.$answer['words'];
                if ($answer['what'] === 'stop') {
                    break; // the same answer would come for every text
                }
            }
        }

        return compact('sent', 'problems');
    }

    /** @return list<array{0: string, 1: string}> every text in every language */
    private function each(): array
    {
        return array_merge(...array_map(fn ($kind) => array_map(fn ($l) => [$kind, $l], Texts::LANGUAGES), Texts::kinds()));
    }

    /** What to do about an error, whether Meta says it at once or later. */
    public static function what(string $code, int $sub = 0): string
    {
        return match (true) {
            // "There is no such number or account", or this one message was badly made.
            $code === '100' => $sub === 33 ? 'stop' : 'person',
            in_array($code, self::RETRY, true) => 'retry',
            in_array($code, self::STOP, true) => 'stop',
            in_array($code, self::TEXT, true) => 'text',
            default => 'person',
        };
    }

    /** In plain words, or Meta's own when it is something rare. */
    public static function explain(string $code, string $said = ''): string
    {
        $known = match ($code) {
            '190', '401' => __('The access token is no longer good. Make a new one at Meta and paste it on the settings page.'),
            '10', '200', '131005', '403' => __('The access token may not do this. Give the system user full control of the WhatsApp account, then make a new token.'),
            '131042' => __('Meta wants a bank card (payment method) on the WhatsApp account before it sends anything.'),
            '131031', '368' => __('Meta has locked this WhatsApp account. Open WhatsApp Manager to see why.'),
            '131048' => __('Meta stopped this number because too many people blocked or reported it. Wait until tomorrow, then check WhatsApp Manager.'),
            '131045', '133010' => __('This phone number is not registered yet for sending. Do the "register" step of the guide.'),
            '133005' => __('These six digits are not the ones this number was registered with before.'),
            '133006' => __('The number is not confirmed yet: in WhatsApp Manager, type in the code Meta sent to the SIM.'),
            '131026' => __('This number does not have WhatsApp, or cannot get this message.'),
            '131030' => __('Meta\'s test number can only write to the numbers on its own test list.'),
            '130403' => __('This person has blocked the school\'s number.'),
            '131047' => __('More than a day has passed since they last wrote, so only an approved text can be sent.'),
            '131049', '131050' => __('This person gets no more messages of this sort from businesses.'),
            '132000', '132012' => __('The text at Meta is not the one the system uses.'),
            '132001' => __('Meta has not approved this text yet.'),
            '132015', '132016' => __('Meta paused this text because people reported it.'),
            '130429', '80007', '4', '131056' => __('Too many messages at once. It is tried again a little later.'),
            default => null,
        };

        return $known ?? ($said !== '' ? $said : __('WhatsApp refused it (error :code).', ['code' => $code]));
    }

    private function no(string $code, string $words, string $what): array
    {
        return ['ok' => false, 'json' => [], 'code' => mb_substr($code, 0, 20), 'words' => mb_substr($words, 0, 480), 'what' => $what];
    }
}
