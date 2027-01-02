<?php

namespace App\Services;

use App\Models\FiscalYear;
use App\Models\GceBoardPayment;
use App\Models\GceCandidate;
use App\Models\GcePayment;
use App\Models\GceRegistrationSession;
use App\Models\PaymentAccount;
use App\Models\PaymentAccountTransaction;
use App\Models\User;
use App\Services\Accounting\Concerns\PostsJournalEntries;
use App\Services\Accounting\SupplierPayables;
use App\Support\ClosedMonth;
use App\Support\GceCentre;
use App\Support\NextNumber;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * GCE money: every rule in one place (2027-01-01).
 *
 * The ledger
 *   take a payment    debit the cash box or bank; credit the Board's money
 *                     (held for the Board, class 4) and the school's service
 *                     charge (income, class 7)
 *   give money back   the mirror of a payment
 *   pay the Board     debit the Board's money, credit the cash box or bank
 *   reverse           the reversing entry, dated today, with a reason
 *
 * How a payment splits
 *   The Board's money first, until the entry's Board lines are covered; only
 *   then the service charge. Shown in the review before anything posts.
 *
 * What is held for the Board
 *   Of a series: its Board parts taken, less those given back, less what was
 *   paid over. Never below zero: a reversal or refund that would take it below
 *   is refused, because that money has already gone to the Board.
 *
 * Carried over
 *   Amounts typed as "paid" before payments were recorded one by one. They
 *   may be in the books already as other income, so they are never posted:
 *   the accountant settles each one and marks it so.
 */
class GceMoney
{
    use PostsJournalEntries;

    private const CENT = 0.005;

    public function __construct(private PaymentAccountService $books, private SupplierPayables $payables)
    {
    }

    /**
     * Take money for an entry.
     *
     * @param  array{amount: mixed, payment_date: string, payment_method?: ?string, reference?: ?string, payment_account_id: mixed, note?: ?string}  $data
     */
    public function take(GceCandidate $candidate, array $data, User $by): GcePayment
    {
        $amount = round((float) ($data['amount'] ?? 0), 2);
        if ($amount <= 0) {
            throw new RuntimeException(__('A payment has to be for more than zero.'));
        }
        $date = $this->dateOf($data['payment_date'] ?? null);

        return DB::transaction(function () use ($candidate, $data, $by, $amount, $date) {
            // Two people taking money for one candidate: the second counts the first.
            [$candidate, $session] = $this->lockEntry($candidate->id);

            if ($candidate->status === 'withdrawn') {
                throw new RuntimeException(__('This entry is withdrawn, so no money can be taken for it.'));
            }

            $paid = $this->paidOn($candidate);
            $left = round((float) $candidate->fee_amount - $paid['total'], 2);
            if ($amount - $left > self::CENT) {
                throw new RuntimeException($left > 0
                    ? __('Only :left is left to pay for this entry.', ['left' => format_amount($left)])
                    : __('This entry is already fully paid.'));
            }

            $boardLeft = round($candidate->boardDue() - $paid['board'], 2);
            if ($boardLeft >= 0) {
                $board = min($amount, $boardLeft);
            } else {
                // Subjects were dropped after the Board's part was paid: what
                // is no longer the Board's moves to the service charge with
                // this payment, as far as it went through the books and is
                // still held (never below zero).
                $posted = $this->paidOn($candidate, posted: true)['board'];
                $board = -max(0.0, min(-$boardLeft, $posted, $this->held($session)));
            }
            $service = round($amount - $board, 2);

            [$box, $cash] = $this->box($data, $data['payment_method'] ?? null);
            $accounts = $this->accounts($service > 0);

            $payment = GcePayment::create([
                'branch_id' => $candidate->branch_id,
                'gce_candidate_id' => $candidate->id,
                'kind' => 'payment',
                'receipt_number' => $this->nextNumber('GCE-', 'receipt:GCE'),
                'amount' => $amount,
                'board_part' => $board,
                'service_part' => $service,
                'payment_date' => $date,
                'payment_method' => trim((string) ($data['payment_method'] ?? '')) ?: null,
                'reference' => trim((string) ($data['reference'] ?? '')) ?: null,
                'payment_account_id' => $box->id,
                'note' => trim((string) ($data['note'] ?? '')) ?: null,
                'taken_by' => $by->id,
            ]);

            $words = __('GCE entry :number - :name', ['number' => $candidate->candidate_number, 'name' => $candidate->person_name]);
            $entry = $this->postEntry($date, __('GCE payment').' '.$payment->receipt_number.' - '.$words, 'gce_payment', $payment->id, [
                [$cash->id, $amount, 0, $words],
                $board >= 0
                    ? [$accounts['board']->id, 0, $board, __('Held for the GCE Board')]
                    : [$accounts['board']->id, -$board, 0, __('No longer owed to the Board: moved to the service charge')],
                [$accounts['service']?->id, 0, $service, __('School service charge')],
            ], $by->id, false);
            $payment->forceFill(['journal_entry_id' => $entry->id])->save();

            $this->books->credit($box, $amount, [
                'transaction_date' => $date,
                'title' => __('GCE payment').' - '.$candidate->person_name,
                'description' => $words,
                'reference_type' => PaymentAccountTransaction::REF_GCE_PAYMENT,
                'reference_id' => $payment->id,
                'payment_method' => $payment->payment_method,
                'payment_reference' => $payment->receipt_number,
                'created_by' => $by->id,
            ]);

            $this->keepPaid($candidate);

            return $payment;
        });
    }

    /**
     * Give money back: subjects dropped, or the entry withdrawn. The person
     * decides how much of the Board's money and of the service charge, and
     * says why.
     *
     * @param  array{board_part: mixed, service_part: mixed, payment_date: string, payment_method?: ?string, reference?: ?string, payment_account_id: mixed, reason: ?string}  $data
     */
    public function refund(GceCandidate $candidate, array $data, User $by): GcePayment
    {
        $board = round((float) ($data['board_part'] ?? 0), 2);
        $service = round((float) ($data['service_part'] ?? 0), 2);
        $amount = round($board + $service, 2);
        $reason = trim((string) ($data['reason'] ?? ''));
        if ($board < 0 || $service < 0 || $amount <= 0) {
            throw new RuntimeException(__('Say how much is given back.'));
        }
        if ($reason === '') {
            throw new RuntimeException(__('Say why the money is given back.'));
        }
        $date = $this->dateOf($data['payment_date'] ?? null);

        return DB::transaction(function () use ($candidate, $data, $by, $board, $service, $amount, $reason, $date) {
            // Both locks before anything is read: a payment to the Board at
            // the same moment must see this refund, or this refund the payment.
            [$candidate, $session] = $this->lockEntry($candidate->id);

            $paid = $this->paidOn($candidate, posted: true);
            $owed = $candidate->status === 'withdrawn' ? 0.0 : (float) $candidate->fee_amount;
            $over = round($this->paidOn($candidate)['total'] - $owed, 2);
            if ($amount - $over > self::CENT) {
                throw new RuntimeException($over > 0
                    ? __('Only :over has been paid beyond what this entry owes.', ['over' => format_amount($over)])
                    : __('Nothing has been paid beyond what this entry owes.'));
            }
            // An entry still standing gives back only what each part was paid
            // beyond what it owes, so no Board money is left held that the
            // Board is not owed, and no service charge goes missing.
            if ($candidate->status !== 'withdrawn') {
                $all = $this->paidOn($candidate);
                $boardOver = max(0.0, round($all['board'] - $candidate->boardDue(), 2));
                $serviceOver = max(0.0, round($all['service'] - $candidate->serviceDue(), 2));
                if ($board - $boardOver > self::CENT || $service - $serviceOver > self::CENT) {
                    throw new RuntimeException(__('Of what was paid beyond what the entry owes, :board is the Board\'s money and :service the service charge. Give each back from its own part.', [
                        'board' => format_amount($boardOver), 'service' => format_amount($serviceOver),
                    ]));
                }
            }
            if ($board - $paid['board'] > self::CENT || $service - $paid['service'] > self::CENT) {
                throw new RuntimeException(__('More is given back than was taken and posted (Board :board, service charge :service).', [
                    'board' => format_amount($paid['board']), 'service' => format_amount($paid['service']),
                ]));
            }
            $held = $this->held($session);
            if ($board - $held > self::CENT) {
                throw new RuntimeException(__('Only :held of the Board\'s money for this series is still held: the rest has been paid to the Board. Recover it from the Board first, or give back from the service charge.', [
                    'held' => format_amount($held),
                ]));
            }

            [$box, $cash] = $this->box($data, $data['payment_method'] ?? null);
            if (bccomp((string) $box->current_balance, (string) $amount, 2) < 0) {
                throw new RuntimeException(__('There is not enough in :account to pay this (:balance available).',
                    ['account' => $box->title, 'balance' => format_amount($box->current_balance)]));
            }
            $accounts = $this->accounts($service > 0);

            $refund = GcePayment::create([
                'branch_id' => $candidate->branch_id,
                'gce_candidate_id' => $candidate->id,
                'kind' => 'refund',
                'receipt_number' => $this->nextNumber('GCER-', 'receipt:GCER'),
                'amount' => $amount,
                'board_part' => $board,
                'service_part' => $service,
                'payment_date' => $date,
                'payment_method' => trim((string) ($data['payment_method'] ?? '')) ?: null,
                'reference' => trim((string) ($data['reference'] ?? '')) ?: null,
                'payment_account_id' => $box->id,
                'note' => $reason,
                'taken_by' => $by->id,
            ]);

            $words = __('GCE refund - :name (:reason)', ['name' => $candidate->person_name, 'reason' => $reason]);
            $entry = $this->postEntry($date, $refund->receipt_number.' '.$words, 'gce_payment', $refund->id, [
                [$accounts['board']->id, $board, 0, __('Given back from the Board\'s money')],
                [$accounts['service']?->id, $service, 0, __('Service charge given back')],
                [$cash->id, 0, $amount, $words],
            ], $by->id, false);
            $refund->forceFill(['journal_entry_id' => $entry->id])->save();

            $this->books->debit($box, $amount, [
                'transaction_date' => $date,
                'title' => __('GCE refund').' - '.$candidate->person_name,
                'description' => $words,
                'reference_type' => PaymentAccountTransaction::REF_GCE_PAYMENT,
                'reference_id' => $refund->id,
                'payment_method' => $refund->payment_method,
                'payment_reference' => $refund->receipt_number,
                'created_by' => $by->id,
            ]);

            $this->keepPaid($candidate);

            return $refund;
        });
    }

    /**
     * What of an entry's Board money is no longer the Board's and is owed to
     * the service charge instead: the smallest of the Board excess, the
     * service shortfall, what went through the books and what is still held.
     */
    public function movable(GceCandidate $candidate, ?GceRegistrationSession $session = null): float
    {
        $candidate->loadMissing('feeLines');
        $all = $this->paidOn($candidate);
        $boardOver = round($all['board'] - $candidate->boardDue(), 2);
        $serviceShort = round($candidate->serviceDue() - $all['service'], 2);
        if ($boardOver <= self::CENT || $serviceShort <= self::CENT) {
            return 0.0;
        }
        $posted = $this->paidOn($candidate, posted: true)['board'];
        $held = $this->held($session ?? $candidate->registrationSession);

        return round(max(0.0, min($boardOver, $serviceShort, $posted, $held)), 2);
    }

    /**
     * Move Board money the entry no longer owes the Board to the service
     * charge it still owes, when no further payment will come to carry it
     * (the entry is paid up). No cash moves: debit the Board's money, credit
     * the service charge. Kept as a payment of nothing, so it is reversed
     * like any other.
     */
    public function moveToService(GceCandidate $candidate, ?string $reason, User $by): GcePayment
    {
        $reason = trim((string) $reason);
        if ($reason === '') {
            throw new RuntimeException(__('Say why the money is moved.'));
        }
        $date = $this->dateOf(now()->toDateString());

        return DB::transaction(function () use ($candidate, $reason, $by, $date) {
            [$candidate, $session] = $this->lockEntry($candidate->id);
            $amount = $this->movable($candidate, $session);
            if ($amount <= self::CENT) {
                throw new RuntimeException(__('Nothing of the Board\'s money on this entry is owed to the service charge.'));
            }
            $accounts = $this->accounts(true);

            $move = GcePayment::create([
                'branch_id' => $candidate->branch_id,
                'gce_candidate_id' => $candidate->id,
                'kind' => 'payment',
                'receipt_number' => $this->nextNumber('GCEM-', 'receipt:GCEM'),
                'amount' => 0,
                'board_part' => -$amount,
                'service_part' => $amount,
                'payment_date' => $date,
                'note' => $reason,
                'taken_by' => $by->id,
            ]);

            $words = __('GCE entry :number - :name', ['number' => $candidate->candidate_number, 'name' => $candidate->person_name]);
            $entry = $this->postEntry($date, $move->receipt_number.' '.__('Moved to the service charge').' - '.$words, 'gce_payment', $move->id, [
                [$accounts['board']->id, $amount, 0, __('No longer owed to the Board: moved to the service charge')],
                [$accounts['service']->id, 0, $amount, __('School service charge')],
            ], $by->id, false);
            $move->forceFill(['journal_entry_id' => $entry->id])->save();

            return $move;
        });
    }

    /** Take back a payment or a refund, with a reason. Its entry is reversed today; it is never changed. */
    public function reverse(GcePayment $payment, ?string $reason, User $by): GcePayment
    {
        $reason = trim((string) $reason);
        if ($reason === '') {
            throw new RuntimeException(__('Say why it is reversed.'));
        }

        return DB::transaction(function () use ($payment, $reason, $by) {
            $payment = GcePayment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($payment->isReversed()) {
                throw new RuntimeException(__('That has already been reversed.'));
            }
            [$candidate, $session] = $this->lockEntry($payment->gce_candidate_id);

            if (! $payment->carried_over) {
                // What is left on the entry, without this one, never below
                // zero in either part: a refund made from this payment is
                // reversed first.
                $left = $this->paidOn($candidate, posted: true);
                $sign = $payment->kind === 'refund' ? -1 : 1;
                if (round($left['board'] - $sign * (float) $payment->board_part, 2) < -self::CENT
                    || round($left['service'] - $sign * (float) $payment->service_part, 2) < -self::CENT) {
                    $refund = GcePayment::where('gce_candidate_id', $candidate->id)->where('kind', 'refund')->whereNull('reversed_at')->value('receipt_number');
                    // Otherwise a later payment leans on this one: one that moved its Board money to the service charge.
                    $later = GcePayment::where('gce_candidate_id', $candidate->id)->whereKeyNot($payment->id)->where('kind', 'payment')
                        ->whereNull('reversed_at')->where('carried_over', false)->where('board_part', '<', 0)->latest('id')->value('receipt_number');
                    throw new RuntimeException(match (true) {
                        (bool) $refund => __('Money was given back from this entry (:receipt). Reverse that refund first.', ['receipt' => $refund]),
                        (bool) $later => __('A later payment (:receipt) moved part of this to the service charge. Reverse that one first.', ['receipt' => $later]),
                        default => __('Reversing this would leave the entry below nothing paid.'),
                    });
                }
                // A payment taken back takes its Board part out of what is held.
                if ($payment->kind === 'payment' && (float) $payment->board_part - $this->held($session) > self::CENT) {
                    throw new RuntimeException(__('The Board has already been paid this money (:held still held for the series). Recover it from the Board before reversing this payment.', [
                        'held' => format_amount($this->held($session)),
                    ]));
                }
                if ($entry = $payment->journal_entry_id ? \App\Models\JournalEntry::find($payment->journal_entry_id) : null) {
                    $reversal = $this->postReversal($entry, now()->toDateString(), $this->reversalWords($entry, $reason), $by->id);
                    $payment->reversal_journal_entry_id = $reversal->id;
                }
                $this->books->reverseFor(PaymentAccountTransaction::REF_GCE_PAYMENT, $payment->id);
            }

            $payment->forceFill([
                'reversed_at' => now(), 'reversed_by' => $by->id, 'reversal_reason' => $reason,
            ])->save();

            $this->keepPaid($candidate);

            return $payment;
        });
    }

    /**
     * Pay the Board's money over: to the Board when the school is a centre,
     * to the centre it enters its pupils through when it is not.
     *
     * @param  array{amount: mixed, payee: ?string, payment_date: string, payment_method?: ?string, reference?: ?string, payment_account_id: mixed, note?: ?string}  $data
     */
    public function payBoard(GceRegistrationSession $session, array $data, User $by): GceBoardPayment
    {
        $amount = round((float) ($data['amount'] ?? 0), 2);
        $payee = trim((string) ($data['payee'] ?? ''));
        if ($amount <= 0) {
            throw new RuntimeException(__('A payment has to be for more than zero.'));
        }
        if ($payee === '') {
            throw new RuntimeException(__('Say who the money is paid to.'));
        }
        $date = $this->dateOf($data['payment_date'] ?? null);

        return DB::transaction(function () use ($session, $data, $by, $amount, $payee, $date) {
            $session = GceRegistrationSession::whereKey($session->id)->lockForUpdate()->firstOrFail();
            $held = $this->held($session);
            if ($amount - $held > self::CENT) {
                throw new RuntimeException(__('Only :held of the Board\'s money is held for this series.', ['held' => format_amount($held)]));
            }

            [$box, $cash] = $this->box($data, $data['payment_method'] ?? null);
            if (bccomp((string) $box->current_balance, (string) $amount, 2) < 0) {
                throw new RuntimeException(__('There is not enough in :account to pay this (:balance available).',
                    ['account' => $box->title, 'balance' => format_amount($box->current_balance)]));
            }
            $accounts = $this->accounts(false);

            $paid = GceBoardPayment::create([
                'branch_id' => $session->branch_id,
                'gce_registration_session_id' => $session->id,
                'number' => $this->nextNumber('GCEB-', 'receipt:GCEB'),
                'payee' => $payee,
                'amount' => $amount,
                'payment_date' => $date,
                'payment_method' => trim((string) ($data['payment_method'] ?? '')) ?: null,
                'reference' => trim((string) ($data['reference'] ?? '')) ?: null,
                'payment_account_id' => $box->id,
                'note' => trim((string) ($data['note'] ?? '')) ?: null,
                'created_by' => $by->id,
            ]);

            $words = __('GCE money for :series paid to :payee', ['series' => $session->name, 'payee' => $payee]);
            $entry = $this->postEntry($date, $paid->number.' '.$words, 'gce_board_payment', $paid->id, [
                [$accounts['board']->id, $amount, 0, $words],
                [$cash->id, 0, $amount, $words],
            ], $by->id, false);
            $paid->forceFill(['journal_entry_id' => $entry->id])->save();

            $this->books->debit($box, $amount, [
                'transaction_date' => $date,
                'title' => __('GCE money paid to :payee', ['payee' => $payee]),
                'description' => $words,
                'reference_type' => PaymentAccountTransaction::REF_GCE_BOARD,
                'reference_id' => $paid->id,
                'payment_method' => $paid->payment_method,
                'payment_reference' => $paid->reference ?: $paid->number,
                'created_by' => $by->id,
            ]);

            return $paid;
        });
    }

    public function reverseBoard(GceBoardPayment $paid, ?string $reason, User $by): GceBoardPayment
    {
        $reason = trim((string) $reason);
        if ($reason === '') {
            throw new RuntimeException(__('Say why it is reversed.'));
        }

        return DB::transaction(function () use ($paid, $reason, $by) {
            $paid = GceBoardPayment::whereKey($paid->id)->lockForUpdate()->firstOrFail();
            if ($paid->isReversed()) {
                throw new RuntimeException(__('That has already been reversed.'));
            }
            $entry = \App\Models\JournalEntry::find($paid->journal_entry_id);
            $reversal = $entry ? $this->postReversal($entry, now()->toDateString(), $this->reversalWords($entry, $reason), $by->id) : null;
            $this->books->reverseFor(PaymentAccountTransaction::REF_GCE_BOARD, $paid->id);

            $paid->forceFill([
                'reversed_at' => now(), 'reversed_by' => $by->id, 'reversal_reason' => $reason,
                'reversal_journal_entry_id' => $reversal?->id,
            ])->save();

            return $paid;
        });
    }

    /** The accountant has dealt with an amount carried over from before. */
    public function settle(GcePayment $payment, User $by): void
    {
        if (! $payment->carried_over || $payment->settled_at) {
            return;
        }
        $payment->forceFill(['settled_at' => now(), 'settled_by' => $by->id])->save();
    }

    /**
     * Lock an entry, then its series, before anything is read plainly. On
     * MariaDB the first plain read of a transaction fixes what it sees, so a
     * read before the series lock would miss a payment to the Board made at
     * the same moment. Always entry then series, as in reverse().
     *
     * @return array{0: GceCandidate, 1: GceRegistrationSession}
     */
    private function lockEntry(int $id): array
    {
        $candidate = GceCandidate::whereKey($id)->lockForUpdate()->firstOrFail();
        $session = GceRegistrationSession::whereKey($candidate->gce_registration_session_id)->lockForUpdate()->firstOrFail();
        $candidate->load('feeLines');

        return [$candidate, $session];
    }

    /** The Board's money still held for a series: taken, less given back, less paid over. Posted money only. */
    public function held(GceRegistrationSession $session): float
    {
        $in = (float) GcePayment::query()
            ->whereHas('candidate', fn ($q) => $q->where('gce_registration_session_id', $session->id))
            ->whereNull('reversed_at')->where('carried_over', false)
            ->selectRaw("COALESCE(SUM(CASE WHEN kind = 'refund' THEN -board_part ELSE board_part END), 0) as n")
            ->value('n');
        $out = (float) GceBoardPayment::where('gce_registration_session_id', $session->id)
            ->whereNull('reversed_at')->sum('amount');

        return round($in - $out, 2);
    }

    /** The payee offered: the Board when the school is a centre, else the centre it enters through. */
    public function payeeFor(GceRegistrationSession $session): string
    {
        if (GceCentre::enabled()) {
            return __('GCE Board');
        }

        return trim(($session->centre_name ?: __('Registering centre')).($session->centre_number ? ' ('.$session->centre_number.')' : ''));
    }

    /**
     * What has been paid on an entry: in all, the Board's part, the service
     * charge. With $posted, only what went through the books.
     *
     * @return array{total: float, board: float, service: float}
     */
    public function paidOn(GceCandidate $candidate, bool $posted = false): array
    {
        $rows = GcePayment::where('gce_candidate_id', $candidate->id)->whereNull('reversed_at')
            ->when($posted, fn ($q) => $q->where('carried_over', false))->get();
        $sum = fn (string $field) => round($rows->sum(fn ($p) => ($p->kind === 'refund' ? -1 : 1) * (float) $p->{$field}), 2);

        return ['total' => $sum('amount'), 'board' => $sum('board_part'), 'service' => $sum('service_part')];
    }

    /** The entry's "paid" figure, kept for lists and exports; always the sum of its payments. */
    private function keepPaid(GceCandidate $candidate): void
    {
        $candidate->forceFill(['amount_paid' => $this->paidOn($candidate)['total']])->save();
    }

    /** @return array{board: \App\Models\ChartOfAccount, service: ?\App\Models\ChartOfAccount} */
    private function accounts(bool $needService): array
    {
        $board = GceCentre::boardAccount();
        if (! $board) {
            throw new RuntimeException(__('Choose the account the Board\'s money is held on (GCE Registration → Settings) before taking GCE money.'));
        }
        $service = GceCentre::serviceAccount();
        if ($needService && ! $service) {
            throw new RuntimeException(__('Choose the income account for the school\'s service charge (GCE Registration → Settings) before taking GCE money.'));
        }

        return ['board' => $board, 'service' => $service];
    }

    /** @return array{0: PaymentAccount, 1: \App\Models\ChartOfAccount} */
    private function box(array $data, ?string $method): array
    {
        $box = PaymentAccount::whereKey($data['payment_account_id'] ?? null)->lockForUpdate()->first();
        if (! $box) {
            throw new RuntimeException(__('Choose the cash box or bank account.'));
        }
        $cash = $this->payables->cashAccount($box, $method);
        if (! $cash) {
            throw new RuntimeException(__('The payment account :account is not linked to a ledger account, and the chart has no 571 or 521 to use instead.',
                ['account' => $box->title]));
        }

        return [$box, $cash];
    }

    private function dateOf(?string $date): string
    {
        $date = Carbon::parse($date ?: now())->toDateString();
        if ($date > now()->toDateString()) {
            throw new RuntimeException(__('A payment cannot be dated in the future.'));
        }
        ClosedMonth::refuseNew($date);
        if (! FiscalYear::forDate($date)) {
            throw new RuntimeException(__('No fiscal year covers :date. Create it in Accounting → Fiscal Years first.', ['date' => format_date($date)]));
        }

        return $date;
    }

    private function nextNumber(string $prefix, string $series): string
    {
        $table = $prefix === 'GCEB-' ? GceBoardPayment::withoutGlobalScopes() : GcePayment::withoutGlobalScopes();
        $column = $prefix === 'GCEB-' ? 'number' : 'receipt_number';

        return $prefix.str_pad((string) NextNumber::take($series, fn () => NextNumber::highest($table, $column, $prefix)), 6, '0', STR_PAD_LEFT);
    }
}
