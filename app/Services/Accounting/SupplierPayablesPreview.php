<?php

namespace App\Services\Accounting;

use App\Models\Budget;
use App\Models\BudgetAllocation;
use App\Models\BudgetLine;
use App\Models\JournalEntry;
use App\Models\PaymentAccount;
use App\Models\SupplierBill;
use App\Models\SupplierPayment;
use App\Services\BudgetActualsService;
use Illuminate\Support\Facades\DB;

/**
 * What approving, voiding and paying will do, shown before it is done.
 *
 * Each preview runs the real SupplierPayables action inside a transaction and
 * rolls it back (Concerns\Previews), so it cannot disagree with confirming.
 * Besides the entries, it shows what changes elsewhere: the budget line a
 * bill lands on, the bills a payment settles, the cash box balance.
 */
class SupplierPayablesPreview
{
    use Concerns\Previews;

    public function __construct(private SupplierPayables $payables, private BudgetActualsService $actuals)
    {
    }

    /** Approving a draft bill. */
    public function approve(SupplierBill $bill, ?int $userId): array
    {
        $bill->loadMissing('supplier', 'lines.category');
        $p = $this->blankPreview(__('Approve bill :number', ['number' => $bill->number]));
        $p['summary'] = [
            [__('Supplier'), $bill->supplier->name ?? '—'],
            [__('Their invoice'), $bill->supplier_reference ?: '—'],
            [__('Bill date'), format_date($bill->bill_date)],
            [__('Due date'), format_date($bill->due_date)],
            [__('Kind'), $bill->isOpeningBalance() ? __('Opening balance') : __('Supplier bill')],
            [__('Total'), format_amount($bill->total)],
        ];

        if (! $bill->supplier_reference) {
            $p['warnings'][] = __('No supplier invoice number is entered, so a second copy of this invoice could not be detected.');
        }

        $this->dryRun($p, function () use ($bill, $userId, &$p) {
            $approved = $this->payables->approve($bill, $userId);
            $entry = JournalEntry::find($approved->journal_entry_id);
            $p['entries'][] = $this->describeEntry($entry, __('Entry to be posted'));
            if ($entry && $entry->entry_date->toDateString() !== $bill->bill_date->toDateString()) {
                $p['notes'][] = __('The month of the bill date is closed, so the entry is filed on :date.', ['date' => format_date($entry->entry_date)]);
            }
        });

        if (! $p['ok']) {
            return $p;
        }

        if ($bill->isOpeningBalance()) {
            $p['notes'][] = __('An opening balance is last year\'s cost: it is set against equity and does not touch this year\'s budget.');

            return $p;
        }

        $this->budgetEffect($p, $bill);

        return $p;
    }

    /** The budget lines the bill lands on: budgeted, spent so far, this bill, left. */
    private function budgetEffect(array &$p, SupplierBill $bill): void
    {
        $date = $bill->bill_date->toDateString();
        $budget = Budget::where('is_institutional', true)
            ->whereDate('start_date', '<=', $date)->whereDate('end_date', '>=', $date)
            ->orderByDesc('start_date')->first();

        $byLine = [];
        $unplaced = [];
        foreach ($bill->lines as $line) {
            $lineId = DB::table('default_account_mappings')
                ->where('mapping_type', SupplierPayables::MAPPING_TYPE)
                ->where('category_id', $line->expense_category_id)
                ->value('budget_line_id');
            if ($lineId) {
                $byLine[(int) $lineId] = ($byLine[(int) $lineId] ?? 0) + (float) $line->amount;
            } else {
                $unplaced[] = $line->category->title ?? '#'.$line->expense_category_id;
            }
        }

        foreach (array_unique($unplaced) as $name) {
            $p['warnings'][] = __('The category ":category" is not filed under a budget line, so this amount will show as unallocated on the budget sheet.', ['category' => $name]);
        }

        if (! $byLine) {
            return;
        }

        $spent = $budget
            ? $this->actuals->forPeriod($budget->start_date->toDateString(), $budget->end_date->toDateString())['lines']
            : [];
        $budgeted = $budget
            ? BudgetAllocation::where('budget_id', $budget->id)->whereIn('budget_line_id', array_keys($byLine))
                ->pluck('allocated_amount', 'budget_line_id')->map(fn ($v) => (float) $v)->all()
            : [];
        $lines = BudgetLine::whereIn('id', array_keys($byLine))->get()->keyBy('id');

        $rows = [];
        foreach ($byLine as $lineId => $amount) {
            $plan = $budget ? (float) ($budgeted[$lineId] ?? 0) : null;
            $before = (float) ($spent[$lineId] ?? 0);
            $after = $before + $amount;
            $label = isset($lines[$lineId]) ? $lines[$lineId]->label : '#'.$lineId;

            $rows[] = [$label, format_amount($plan), format_amount($before), format_amount($amount), format_amount($after),
                $plan !== null ? format_amount($plan - $after) : '—'];

            if ($plan !== null && $after > $plan + 0.005) {
                $p['warnings'][] = __('Budget line :line goes over its budget by :amount with this bill.',
                    ['line' => $label, 'amount' => format_amount($after - $plan)]);
            }
        }

        $p['effects'][] = [
            'title' => $budget ? __('Budget lines (sheet :budget)', ['budget' => $budget->title]) : __('Budget lines'),
            'headers' => [__('Budget line'), __('Budgeted'), __('Spent so far'), __('This bill'), __('Spent after'), __('Left')],
            'rows' => $rows,
        ];

        if (! $budget) {
            $p['notes'][] = __('No budget sheet covers the bill date, so there is no budgeted amount to compare against.');
        }
    }

    /** Voiding an approved bill. */
    public function voidBill(SupplierBill $bill, ?int $userId): array
    {
        $bill->loadMissing('supplier');
        $p = $this->blankPreview(__('Void bill :number', ['number' => $bill->number]));
        $p['summary'] = [
            [__('Supplier'), $bill->supplier->name ?? '—'],
            [__('Their invoice'), $bill->supplier_reference ?: '—'],
            [__('Bill date'), format_date($bill->bill_date)],
            [__('Total'), format_amount($bill->total)],
        ];

        $this->dryRun($p, function () use ($bill, $userId, &$p) {
            $voided = $this->payables->voidBill($bill, $userId, __('Preview'));
            $p['entries'][] = $this->describeEntry(JournalEntry::find($voided->void_journal_entry_id), __('Reversing entry to be posted'));
            $p['notes'][] = $this->reversalDateNote($voided->void_journal_entry_id);
        });

        if ($p['ok']) {
            $p['notes'][] = $bill->isOpeningBalance()
                ? __('The debt comes off the supplier account. The bill stays on record, marked void.')
                : __('The cost comes off its budget line and the debt off the supplier account. The bill stays on record, marked void.');
        }

        return $p;
    }

    /** Recording a payment, from the form as it stands. */
    public function pay(array $data, ?int $userId): array
    {
        $p = $this->blankPreview(__('Record supplier payment'));

        $before = $this->payables->openBills((int) ($data['supplier_id'] ?? 0))->keyBy('id');
        $box = ! empty($data['payment_account_id']) ? PaymentAccount::find($data['payment_account_id']) : null;
        $boxBefore = $box ? (float) $box->current_balance : null;

        $this->dryRun($p, function () use ($data, $userId, $before, $box, $boxBefore, &$p) {
            $payment = $this->payables->pay($data, $userId);

            $p['summary'] = [
                [__('Paid to'), $payment->supplier->name ?? '—'],
                [__('Date'), format_date($payment->payment_date)],
                [__('Amount'), format_amount($payment->amount)],
                [__('Method'), $payment->payment_method ? __($payment->payment_method) : '—'],
                [__('Paid from'), ($payment->paymentAccount->title ?? '—').' · '.($payment->cashAccount ? $payment->cashAccount->account_code.' '.$payment->cashAccount->account_name : '')],
                [__('Cheque or transfer number'), $payment->reference ?: '—'],
            ];

            $p['entries'][] = $this->describeEntry(JournalEntry::find($payment->journal_entry_id), __('Entry to be posted'));

            $after = $this->payables->openBills($payment->supplier_id)->keyBy('id');
            $rows = [];
            foreach ($payment->allocations as $a) {
                $b = $before[$a->supplier_bill_id] ?? null;
                $left = (float) ($after[$a->supplier_bill_id]->owed ?? 0);
                $rows[] = [
                    ($b->number ?? '#'.$a->supplier_bill_id).($b && $b->supplier_reference ? ' ('.$b->supplier_reference.')' : ''),
                    $b ? format_date($b->due_date) : '—',
                    format_amount($b->owed ?? 0),
                    format_amount($a->amount),
                    format_amount($left),
                    $left <= 0.005 ? __('Paid') : __('Part paid'),
                ];
            }
            $p['effects'][] = [
                'title' => __('Bills this payment settles'),
                'headers' => [__('Bill'), __('Due date'), __('Owed before'), __('This payment'), __('Owed after'), __('Will read')],
                'rows' => $rows,
            ];

            if ($box) {
                $p['effects'][] = [
                    'title' => __('Cash box or bank'),
                    'headers' => [__('Account'), __('Balance before'), __('This payment'), __('Balance after')],
                    'rows' => [[$box->title, format_amount($boxBefore), format_amount(-(float) $payment->amount), format_amount($box->fresh()->current_balance)]],
                ];
            }

            $p['notes'][] = __('Still owed to this supplier after this payment: :amount.', ['amount' => format_amount($after->sum('owed'))]);
        });

        return $p;
    }

    /** Voiding a payment. */
    public function voidPayment(SupplierPayment $payment, ?int $userId): array
    {
        $payment->loadMissing('supplier', 'paymentAccount', 'allocations.bill');
        $p = $this->blankPreview(__('Void payment :number', ['number' => $payment->number]));
        $p['summary'] = [
            [__('Paid to'), $payment->supplier->name ?? '—'],
            [__('Date'), format_date($payment->payment_date)],
            [__('Amount'), format_amount($payment->amount)],
            [__('Paid from'), $payment->paymentAccount->title ?? '—'],
        ];

        $boxBefore = $payment->paymentAccount ? (float) $payment->paymentAccount->current_balance : null;

        $this->dryRun($p, function () use ($payment, $userId, $boxBefore, &$p) {
            $voided = $this->payables->voidPayment($payment, $userId, __('Preview'));
            $p['entries'][] = $this->describeEntry(JournalEntry::find($voided->void_journal_entry_id), __('Reversing entry to be posted'));
            $p['notes'][] = $this->reversalDateNote($voided->void_journal_entry_id);

            $rows = [];
            foreach ($payment->allocations as $a) {
                $rows[] = [$a->bill->number ?? '#'.$a->supplier_bill_id, format_amount($a->amount), format_amount($this->payables->owedOn($a->bill))];
            }
            $p['effects'][] = [
                'title' => __('Bills owed again'),
                'headers' => [__('Bill'), __('Paid by this payment'), __('Owed after voiding')],
                'rows' => $rows,
            ];

            if ($payment->paymentAccount) {
                $p['effects'][] = [
                    'title' => __('Cash box or bank'),
                    'headers' => [__('Account'), __('Balance before'), __('Balance after')],
                    'rows' => [[$payment->paymentAccount->title, format_amount($boxBefore), format_amount($payment->paymentAccount->fresh()->current_balance)]],
                ];
            }
        });

        return $p;
    }

    /** Why a reversal carries the date it does. */
    private function reversalDateNote(?int $reversalId): string
    {
        $reversal = JournalEntry::find($reversalId);
        $original = $reversal ? JournalEntry::find($reversal->reversed_entry_id) : null;

        if ($reversal && $original && $reversal->entry_date->toDateString() === $original->entry_date->toDateString()) {
            return __('Dated :date, the same day as the original, because that month is still open: the month will read as if the original had never been posted.',
                ['date' => format_date($reversal->entry_date)]);
        }

        return __('Dated today, because the month of the original is closed: its figures stay as reported and the correction appears in this month.');
    }
}
