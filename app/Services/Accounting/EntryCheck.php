<?php

namespace App\Services\Accounting;

use App\Models\Expense;
use App\Models\FiscalYear;
use App\Models\Income;
use App\Support\TransactionWindow;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * What to point out before an income or an expense is recorded, as on
 * paxhitestbed: a date in a year the books do not cover or are no longer
 * keeping, and money that looks as if it was recorded already. There, one
 * expense was typed for 2005 instead of 2025 and four were entered twice.
 *
 * It only points out: two payments of the same amount are often two payments.
 */
class EntryCheck
{
    public const KINDS = ['income' => Income::class, 'expense' => Expense::class];

    /** How many look-alikes to show, the nearest in date first. */
    private const SHOWN = 4;

    /** @return array{date: ?string, similar: list<array{date: string, title: string, amount: string}>} */
    public function look(string $kind, ?string $date, float $amount, string $title, ?int $category, ?int $ignore = null): array
    {
        $model = self::KINDS[$kind];
        $stored = $ignore ? $model::find($ignore) : null;

        // On a correction, only what is being changed is worth a word.
        $sameDate = $stored && $date && $stored->date->toDateString() === Carbon::parse($date)->toDateString();
        $sameAmount = $stored && abs((float) $stored->amount - $amount) < 0.005;

        return [
            'date' => $date && ! $sameDate ? $this->date($date) : null,
            'similar' => $amount > 0 && ! $sameAmount ? $this->similar($model, $date, $amount, $title, $category, $ignore) : [],
        ];
    }

    private function date(string $date): ?string
    {
        $first = FiscalYear::min('start_date');
        if (! $first) {
            return null; // No books are kept yet: there is no year to be outside of.
        }
        $day = format_date($date);
        $year = FiscalYear::forDate(Carbon::parse($date)->toDateString());
        $current = TransactionWindow::currentYear();

        if (! $year) {
            return Carbon::parse($date)->lt(Carbon::parse($first))
                ? __('The date is :date, but the books start on :first. Is the year right?', ['date' => $day, 'first' => format_date($first)])
                : __('The date is :date. No fiscal year in the books covers it. Is the year right?', ['date' => $day]);
        }

        return $current && $year->id !== $current->id
            ? __('The date is :date. That is in the fiscal year :year, not the current one (:current). Is the year right?', ['date' => $day, 'year' => $year->name, 'current' => $current->name])
            : null;
    }

    /** @param  class-string<Income|Expense>  $model */
    private function similar(string $model, ?string $date, float $amount, string $title, ?int $category, ?int $ignore): array
    {
        $near = $date ? Carbon::parse($date) : today();
        $words = $this->words($title);

        return $model::whereBetween('amount', [$amount - 0.005, $amount + 0.005])
            ->when($ignore, fn ($q) => $q->where('id', '!=', $ignore))
            ->get(['id', 'date', 'title', 'amount', 'category_id'])
            ->filter(fn ($r) => ($category && (int) $r->category_id === $category)
                || $r->date->isSameDay($near)
                || array_intersect($words, $this->words((string) $r->title)))
            ->sortBy(fn ($r) => abs($r->date->diffInDays($near)))
            ->take(self::SHOWN)
            ->map(fn ($r) => ['date' => format_date($r->date), 'title' => (string) $r->title, 'amount' => format_amount($r->amount)])
            ->values()->all();
    }

    /**
     * The words that say what the money was for, cut to five letters so
     * "Transport" and "Transportation" are the same word.
     *
     * @return list<string>
     */
    private function words(string $title): array
    {
        $common = ['payme', 'paiem', 'purch', 'achat', 'fees', 'frais', 'insta', 'from', 'with', 'pour', 'dans', 'month', 'mois'];

        return collect(preg_split('/[^a-z0-9]+/', Str::lower(Str::ascii($title))))
            ->filter(fn ($w) => strlen($w) >= 4 && ! ctype_digit($w))
            ->map(fn ($w) => substr($w, 0, 5))
            ->diff($common)->unique()->values()->all();
    }
}
