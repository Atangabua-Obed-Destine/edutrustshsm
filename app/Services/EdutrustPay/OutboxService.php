<?php

namespace App\Services\EdutrustPay;

use App\Models\EdutrustPayOutbox;
use Carbon\Carbon;
use EdutrustPay\Contract\Canonical;
use EdutrustPay\Contract\Signer;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Queues signed pushes locally and delivers them when the network allows.
 *
 * Two jobs, deliberately separated:
 *   enqueue()  serialise, sign, store. Never touches the network.
 *   flush()    deliver what is waiting. Never rebuilds a payload.
 *
 * That separation is the whole point of an outbox here. A bursary server loses
 * power and has a phone hotspot for a few minutes a day; if reporting a month
 * required the network to be up at the moment the month closed, months would
 * simply go missing — and on the console a missing month is indistinguishable
 * from an institution that has stopped reporting.
 *
 * A RETRY SENDS THE ORIGINAL BYTES. The signature covers exactly those bytes,
 * so rebuilding on retry would produce a different document; worse, if the
 * ledger moved in between, it would be a silent restatement of a month nobody
 * meant to restate.
 *
 * And a month may be prepared again while it is on its way. The answer is then
 * about figures this outbox no longer holds, so it is not written on them: see
 * answered().
 */
class OutboxService
{
    /** Why an item is given up without a try. The settings page says it in words of its own. */
    public const NO_KEY = 'No EdutrustPay credentials configured for branch';

    /**
     * Store a signed payload for delivery.
     *
     * @param  array<string, mixed>  $payload
     */
    public function enqueue(int $branchId, array $payload, string $kind = 'report'): EdutrustPayOutbox
    {
        $json = Canonical::encode($payload);

        return EdutrustPayOutbox::updateOrCreate(
            [
                // Branch is part of the key: two campuses reporting the same
                // month are two separate schools' reports, not a duplicate.
                'branch_id' => $branchId,
                'kind' => $kind,
                'period' => $payload['period'] ?? null,
                'sequence' => $payload['sequence'] ?? 1,
            ],
            [
                'payload' => $json,
                'payload_hash' => hash('sha256', $json),
                'status' => EdutrustPayOutbox::PENDING,
                'attempts' => 0,
                'next_attempt_at' => null,
                'last_status_code' => null,
                'last_response' => null,
                'built_with' => $kind === 'report' ? PeriodReportBuilder::RULES : null,
            ]
        );
    }

    /**
     * The newest document of a kind held for a month, in any state.
     */
    public function latest(int $branchId, string $kind, string $period): ?EdutrustPayOutbox
    {
        return EdutrustPayOutbox::query()
            ->where('branch_id', $branchId)
            ->where('kind', $kind)
            ->where('period', $period)
            ->orderByDesc('sequence')
            ->first();
    }

    /** Everything but the payload, which can be large. */
    public const LIST_COLUMNS = [
        'id', 'branch_id', 'kind', 'period', 'sequence', 'status', 'attempts', 'next_attempt_at',
        'delivered_at', 'last_status_code', 'last_response', 'created_at', 'updated_at',
    ];

    /**
     * Items the console refused that still matter: those not since replaced by
     * a later version of the same month that did go through.
     *
     * The one rule for this, used by the delivery, the check-in, the settings
     * page and the doctor, so that they never give different numbers.
     *
     * @return Collection<int, EdutrustPayOutbox>
     */
    public function problems(?int $branchId = null): Collection
    {
        $deliveredUpTo = EdutrustPayOutbox::where('status', EdutrustPayOutbox::DELIVERED)
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->selectRaw('branch_id, kind, period, MAX(sequence) as seq')
            ->groupBy('branch_id', 'kind', 'period')
            ->get()
            ->mapWithKeys(fn ($row) => [$row->branch_id.'|'.$row->kind.'|'.$row->period => (int) $row->seq]);

        // A check-in has no versions: a failed one is replaced only by a check-in
        // delivered after it for the same branch, not by an older one.
        $lastCheckIn = EdutrustPayOutbox::where('kind', 'heartbeat')
            ->where('status', EdutrustPayOutbox::DELIVERED)
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->groupBy('branch_id')
            ->selectRaw('branch_id, MAX(delivered_at) as at')
            ->pluck('at', 'branch_id');

        return EdutrustPayOutbox::where('status', EdutrustPayOutbox::FAILED)
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->orderBy('id')
            ->get(self::LIST_COLUMNS)
            ->filter(fn ($row) => $row->kind === 'heartbeat'
                ? ! isset($lastCheckIn[$row->branch_id]) || Carbon::parse($lastCheckIn[$row->branch_id])->lt($row->updated_at)
                : ($deliveredUpTo[$row->branch_id.'|'.$row->kind.'|'.$row->period] ?? 0) < $row->sequence)
            ->values();
    }

    /** Put what the console refused, and still matters, back in the queue. */
    public function retryProblems(): int
    {
        return EdutrustPayOutbox::whereIn('id', $this->problems()->pluck('id'))
            ->update(['status' => EdutrustPayOutbox::PENDING, 'attempts' => 0, 'next_attempt_at' => null]);
    }

    /**
     * File a correction after the console said it already holds other figures.
     *
     * Happens when this outbox has lost its history (a restored database, a
     * reinstall) and the books differ from what was filed. Going to the next
     * sequence records it openly as a restatement; stopping here would leave the
     * console holding the old figures with only a log line to say so.
     */
    private function refileAfterConflict(EdutrustPayOutbox $item, string $body): ?EdutrustPayOutbox
    {
        $current = json_decode($body, true)['current_sequence'] ?? null;

        if (! in_array($item->kind, ['report', 'daybook', 'budget_sheet'], true) || ! is_int($current)) {
            return null;
        }

        try {
            $branchId = (int) $item->branch_id;

            $document = match ($item->kind) {
                'budget_sheet' => app(BudgetSheetExporter::class)->document($branchId, $item->period, $current + 1),
                'daybook' => app(DaybookExporter::class)->document($branchId, $item->period, $current + 1),
                default => app(PeriodReportBuilder::class)->build($branchId, $item->period, $current + 1),
            };

            // A system set up again from nothing has an empty month where the
            // console has the real one. What the console has stands.
            if ($document === null || RecordsBehind::none($item->kind, $document)) {
                return null;
            }

            return $this->enqueue($branchId, $document, $item->kind);
        } catch (\Throwable $e) {
            Log::error('EdutrustPay could not refile a conflicting month.', [
                'period' => $item->period,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Attempt delivery of everything that is due.
     *
     * @param  ?int  $seconds  stop taking new items after this long; the rest wait for the next delivery
     * @return array{attempted: int, delivered: int, deferred: int, failed: int}
     */
    public function flush(?int $limit = null, ?int $seconds = null): array
    {
        $until = $seconds === null ? null : microtime(true) + $seconds;
        $result = ['attempted' => 0, 'delivered' => 0, 'deferred' => 0, 'failed' => 0];

        // One at a time: a year of daybooks is too much to hold at once.
        $due = EdutrustPayOutbox::due()->when($limit, fn ($q) => $q->limit($limit))->pluck('id');

        // Each branch has its own console address and key.
        $held = [];

        foreach ($due as $id) {
            if ($until !== null && microtime(true) >= $until) {
                break;
            }

            if (! ($item = EdutrustPayOutbox::find($id)) || isset($held[$item->branch_id])) {
                continue;
            }

            $result['attempted']++;

            $outcome = $this->deliver($item);
            $result[$outcome]++;

            // One dead network means the rest will fail too. Leave them rather
            // than burning every item's attempt count on the same outage.
            if ($outcome === 'deferred' && (new ConsoleAnswer($item->last_status_code, (string) $item->last_response))->holdsTheRest()) {
                $held[$item->branch_id] = true;
            }
        }

        return $result;
    }

    /**
     * @return 'delivered'|'deferred'|'failed'
     */
    public function deliver(EdutrustPayOutbox $item): string
    {
        $settings = app(SettingsResolver::class)->forBranch((int) $item->branch_id);

        if ($settings === null) {
            $item->forceFill([
                'status' => EdutrustPayOutbox::FAILED,
                // What the console said before is not why.
                'last_status_code' => null,
                'last_response' => self::NO_KEY.' '.$item->branch_id.'.',
            ])->save();

            return 'failed';
        }

        $endpoint = rtrim($settings['endpoint'], '/');
        $path = match ($item->kind) {
            'heartbeat' => '/api/v1/heartbeat',
            'daybook' => '/api/v1/daybook',
            'budget_sheet' => '/api/v1/budget-sheet',
            default => '/api/v1/reports',
        };

        $timestamp = gmdate('Y-m-d\TH:i:s\Z');
        $signature = Signer::signRaw($item->payload, $timestamp, $settings['secret']);

        $item->increment('attempts');

        try {
            $response = Http::withHeaders([
                'X-Edutrust-Key-Id' => $settings['key_id'],
                'X-Edutrust-Timestamp' => $timestamp,
                'X-Edutrust-Signature' => $signature,
                'Accept' => 'application/json',
            ])
                ->withBody($item->payload, 'application/json')
                ->timeout((int) config('edutrustpay.timeout', 30))
                ->post($endpoint.$path);
        } catch (\Throwable $e) {
            // No network at all. Not a failure of the report — try again later.
            return $this->defer($item, null, $e->getMessage());
        }

        $status = $response->status();
        $body = (string) $response->body();
        $answer = new ConsoleAnswer($status, $body);

        /*
         * 202 accepted, 200 already had it. Both mean the far end is holding
         * this month, which is all that matters — a duplicate is the expected
         * outcome of a retry that succeeded the first time and lost the reply.
         * Only in the console's own words: see ConsoleAnswer.
         */
        if ($answer->received($item->kind)) {
            $this->answered($item, [
                'status' => EdutrustPayOutbox::DELIVERED,
                'delivered_at' => now(),
                'last_status_code' => $status,
                'last_response' => mb_substr($body, 0, 2000),
            ]);

            return 'delivered';
        }

        /*
         * Switched off on the console, for as long as the body wants. The month
         * itself is good: it waits, without counting the tries, and the next
         * delivery asks again.
         */
        if ($answer->switchedOff()) {
            $this->answered($item, [
                'attempts' => $item->attempts - 1,
                'next_attempt_at' => null,
                'last_status_code' => $status,
                'last_response' => mb_substr($body, 0, 2000),
            ]);

            return 'deferred';
        }

        /*
         * 4xx means this payload will never be accepted, however many times it
         * is sent: a bad signature, an unsupported contract version, a sequence
         * conflict. Retrying is pointless and would bury the real problem under
         * attempt counts, so it stops and stays visible.
         *
         * 409 is one exception: this month was already filed with different
         * figures at the same sequence, so it is refiled at the next sequence.
         * 408 and 429 are the other: too slow, or too many in one minute. Nothing
         * is wrong with the payload, so it waits for the next delivery.
         */
        if ($answer->refused()) {
            if (! $this->answered($item, [
                'status' => EdutrustPayOutbox::FAILED,
                'last_status_code' => $status,
                'last_response' => mb_substr($body, 0, 2000),
            ])) {
                return 'deferred';
            }

            Log::warning('EdutrustPay rejected a push and it will not be retried.', [
                'outbox_id' => $item->id,
                'period' => $item->period,
                'status' => $status,
                'response' => mb_substr($body, 0, 500),
            ]);

            if ($status === 409 && ($next = $this->refileAfterConflict($item, $body))) {
                return $this->deliver($next);
            }

            return 'failed';
        }

        // 5xx, a web page, or anything else: probably temporary.
        return $this->defer($item, $status, $body);
    }

    /**
     * Write down what came of a delivery, if the row still holds what was sent.
     *
     * When the month was prepared again meanwhile, the row holds figures that
     * no console has seen: it stays waiting, as it was queued. The next delivery
     * sends it, and what the console had just accepted makes it the next version.
     *
     * @param  array<string, mixed>  $outcome
     * @return bool whether the row still holds what was sent
     */
    private function answered(EdutrustPayOutbox $item, array $outcome): bool
    {
        // flush() reads the answer from the item, whatever became of its row.
        $item->forceFill($outcome);

        $asSent = fn () => EdutrustPayOutbox::whereKey($item->id)->where('payload_hash', $item->payload_hash);
        $asSent()->update($outcome);

        // Asked again: MySQL counts a row that already said the same as not updated.
        return $asSent()->exists();
    }

    /**
     * Schedule another attempt, or give up once the backoff is exhausted.
     *
     * Only the console itself can make it give up, by failing on it each time.
     * While nothing answers, or something on the way does, that is no refusal:
     * the try is not counted, and it waits for the next delivery, however long.
     *
     * @return 'deferred'|'failed'
     */
    private function defer(EdutrustPayOutbox $item, ?int $status, string $message): string
    {
        if (! (new ConsoleAnswer($status, $message))->failedOnIt()) {
            $this->answered($item, [
                'attempts' => $item->attempts - 1,
                'next_attempt_at' => null,
                'last_status_code' => $status,
                'last_response' => mb_substr($message, 0, 2000),
            ]);

            return 'deferred';
        }

        $max = (int) config('edutrustpay.max_attempts', 12);

        if ($item->attempts >= $max) {
            if (! $this->answered($item, [
                'status' => EdutrustPayOutbox::FAILED,
                'last_status_code' => $status,
                'last_response' => mb_substr($message, 0, 2000),
            ])) {
                return 'deferred';
            }

            Log::error('EdutrustPay push gave up after repeated failures.', [
                'outbox_id' => $item->id,
                'period' => $item->period,
                'attempts' => $item->attempts,
            ]);

            return 'failed';
        }

        $schedule = (array) config('edutrustpay.backoff_minutes', [1, 5, 15, 60, 240, 720]);
        $minutes = $schedule[min($item->attempts - 1, count($schedule) - 1)] ?? end($schedule);

        $this->answered($item, [
            'next_attempt_at' => now()->addMinutes($minutes),
            'last_status_code' => $status,
            'last_response' => mb_substr($message, 0, 2000),
        ]);

        return 'deferred';
    }
}
