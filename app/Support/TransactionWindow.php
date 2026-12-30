<?php

namespace App\Support;

use App\Models\FiscalYear;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Which dates the income and expense lists open on, and the quick ranges
 * beside them, as on paxhitestbed.
 *
 * They opened on the last twelve months, which belongs to no set of accounts:
 * it straddles two fiscal years and quietly hides everything older. They open
 * on the fiscal year being kept, and the page says so. Dates in the address
 * always win, so a saved link still shows what it did.
 */
class TransactionWindow
{
    /** @return array{start: ?string, end: ?string, all: bool, label: string, ranges: list<array{label: string, start: ?string, end: ?string, active: bool}>} */
    public static function fromRequest(Request $request): array
    {
        $start = self::day($request->input('from_date'));
        $end = self::day($request->input('to_date'));
        $all = $request->boolean('all');
        if ($all) {
            $start = $end = null;
        } elseif ($start === null && $end === null && $year = self::currentYear()) {
            [$start, $end] = [$year->start_date->toDateString(), $year->end_date->toDateString()];
        }

        $ranges = array_map(fn ($r) => $r + ['active' => $r['start'] === $start && $r['end'] === $end], self::ranges());
        $on = collect($ranges)->firstWhere('active', true);

        return [
            'start' => $start, 'end' => $end, 'all' => $start === null && $end === null,
            'label' => $on['label'] ?? ($start ? format_date($start) : '…').' – '.($end ? format_date($end) : '…'),
            'ranges' => $ranges,
        ];
    }

    /** The fiscal year today falls in, or else the active one: the flag can be left on a year that has ended. */
    public static function currentYear(): ?FiscalYear
    {
        return FiscalYear::forDate(today()->toDateString()) ?? FiscalYear::active();
    }

    /** @return list<array{label: string, start: ?string, end: ?string}> */
    private static function ranges(): array
    {
        $ranges = [['label' => __('This month'), 'start' => today()->startOfMonth()->toDateString(), 'end' => today()->endOfMonth()->toDateString()]];
        if ($current = self::currentYear()) {
            $before = FiscalYear::whereDate('end_date', '<', $current->start_date)->orderByDesc('end_date')->first();
            foreach (array_filter([$current, $before]) as $year) {
                $ranges[] = ['label' => $year->name, 'start' => $year->start_date->toDateString(), 'end' => $year->end_date->toDateString()];
            }
        }
        $ranges[] = ['label' => __('All time'), 'start' => null, 'end' => null];

        return $ranges;
    }

    /** A day typed by hand in the address may be no day at all. */
    private static function day(mixed $value): ?string
    {
        try {
            return is_string($value) && trim($value) !== '' ? Carbon::parse($value)->toDateString() : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
