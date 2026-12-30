<?php

namespace App\Services\WhatsApp;

use App\Models\Applicant;
use App\Models\Guardian;
use App\Models\User;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppBatch;
use App\Models\WhatsAppConsent;
use App\Models\WhatsAppMessage;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;

/**
 * The line every automatic message stands in, and the only way out of it.
 *
 *   prepare()  puts one message in the line, or says why this person gets none
 *   run()      sends what is due (artisan whatsapp:work, every two minutes)
 *
 * In the moment a message leaves, everything is asked again: is it still true,
 * does the person still agree, is it a decent hour, is there room in Meta's
 * daily limit. A message is taken out of the line before it is handed to Meta,
 * so two runs can never send the same one, and one that Meta did not answer
 * for is never sent again by itself.
 */
class Outbox
{
    /** Older than this in the line, a message has lost its meaning. */
    public const STALE_DAYS = 3;

    public const TRIES = 5;

    public function __construct(protected Facts $facts)
    {
    }

    /**
     * @param  array{subject?: int, student?: ?int, about?: array, once: string, batch?: ?WhatsAppBatch, after?: ?CarbonInterface}  $m
     * @return WhatsAppMessage|string|null the message; why there is none; null when it was prepared before
     */
    public function prepare(string $kind, Guardian|Applicant|User $person, array $m): WhatsAppMessage|string|null
    {
        if (WhatsAppMessage::where('once', $m['once'])->exists()) {
            return null;
        }
        $answer = WhatsAppConsent::of($person);
        if ($why = $this->unwilling($answer)) {
            return $why;
        }

        $batch = $m['batch'] ?? null;
        $message = new WhatsAppMessage([
            'direction' => 'out', 'kind' => $kind, 'subject_id' => $m['subject'] ?? 0,
            'person_type' => WhatsAppConsent::type($person), 'person_id' => $person->id, 'student_id' => $m['student'] ?? null,
            'batch_id' => $batch?->id, 'once' => $m['once'], 'about' => $m['about'] ?? [],
            'language' => WhatsAppAccount::current()->languageFor($kind, $answer->language), 'number' => $answer->number,
            'body' => '', 'send_after' => $m['after'] ?? null,
            'status' => $batch?->status === WhatsAppBatch::CHECK ? WhatsAppMessage::CHECK : WhatsAppMessage::WAITING,
        ]);
        $written = $this->write($message);
        if (is_string($written)) {
            return $written;
        }

        try {
            $message->save();
        } catch (UniqueConstraintViolationException) {
            return null; // another run was a moment quicker
        }

        return $message;
    }

    /** Fills in the words as they would be now. @return list<string>|string the values, or why there is nothing to say */
    public function write(WhatsAppMessage $m): array|string
    {
        if (! $m->language) {
            return __('Its text is not approved by Meta.');
        }
        $facts = $this->facts->of($m);
        if (isset($facts['skip'])) {
            return $facts['skip'];
        }
        $values = array_map(Texts::clean(...), $facts['values']);
        $m->fill(['body' => Texts::fill($m->kind, $m->language, $values), 'template' => Texts::name($m->kind)]);

        return $values;
    }

    /** Why this person is not written to, or null. */
    public function unwilling(?WhatsAppConsent $answer): ?string
    {
        return match (true) {
            ! $answer => __('Has not said yes to WhatsApp messages.'),
            ! $answer->agreed => __('Does not want WhatsApp messages.'),
            ! $answer->number => __('No mobile number that WhatsApp can use.'),
            default => null,
        };
    }

    /**
     * Send what is due.
     *
     * @return array{sent: int, skipped: int, failed: int, left: int, why: ?string}
     */
    public function run(?CarbonInterface $now = null, ?int $most = null, int $seconds = 90): array
    {
        $now ??= now();
        $done = ['sent' => 0, 'skipped' => 0, 'failed' => 0, 'left' => 0, 'why' => null];
        $account = WhatsAppAccount::current();
        $until = microtime(true) + $seconds;
        $most ??= (int) config('whatsapp.per_run');

        // Taken out of the line, and the run died before Meta answered.
        WhatsAppMessage::where('status', WhatsAppMessage::SENDING)->where('updated_at', '<', $now->copy()->subMinutes(10))
            ->update(['status' => WhatsAppMessage::UNSURE, 'error' => __('The system was interrupted while sending it, so it may or may not have gone.')]);

        $due = fn () => WhatsAppMessage::where('status', WhatsAppMessage::WAITING)
            ->where(fn ($q) => $q->whereNull('send_after')->orWhere('send_after', '<=', $now));
        $stop = function (string $why) use (&$done, $due) {
            $done['why'] = $why;
            $done['left'] = $due()->count();

            return $done;
        };

        if (! $account->ready()) {
            return $stop($account->trouble() ?? __('WhatsApp is switched off.'));
        }
        if ($why = self::closedNow($account, $now)) {
            return $stop($why);
        }

        $reached = $this->reachedToday($now);
        $limit = $account->dailyLimit();
        $meta = new Meta($account);
        $this->facts->forget();

        // One person's own news (a payment, an answer) before the long lists.
        foreach ($due()->orderByRaw('batch_id is not null')->orderBy('id')->limit($most)->pluck('id') as $id) {
            if (microtime(true) > $until) {
                break;
            }
            $m = WhatsAppMessage::find($id);
            if (! $m) {
                continue;
            }
            if (! isset($reached[$m->number]) && count($reached) >= $limit) {
                return $stop(__('Meta\'s limit of :n people a day is reached. The rest goes tomorrow.', ['n' => $limit]));
            }

            // Out of the line first: whoever changes the row is the one who sends.
            $mine = WhatsAppMessage::whereKey($id)->where('status', WhatsAppMessage::WAITING)
                ->update(['status' => WhatsAppMessage::SENDING, 'tries' => $m->tries + 1, 'updated_at' => now()]);
            if ($mine !== 1) {
                continue;
            }

            $m->refresh();
            $result = $this->sendOne($m, $account, $meta, $now);
            if ($result === 'stop') {
                return $stop((string) $account->trouble());
            }
            $done[$result]++;
            if ($result === 'sent') {
                $reached[$m->number] = true;
                usleep(WhatsAppAccount::practice() || app()->runningUnitTests() ? 0 : 150000);
            }
        }
        $done['left'] = $due()->count();

        return $done;
    }

    /** @return string sent | skipped | failed | stop */
    protected function sendOne(WhatsAppMessage $m, WhatsAppAccount $account, Meta $meta, CarbonInterface $now): string
    {
        try {
            $since = $m->send_after?->gt($m->created_at) ? $m->send_after : $m->created_at;
            $person = $m->person();
            $answer = WhatsAppConsent::of($person);
            // They may have given another number or language since.
            $m->fill(['language' => $account->languageFor($m->kind, $answer->language ?? 'en'), 'number' => $answer->number ?? $m->number]);
            $written = match (true) {
                $m->tries <= 1 && $since->lt($now->copy()->subDays(self::STALE_DAYS)) => __('Waited too long, so it was not sent any more.'),
                ! $account->uses($m->kind) => __('This kind of message was switched off, or its text is not approved.'),
                $person === null => __('This person is no longer in the system.'),
                default => $this->unwilling($answer) ?? $this->write($m),
            };
        } catch (\Throwable $e) {
            // Nothing was handed to Meta, so it can wait for the next run.
            Log::error('WhatsApp message could not be written', ['id' => $m->id, 'kind' => $m->kind, 'error' => $e->getMessage(), 'at' => basename($e->getFile()).':'.$e->getLine()]);
            $this->later($m, 'system', __('The system could not work out this message.'));

            return 'failed';
        }
        if (is_string($written)) {
            $m->fill(['status' => WhatsAppMessage::SKIPPED, 'error' => mb_substr($written, 0, 500)])->save();

            return 'skipped';
        }
        $m->save();

        if (WhatsAppAccount::practice()) {
            $m->update(['status' => WhatsAppMessage::SENT, 'sent_at' => now(), 'wamid' => 'practice-'.$m->id, 'error' => __('Practice system: nothing was really sent.')]);

            return 'sent';
        }

        $answer = $meta->sendTemplate($m->number, $m->kind, $m->language, $written);
        if ($answer['ok']) {
            $m->update(['status' => WhatsAppMessage::SENT, 'sent_at' => now(), 'wamid' => $answer['json']['messages'][0]['id'], 'error_code' => null, 'error' => null]);

            return 'sent';
        }

        return $this->refusedBy($m, $account, $answer['code'], $answer['words'], $answer['what']);
    }

    /** What Meta's refusal means for this message and for the others; also used when the news comes later. */
    public function refusedBy(WhatsAppMessage $m, WhatsAppAccount $account, string $code, string $words, string $what): string
    {
        // A list is one text to many people; an answer typed by the office is
        // read and typed again by a person, never by the line.
        $own = Texts::exists($m->kind) && $m->once;
        if ($what === 'unsure') {
            $m->update(['status' => WhatsAppMessage::UNSURE, 'error_code' => $code, 'error' => $words]);

            return 'failed';
        }
        if ($what === 'retry' && $own) {
            $this->later($m, $code, $words);

            return 'failed';
        }
        if ($what === 'stop') {
            // Not this message's fault: it goes back in the line.
            $m->update($own
                ? ['status' => WhatsAppMessage::WAITING, 'tries' => max(0, $m->tries - 1), 'error_code' => $code, 'error' => $words, 'wamid' => null]
                : ['status' => WhatsAppMessage::FAILED, 'error_code' => $code, 'error' => $words]);
            $account->stop($code, $words);

            return 'stop';
        }

        if ($what === 'text' && $own) {
            $account->setTemplate($m->kind, $m->language ?? 'en', ['status' => in_array($code, ['132015', '132016'], true) ? 'PAUSED' : 'UNKNOWN', 'reason' => $words]);
            $account->save();
        }
        $m->update(['status' => WhatsAppMessage::FAILED, 'error_code' => $code, 'error' => $words]);

        return 'failed';
    }

    /** Again in 5 minutes, then 20, an hour, 4 hours; then it is given up. */
    protected function later(WhatsAppMessage $m, string $code, string $words): void
    {
        $m->update($m->tries >= self::TRIES
            ? ['status' => WhatsAppMessage::FAILED, 'error_code' => $code, 'error' => $words]
            : ['status' => WhatsAppMessage::WAITING, 'error_code' => $code, 'error' => $words, 'wamid' => null,
                'send_after' => now()->addMinutes([5, 20, 60, 240][$m->tries - 1] ?? 240)]);
    }

    /** Different people the school's number wrote to in the last 24 hours. @return array<string, bool> */
    public function reachedToday(?CarbonInterface $now = null): array
    {
        return WhatsAppMessage::where('direction', 'out')->whereNotNull('wamid')
            ->where('sent_at', '>', ($now ?? now())->copy()->subDay())->distinct()->pluck('number')->mapWithKeys(fn ($n) => [$n => true])->all();
    }

    /** Nobody is written to at night. */
    public static function closedNow(WhatsAppAccount $account, CarbonInterface $now): ?string
    {
        $time = $now->format('H:i');
        if ($time < $account->setting('from') || $time >= $account->setting('until')) {
            return __('Messages go between :from and :until.', ['from' => $account->setting('from'), 'until' => $account->setting('until')]);
        }
        if ($now->isSunday() && ! $account->setting('sunday')) {
            return __('No messages on Sundays.');
        }

        return null;
    }
}
