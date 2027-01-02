<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\GceBoardPayment;
use App\Models\GceCandidate;
use App\Models\GcePayment;
use App\Models\GceRegistrationSession;
use App\Models\PaymentAccount;
use App\Models\SchoolSetting;
use App\Services\GceMoney;
use App\Support\Refusal;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * GCE money on the screen: each payment with its receipt, money given back,
 * reversals, and the Board's money paid over. Every rule is in GceMoney; each
 * action that posts is reviewed first (config/review.php).
 */
class GceMoneyController extends Controller implements HasMiddleware
{
    public function __construct(private GceMoney $money) {}

    /** @return array<int, Middleware> */
    public static function middleware(): array
    {
        return [
            new Middleware('permission:gce-money.collect', only: ['store']),
            new Middleware('permission:gce-money.manage', only: ['refund', 'moveToService', 'reverse', 'settle', 'carriedOver', 'payBoard', 'reverseBoard']),
            new Middleware('permission:gce-money.collect|gce-money.manage|gce-registration.view', only: ['receipt', 'board']),
        ];
    }

    public function store(Request $request, GceCandidate $candidate)
    {
        $data = $request->validate($this->moneyRules() + [
            'amount' => ['required', 'numeric', 'min:1'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $payment = $this->money->take($candidate, $data, $request->user());
        } catch (RuntimeException $e) {
            return back()->withInput()->with('error', Refusal::says($e));
        }

        return back()->with('success', __('Payment :receipt recorded: :amount.', [
            'receipt' => $payment->receipt_number, 'amount' => format_amount($payment->amount),
        ]))->with('open_receipt', route('admin.gce.payments.receipt', $payment));
    }

    public function refund(Request $request, GceCandidate $candidate)
    {
        $data = $request->validate($this->moneyRules() + [
            'board_part' => ['required', 'numeric', 'min:0'],
            'service_part' => ['required', 'numeric', 'min:0'],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        try {
            $refund = $this->money->refund($candidate, $data, $request->user());
        } catch (RuntimeException $e) {
            return back()->withInput()->with('error', Refusal::says($e));
        }

        return back()->with('success', __('Refund :receipt recorded: :amount.', [
            'receipt' => $refund->receipt_number, 'amount' => format_amount($refund->amount),
        ]));
    }

    /** Board money the entry no longer owes the Board, moved to the service charge it still owes. */
    public function moveToService(Request $request, GceCandidate $candidate)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        try {
            $move = $this->money->moveToService($candidate, $data['reason'], $request->user());
        } catch (RuntimeException $e) {
            return back()->with('error', Refusal::says($e));
        }

        return back()->with('success', __(':amount moved to the service charge (:receipt).', [
            'amount' => format_amount($move->service_part), 'receipt' => $move->receipt_number,
        ]));
    }

    public function reverse(Request $request, GcePayment $gcePayment)
    {
        $payment = $gcePayment;
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        try {
            $this->money->reverse($payment, $data['reason'], $request->user());
        } catch (RuntimeException $e) {
            return back()->with('error', Refusal::says($e));
        }

        $candidate = $payment->candidate()->first();
        $back = back()->with('success', __(':receipt reversed.', ['receipt' => $payment->receipt_number]));
        // A confirmed entry the reversal leaves unpaid stays confirmed: say so, so someone follows it up.
        if ($candidate && $candidate->status === 'confirmed' && ! $candidate->isPaid()) {
            $back->with('warning', __('This entry is confirmed but now owes :amount. Collect it, or change the entry.', ['amount' => format_amount(max(0, $candidate->balance))]));
        }

        return $back;
    }

    public function settle(Request $request, GcePayment $gcePayment)
    {
        $payment = $gcePayment;
        $this->money->settle($payment, $request->user());

        return back()->with('success', __('Marked as settled.'));
    }

    public function receipt(GcePayment $gcePayment)
    {
        $payment = $gcePayment;
        $payment->load(['candidate.registrationSession', 'candidate.student', 'candidate.external', 'candidate.feeLines', 'takenBy', 'reversedBy', 'paymentAccount']);

        return view('admin.gce.receipt', [
            'payment' => $payment,
            'candidate' => $payment->candidate,
            'currency' => SchoolSetting::current()?->money_name ?: 'FCFA',
        ]);
    }

    /** Amounts typed as paid before payments were recorded one by one, for the accountant to settle. */
    public function carriedOver()
    {
        return view('admin.gce.carried-over', [
            'payments' => GcePayment::where('carried_over', true)
                ->with(['candidate.registrationSession', 'candidate.student', 'candidate.external'])
                ->orderByRaw('settled_at IS NOT NULL')->orderBy('id')->get(),
        ]);
    }

    /** The Board's money of a series: taken, given back, paid over, still held. */
    public function board(GceRegistrationSession $session)
    {
        $payments = GcePayment::whereHas('candidate', fn ($q) => $q->where('gce_registration_session_id', $session->id))
            ->whereNull('reversed_at')->get();

        return view('admin.gce.board', [
            'session' => $session,
            'taken' => round($payments->where('kind', 'payment')->where('carried_over', false)->sum('board_part'), 2),
            'givenBack' => round($payments->where('kind', 'refund')->sum('board_part'), 2),
            'carried' => round($payments->where('carried_over', true)->sum('board_part'), 2),
            'held' => $this->money->held($session),
            // Entries holding Board money the Board is no longer owed, that their service charge is short of.
            'toMove' => $session->candidates()->with(['feeLines', 'student', 'external'])->get()
                ->map(fn ($c) => ['candidate' => $c, 'amount' => $this->money->movable($c, $session)])
                ->filter(fn ($row) => $row['amount'] > 0)->values(),
            'paidOver' => $session->boardPayments()->with('createdBy')->orderByDesc('payment_date')->orderByDesc('id')->get(),
            'payee' => $this->money->payeeFor($session),
            'boxes' => PaymentAccount::active()->orderBy('title')->get(),
        ]);
    }

    public function payBoard(Request $request, GceRegistrationSession $session)
    {
        $data = $request->validate($this->moneyRules() + [
            'amount' => ['required', 'numeric', 'min:1'],
            'payee' => ['required', 'string', 'max:150'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $paid = $this->money->payBoard($session, $data, $request->user());
        } catch (RuntimeException $e) {
            return back()->withInput()->with('error', Refusal::says($e));
        }

        return back()->with('success', __(':number: :amount paid to :payee.', [
            'number' => $paid->number, 'amount' => format_amount($paid->amount), 'payee' => $paid->payee,
        ]));
    }

    public function reverseBoard(Request $request, GceBoardPayment $boardPayment)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        try {
            $this->money->reverseBoard($boardPayment, $data['reason'], $request->user());
        } catch (RuntimeException $e) {
            return back()->with('error', Refusal::says($e));
        }

        return back()->with('success', __(':receipt reversed.', ['receipt' => $boardPayment->number]));
    }

    /** @return array<string, array<int, mixed>> */
    private function moneyRules(): array
    {
        return [
            'payment_date' => ['required', 'date', 'before_or_equal:today'],
            'payment_method' => ['required', Rule::in(IncomeController::METHODS)],
            'payment_account_id' => ['required', 'integer', Rule::exists('payment_accounts', 'id')],
            'reference' => ['nullable', 'string', 'max:100'],
        ];
    }
}
