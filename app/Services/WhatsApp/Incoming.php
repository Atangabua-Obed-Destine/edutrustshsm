<?php

namespace App\Services\WhatsApp;

use App\Models\Applicant;
use App\Models\Guardian;
use App\Models\User;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppConsent;
use App\Models\WhatsAppMessage;
use App\Support\WhatsAppNumber;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * What Meta tells the school: what became of each message, what people wrote
 * back, whether a text was approved. Only calls signed with the school's own
 * app secret get this far (WhatsAppWebhookController).
 *
 * News may come twice, late, or in the wrong order; none of that may change
 * the outcome.
 */
class Incoming
{
    public const STOP = ['STOP', 'ARRET', 'ARRÊT', 'UNSUBSCRIBE', 'STOP MESSAGES', 'STOPP', 'STOP IT'];

    public const START = ['START', 'YES', 'OUI', 'COMMENCER'];

    /** Reactions and WhatsApp's own notices need no answer. */
    private const NO_WORDS = ['reaction', 'system', 'unsupported'];

    public function __construct(protected Outbox $outbox)
    {
    }

    public static function signed(WhatsAppAccount $account, string $raw, ?string $signature): bool
    {
        $secret = $account->appSecret();

        return $secret && is_string($signature) && str_starts_with($signature, 'sha256=')
            && hash_equals(hash_hmac('sha256', $raw, $secret), substr($signature, 7));
    }

    public function handle(WhatsAppAccount $account, array $payload): void
    {
        $account->forceFill(['last_webhook_at' => now()])->save();
        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                $value = (array) ($change['value'] ?? []);
                $field = $change['field'] ?? '';
                foreach ((array) ($value['statuses'] ?? []) as $status) {
                    $this->each(fn () => $this->became($account, (array) $status), 'status');
                }
                foreach ((array) ($value['messages'] ?? []) as $message) {
                    $this->each(fn () => $this->wrote($account, (array) $message), 'message');
                }
                if (in_array($field, ['message_template_status_update', 'template_category_update'], true)) {
                    $this->each(fn () => $this->text($account, $field, $value), $field);
                }
            }
        }
    }

    /** One odd event must not make Meta send the whole parcel again. */
    protected function each(callable $do, string $what): void
    {
        try {
            $do();
        } catch (\Throwable $e) {
            Log::error('WhatsApp news could not be read', ['what' => $what, 'error' => $e->getMessage(), 'at' => basename($e->getFile()).':'.$e->getLine()]);
        }
    }

    protected function became(WhatsAppAccount $account, array $s): void
    {
        $id = (string) ($s['id'] ?? '');
        $new = (string) ($s['status'] ?? '');
        $m = $id === '' ? null : WhatsAppMessage::where('direction', 'out')->where('wamid', $id)->first();
        if (! $m) {
            return;
        }
        $at = ! empty($s['timestamp']) ? Carbon::createFromTimestamp((int) $s['timestamp'], config('app.timezone')) : now();

        if ($new === 'failed') {
            // Never after it was seen to arrive, and once only.
            if (in_array($m->status, [WhatsAppMessage::DELIVERED, WhatsAppMessage::READ, WhatsAppMessage::FAILED], true)) {
                return;
            }
            $error = (array) ($s['errors'][0] ?? []);
            $code = (string) ($error['code'] ?? '131000');
            $said = (string) (($error['error_data']['details'] ?? '') ?: ($error['message'] ?? ($error['title'] ?? '')));
            $this->outbox->refusedBy($m, $account, $code, Meta::explain($code, $said), Meta::what($code));
            if ($code === '130403' && ($person = $m->person())) {
                WhatsAppConsent::answer($person, false, 'reply');
            }

            return;
        }
        if (! isset(WhatsAppMessage::RANK[$new])) {
            return;
        }
        $stamp = ['sent' => 'sent_at', 'delivered' => 'delivered_at', 'read' => 'read_at'][$new] ?? null;
        if ($stamp && ! $m->{$stamp}) {
            $m->{$stamp} = $at;
        }
        // Forward only: "sent" arriving after "read" changes nothing.
        if ($m->status !== WhatsAppMessage::FAILED && WhatsAppMessage::RANK[$new] > (WhatsAppMessage::RANK[$m->status] ?? 99)) {
            $m->fill(['status' => $new, 'error' => null, 'error_code' => null]);
        }
        $m->save();
    }

    protected function wrote(WhatsAppAccount $account, array $in): void
    {
        $wamid = (string) ($in['id'] ?? '');
        $type = (string) ($in['type'] ?? '');
        $number = WhatsAppNumber::one('+'.preg_replace('/\D+/', '', (string) ($in['from'] ?? '')));
        if ($wamid === '' || ! $number || in_array($type, self::NO_WORDS, true) || WhatsAppMessage::where('wamid', $wamid)->exists()) {
            return;
        }
        $text = trim((string) ($in['text']['body'] ?? ($in['button']['text'] ?? '')));
        $words = $text !== '' ? $text : '['.match ($type) {
            'image' => __('a picture'), 'audio' => __('a voice message'), 'document' => __('a document'), 'video' => __('a video'),
            'location' => __('a place'), 'contacts' => __('a contact'), 'sticker' => __('a sticker'), default => __('something that is not text'),
        }.']';

        // Who has this number: the last person the school wrote to there, else who gave it.
        $last = WhatsAppMessage::where('direction', 'out')->where('number', $number)->whereNotNull('person_id')->latest('id')->first();
        $who = $last ?? WhatsAppConsent::where('number', $number)->latest('answered_at')->first();
        $said = mb_strtoupper(trim((string) preg_replace('/[\s.!"\'«»]+/u', ' ', $text)));
        $stop = in_array($said, self::STOP, true);
        $start = in_array($said, self::START, true);

        try {
            WhatsAppMessage::create([
                'direction' => 'in', 'kind' => $stop ? 'stop' : 'reply', 'subject_id' => $last?->id ?? 0,
                'person_type' => $who?->person_type, 'person_id' => $who?->person_id, 'student_id' => $last?->student_id,
                // Meta may hand the same reply to two runs at once.
                'once' => 'in:'.hash('sha256', $wamid),
                'number' => $number, 'body' => mb_substr($words, 0, 4000), 'wamid' => $wamid, 'status' => WhatsAppMessage::RECEIVED,
                'sent_at' => ! empty($in['timestamp']) ? Carbon::createFromTimestamp((int) $in['timestamp'], config('app.timezone')) : now(),
                'seen_at' => $stop ? now() : null, // done by itself: nobody has to answer it
            ]);
        } catch (UniqueConstraintViolationException) {
            return;
        }

        $language = $who?->language ?? $last?->language ?? 'en';
        if ($stop) {
            $this->stopped($account, $number, $language);
        } elseif ($start) {
            $this->again($account, $number, $language);
        }
    }

    /** STOP counts for everybody the school knows at that number. */
    protected function stopped(WhatsAppAccount $account, string $number, string $language): void
    {
        foreach ($this->peopleAt($number) as $person) {
            WhatsAppConsent::answer($person, false, 'reply', $number);
        }
        WhatsAppMessage::where('direction', 'out')->where('number', $number)->whereIn('status', [WhatsAppMessage::CHECK, WhatsAppMessage::WAITING])
            ->update(['status' => WhatsAppMessage::SKIPPED, 'error' => __('They asked to stop.')]);
        (new Meta($account))->sendText($number, __('You will get no more messages from us here. Write START if you change your mind.', [], $language));
    }

    /** Only for somebody who had stopped by a reply: START opens nothing new. */
    protected function again(WhatsAppAccount $account, string $number, string $language): void
    {
        $back = $this->peopleAt($number)->filter(function ($person) {
            $answer = WhatsAppConsent::of($person);

            return ! $answer->agreed && $answer->how === 'reply';
        })->each(fn ($person) => WhatsAppConsent::answer($person, true, 'reply'));
        if ($back->isNotEmpty()) {
            WhatsAppMessage::where('direction', 'in')->where('number', $number)->whereNull('seen_at')->latest('id')->first()?->update(['seen_at' => now()]);
            (new Meta($account))->sendText($number, __('Thank you. You will get our messages again. Write STOP to end them.', [], $language));
        }
    }

    /** @return Collection<int, Guardian|Applicant|User> everybody who gave this number */
    protected function peopleAt(string $number): Collection
    {
        return WhatsAppConsent::where('number', $number)->get()->map(fn (WhatsAppConsent $c) => $c->person())->filter()->values();
    }

    protected function text(WhatsAppAccount $account, string $field, array $value): void
    {
        $language = substr((string) ($value['message_template_language'] ?? ''), 0, 2);
        foreach (Texts::kinds() as $kind) {
            if (Texts::name($kind) !== ($value['message_template_name'] ?? '') || ! in_array($language, Texts::LANGUAGES, true)) {
                continue;
            }
            $account->setTemplate($kind, $language, $field === 'template_category_update'
                ? ['category' => $value['new_category'] ?? null]
                : ['name' => Texts::name($kind), 'status' => $value['event'] ?? null, 'reason' => ($value['reason'] ?? 'NONE') === 'NONE' ? null : $value['reason']]);
            $account->save();
        }
    }
}
