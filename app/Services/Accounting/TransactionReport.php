<?php

namespace App\Services\Accounting;

use App\Models\AuditLog;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Income;
use App\Models\IncomeCategory;
use App\Models\SchoolSetting;
use App\Support\Listing;
use App\Support\Search;
use App\Support\TransactionWindow;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The income and expense lists and the report printed from them, as on
 * paxhitestbed: one definition of the filter on screen, so that a signed
 * report can never quietly disagree with the screen it came from.
 */
class TransactionReport
{
    /** @return array{title: ?string, categories: list<int>, window: array} */
    public function filter(Request $request): array
    {
        $title = $request->input('title');

        return [
            'title' => is_string($title) && trim($title) !== '' ? trim($title) : null,
            // Any number of categories; none chosen means all of them. One on its own is an older link.
            'categories' => collect((array) $request->input('category_id', []))->map(fn ($id) => (int) $id)->filter()->unique()->values()->all(),
            'window' => TransactionWindow::fromRequest($request),
        ];
    }

    public function query(string $kind, array $filter): Builder
    {
        return ($kind === 'expense' ? Expense::query() : Income::query())
            ->with(['category', 'paymentAccount', 'recordedBy', 'budgetLine'])
            ->when($filter['window']['start'], fn ($q, $day) => $q->whereDate('date', '>=', $day))
            ->when($filter['window']['end'], fn ($q, $day) => $q->whereDate('date', '<=', $day))
            ->when($filter['categories'], fn ($q, $ids) => $q->whereIn('category_id', $ids))
            ->when($filter['title'], fn ($q, $title) => Search::apply($q, $title, ['title', 'reference', 'note', 'invoice_id']));
    }

    /**
     * The band above the list: how much, over how many records, and how the
     * money moved, the largest first.
     *
     * @return array{count: int, total: float, methods: list<array{label: string, count: int, total: float}>}
     */
    public function summary(Builder $query): array
    {
        $rows = (clone $query)->toBase()->reorder()
            ->selectRaw("COALESCE(payment_method, '') as method, COUNT(*) as n, SUM(amount) as total")->groupByRaw("COALESCE(payment_method, '')")->get();

        return [
            'count' => (int) $rows->sum('n'),
            'total' => (float) $rows->sum('total'),
            'methods' => $rows->sortByDesc(fn ($r) => (float) $r->total)
                ->map(fn ($r) => ['label' => say_code($r->method, __('Not recorded')), 'count' => (int) $r->n, 'total' => (float) $r->total])->values()->all(),
        ];
    }

    /** The filter's values as the address carries them. */
    public function address(array $filter): array
    {
        return array_filter([
            'title' => $filter['title'], 'category_id' => $filter['categories'] ?: null,
            'from_date' => $filter['window']['start'], 'to_date' => $filter['window']['end'], 'all' => $filter['window']['all'] ? 1 : null,
        ], fn ($v) => $v !== null);
    }

    /** The filtered list as a document under the letterhead, built from the records and not from a page of them. */
    public function download(string $kind, Request $request)
    {
        $filter = $this->filter($request);
        $rows = $this->query($kind, $filter)->orderByDesc('date')->orderByDesc('id')->get();
        $total = (float) $rows->sum('amount');
        $largest = $rows->sortByDesc(fn ($r) => (float) $r->amount)->first();
        $title = $kind === 'expense' ? __('Expenses') : __('Income');

        AuditLog::log('exported', 'list:'.($kind === 'expense' ? 'expenses' : 'incomes'), null, null, ['format' => 'report', 'rows' => $rows->count(), 'filters' => $this->address($filter)]);

        return Pdf::loadView('admin.account.partials.report-pdf', [
            'title' => $title,
            'kind' => $kind,
            'cover' => $this->cover($kind, $filter),
            'filtered' => $filter['categories'] !== [] || $filter['title'] !== null,
            'rows' => $rows,
            // The figures cover every record; the list of them stops where every other printed list does.
            'shown' => $rows->take(Listing::PRINT_LIMIT),
            'total' => $total,
            'average' => $rows->isEmpty() ? 0.0 : $total / $rows->count(),
            'largest' => $largest,
            'byCategory' => $this->group($rows, fn ($r) => $r->category?->title ?? __('Not recorded'), $total),
            'byMethod' => $this->group($rows, fn ($r) => say_code($r->payment_method, __('Not recorded')), $total),
            'byMonth' => $this->months($rows),
            'currency' => SchoolSetting::current()?->money_name ?? 'FCFA',
            'by' => $request->user()?->full_name,
        ])->setPaper('a4', 'portrait')->download(Str::slug($title.' '.($filter['window']['start'] ?? 'all').' '.($filter['window']['end'] ?? '')).'.pdf');
    }

    /** What the report covers, said before any figure. @return array<string, string> */
    private function cover(string $kind, array $filter): array
    {
        $model = $kind === 'expense' ? ExpenseCategory::class : IncomeCategory::class;
        $window = $filter['window'];
        $lines = [
            __('Period') => $window['all'] ? __('All time') : ($window['start'] ? format_date($window['start']) : '…').' – '.($window['end'] ? format_date($window['end']) : '…'),
            __('Category') => $filter['categories'] === [] ? __('All') : $model::whereIn('id', $filter['categories'])->orderBy('title')->get()->pluck('title')->implode(', '),
        ];

        return $filter['title'] === null ? $lines : $lines + [__('Search') => '"'.$filter['title'].'"'];
    }

    /** @return list<array{label: string, count: int, total: float, share: float}> the largest first */
    private function group(Collection $rows, callable $label, float $total): array
    {
        return $rows->groupBy($label)->map(fn ($of, $name) => [
            'label' => (string) $name, 'count' => $of->count(), 'total' => (float) $of->sum('amount'),
            'share' => $total > 0 ? round($of->sum('amount') / $total * 100, 1) : 0.0,
        ])->sortByDesc('total')->values()->all();
    }

    /** Oldest first, and the empty months too: a gap that is skipped hides the month worth asking about. */
    private function months(Collection $rows): array
    {
        if ($rows->isEmpty()) {
            return [];
        }
        $by = $rows->groupBy(fn ($r) => $r->date->format('Y-m'));
        $last = Carbon::parse($rows->max('date'))->startOfMonth();
        $months = [];
        for ($month = Carbon::parse($rows->min('date'))->startOfMonth(); $month->lte($last); $month->addMonth()) {
            $of = $by->get($month->format('Y-m'), collect());
            $months[] = ['label' => $month->translatedFormat('F Y'), 'count' => $of->count(), 'total' => (float) $of->sum('amount')];
        }

        return $months;
    }
}
