@extends('layouts.admin')

@section('title', __('Financial Health'))
@section('breadcrumb', __('Accounting > Reports > Financial Health'))

@section('content')
@php
    $show = function (array $s) {
        if ($s['value'] === null) {
            return '—';
        }
        return match ($s['unit']) {
            'percent' => number_format((float) $s['value'], 1).'%',
            'months' => sprintf('%.1f', (float) $s['value']),
            default => format_amount($s['value']),
        };
    };
    $cell = function ($value, string $unit) {
        if ($value === null) {
            return '—';
        }
        return $unit === 'percent' ? number_format((float) $value, 1).'%' : format_amount($value);
    };
    $toneText = ['green' => __('Healthy'), 'amber' => __('Watch'), 'red' => __('Act now'), 'slate' => __('No reading')];
    $toneClass = ['green' => 'text-emerald-700', 'amber' => 'text-amber-700', 'red' => 'text-red-700', 'slate' => 'text-gray-500'];
    $hints = [
        'cash' => __('Net of overdrafts: :amount', ['amount' => format_amount($figures['net_cash'])]),
        'cover' => $cover['monthly_spend'] !== null ? __('Average monthly spend :amount, :from to :to', ['amount' => format_amount($cover['monthly_spend']), 'from' => format_date($cover['from']), 'to' => format_date($cover['to'])]) : null,
        'margin' => $figures['margin'] !== null ? __('Margin :pct% of income', ['pct' => number_format((float) $figures['margin'], 1)]) : null,
        'payroll' => __('Payroll (66) :amount', ['amount' => format_amount($figures['payroll'])]),
        'fees' => __('From the fee records, not the ledger'),
        'payables' => $payables['count'] ? trans_choice('{1} One bill|[2,*] :count bills', $payables['count'], ['count' => $payables['count']]) : null,
        'credit' => null,
        'budget' => $budget ? __(':time% of the period gone', ['time' => number_format((float) $budget['time_pct'], 1)]) : null,
    ];
    $query = request()->only(['fiscal_year_id', 'as_of', 'cover']);
    $months = $trend['months'];
@endphp
<div class="space-y-4">
    <div class="flex flex-col lg:flex-row lg:items-end lg:justify-between gap-3">
        <div>
            <h3 class="text-lg font-semibold text-gray-700">{{ __('Financial Health') }}</h3>
            <p class="text-sm text-gray-500 mt-1">
                {{ __(':from to :to. Read from posted journal entries, except fees collected, which comes from the fee records.', ['from' => format_date($from), 'to' => format_date($as_of)]) }}
            </p>
        </div>
        <form method="GET" class="flex flex-wrap items-end gap-2">
            <div>
                <label class="block text-xs text-gray-500 mb-1" for="fh-year">{{ __('Fiscal year') }}</label>
                <select id="fh-year" name="fiscal_year_id" class="px-3 py-2 border border-gray-300 rounded-lg text-sm">
                    @foreach($years as $y)
                        <option value="{{ $y->id }}" @selected($year && $year->id === $y->id)>{{ $y->name }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="block text-xs text-gray-500 mb-1" for="fh-asof">{{ __('As of') }}</label>
                <input id="fh-asof" type="date" name="as_of" value="{{ $as_of }}" class="px-3 py-2 border border-gray-300 rounded-lg text-sm">
            </div>
            <div>
                <label class="block text-xs text-gray-500 mb-1" for="fh-cover">{{ __('Spending averaged over') }}</label>
                <select id="fh-cover" name="cover" class="px-3 py-2 border border-gray-300 rounded-lg text-sm">
                    @foreach(\App\Services\Accounting\FinancialHealth::COVER_WINDOWS as $n)
                        <option value="{{ $n }}" @selected($cover_months === $n)>{{ __(':n months', ['n' => $n]) }}</option>
                    @endforeach
                </select>
            </div>
            <button class="bg-slate-800 hover:bg-slate-900 text-white px-4 py-2 rounded-lg text-sm font-medium">{{ __('View') }}</button>
            <a href="{{ route('admin.financial-health.index', $query + ['export' => 'csv']) }}" class="border border-gray-300 hover:bg-gray-50 px-3 py-2 rounded-lg text-sm">CSV</a>
            <a href="{{ route('admin.financial-health.budget-reconciliation') }}" class="border border-gray-300 hover:bg-gray-50 px-3 py-2 rounded-lg text-sm">{{ __('Budget sheet against the ledger') }}</a>
        </form>
    </div>

    {{-- What needs attention, said first. --}}
    <div class="rounded-lg border p-4 {{ $attention ? 'bg-amber-50 border-amber-200' : 'bg-emerald-50 border-emerald-200' }}">
        <p class="text-sm font-semibold {{ $attention ? 'text-amber-900' : 'text-emerald-900' }}">
            {{ $attention
                ? trans_choice('{1} One figure needs attention.|[2,*] :count figures need attention.', count($attention), ['count' => count($attention)])
                : __('Every figure reads healthy.') }}
        </p>
        @if($attention)
            <ul class="mt-2 space-y-1">
                @foreach($attention as $s)
                    <li class="text-sm text-gray-800">
                        <span class="font-medium {{ $toneClass[$s['tone']] }}">{{ $toneText[$s['tone']] }}</span>
                        · <span class="font-medium">{{ $s['label'] }}.</span> {{ $s['reason'] }}
                    </li>
                @endforeach
            </ul>
        @endif
    </div>

    <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
        @foreach($signals as $s)
            <x-stat :label="$s['label']" :value="$show($s)" :tone="$s['tone']" :hint="$hints[$s['key']] ?? null">
                <p class="mt-2 text-xs {{ $toneClass[$s['tone']] }}"><span class="font-semibold">{{ $toneText[$s['tone']] }}.</span> {{ $s['reason'] }}</p>
            </x-stat>
        @endforeach
    </div>

    {{-- Twelve months --}}
    <div class="bg-white rounded-lg border border-gray-200 p-5">
        <h4 class="text-sm font-semibold text-gray-700">{{ count($months) >= 12 ? __('Twelve months to :date', ['date' => format_date($as_of)]) : trans_choice('{1} The month to :date, since the first entry|[2,*] :count months to :date, since the first entry', count($months), ['count' => count($months), 'date' => format_date($as_of)]) }}</h4>
        <p class="text-xs text-gray-500 mt-0.5">{{ __('Income (class 7) and expenses (class 6) per month, the surplus or deficit (classes 6, 7 and 8), and cash at each month end net of overdrafts. Year-end closing entries are left out.') }}</p>
        <div class="mt-3 h-72"><canvas id="chart-trend" role="img" aria-label="{{ __('Twelve months of income, expenses, result and cash') }}"></canvas></div>
        <div class="mt-4 overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="text-xs text-gray-500 uppercase border-b border-gray-200">
                    <tr>
                        <th class="py-2 pr-3 text-left">{{ __('Month') }}</th>
                        <th class="py-2 px-3 text-right">{{ __('Income') }}</th>
                        <th class="py-2 px-3 text-right">{{ __('Expenses') }}</th>
                        <th class="py-2 px-3 text-right">{{ __('Surplus or deficit') }}</th>
                        <th class="py-2 pl-3 text-right">{{ __('Cash at month end') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @foreach($months as $m)
                        <tr>
                            <td class="py-1.5 pr-3 text-gray-700">{{ $m['label'] }}</td>
                            <td class="py-1.5 px-3 text-right tabular-nums">{{ format_amount($m['income']) }}</td>
                            <td class="py-1.5 px-3 text-right tabular-nums">{{ format_amount($m['expenses']) }}</td>
                            <td class="py-1.5 px-3 text-right tabular-nums {{ $m['result'] < 0 ? 'text-red-700' : '' }}">{{ format_amount($m['result']) }}</td>
                            <td class="py-1.5 pl-3 text-right tabular-nums {{ $m['cash'] < 0 ? 'text-red-700' : '' }}">{{ format_amount($m['cash']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot class="border-t border-gray-300 font-semibold">
                    <tr>
                        <td class="py-2 pr-3">{{ count($months) >= 12 ? __('Twelve months') : __('Total') }}</td>
                        <td class="py-2 px-3 text-right tabular-nums">{{ format_amount($trend['totals']['income']) }}</td>
                        <td class="py-2 px-3 text-right tabular-nums">{{ format_amount($trend['totals']['expenses']) }}</td>
                        <td class="py-2 px-3 text-right tabular-nums">{{ format_amount($trend['totals']['result']) }}</td>
                        <td class="py-2 pl-3"></td>
                    </tr>
                </tfoot>
            </table>
        </div>
    </div>

    {{-- This year against last --}}
    <div class="bg-white rounded-lg border border-gray-200 p-5">
        <h4 class="text-sm font-semibold text-gray-700">{{ __('This year against last year') }}</h4>
        <p class="text-xs text-gray-500 mt-0.5">
            {{ __(':from to :to, against :lyfrom to :lyto.', ['from' => format_date($from), 'to' => format_date($as_of), 'lyfrom' => format_date($comparison['from']), 'lyto' => format_date($comparison['to'])]) }}
        </p>
        <table class="w-full text-sm mt-3">
            <thead class="text-xs text-gray-500 uppercase border-b border-gray-200">
                <tr>
                    <th class="py-2 pr-3 text-left"></th>
                    <th class="py-2 px-3 text-right">{{ __('This year') }}</th>
                    <th class="py-2 px-3 text-right">{{ __('Last year') }}</th>
                    <th class="py-2 px-3 text-right">{{ __('Change') }}</th>
                    <th class="py-2 pl-3 text-right">%</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
                @foreach($comparison['rows'] as $r)
                    <tr>
                        <td class="py-1.5 pr-3 text-gray-700">{{ $r['label'] }}</td>
                        <td class="py-1.5 px-3 text-right tabular-nums">{{ $cell($r['this'], $r['unit']) }}</td>
                        <td class="py-1.5 px-3 text-right tabular-nums text-gray-500">{{ $cell($r['last'], $r['unit']) }}</td>
                        <td class="py-1.5 px-3 text-right tabular-nums">
                            @if($r['change'] === null)
                                —
                            @elseif($r['unit'] === 'percent')
                                {{ sprintf('%+.1f', (float) $r['change']) }} {{ __('pts') }}
                            @else
                                {{ ($r['change'] > 0 ? '+' : '').format_amount($r['change']) }}
                            @endif
                        </td>
                        <td class="py-1.5 pl-3 text-right tabular-nums text-gray-500">{{ $r['change_pct'] === null ? '' : ($r['change_pct'] > 0 ? '+' : '').number_format((float) $r['change_pct'], 1).'%' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    <p class="text-xs text-gray-500">
        {{ __('Thresholds: cover under :red month is red, under :target months amber; a margin under 0% is red, under :margin% amber; payroll above :pred% of income is red, above :pamber% amber; fees collected under :fred% is red, under :famber% amber. Amounts in :currency.', [
            'red' => (int) \App\Services\Accounting\FinancialHealth::COVER_RED_BELOW,
            'target' => (int) \App\Services\Accounting\FinancialHealth::COVER_TARGET,
            'margin' => (int) \App\Services\Accounting\FinancialHealth::MARGIN_TARGET,
            'pred' => (int) \App\Services\Accounting\FinancialHealth::PAYROLL_RED_ABOVE,
            'pamber' => (int) \App\Services\Accounting\FinancialHealth::PAYROLL_AMBER_ABOVE,
            'fred' => (int) \App\Services\Accounting\FinancialHealth::FEES_RED_BELOW,
            'famber' => (int) \App\Services\Accounting\FinancialHealth::FEES_AMBER_BELOW,
            'currency' => $currency,
        ]) }}
    </p>
</div>
@endsection

@push('scripts')
{{-- Served from the app: a school server may have no internet. --}}
<script src="{{ asset('vendor/chartjs/chart.umd.min.js') }}"></script>
<script>
(function () {
    if (typeof Chart === 'undefined') return;
    const money = (v) => Number(v).toLocaleString('fr-FR');
    new Chart(document.getElementById('chart-trend'), {
        data: {
            labels: @json(array_column($months, 'label')),
            datasets: [
                { type: 'bar', label: @json(__('Income')), data: @json(array_column($months, 'income')), backgroundColor: '#10b981', order: 3 },
                { type: 'bar', label: @json(__('Expenses')), data: @json(array_column($months, 'expenses')), backgroundColor: '#f87171', order: 3 },
                { type: 'line', label: @json(__('Surplus or deficit')), data: @json(array_column($months, 'result')), borderColor: '#1f3a5f', backgroundColor: '#1f3a5f', tension: 0, pointRadius: 3, order: 1 },
                { type: 'line', label: @json(__('Cash at month end')), data: @json(array_column($months, 'cash')), borderColor: '#94a3b8', backgroundColor: '#94a3b8', borderDash: [5, 4], tension: 0, pointRadius: 2, order: 2 },
            ],
        },
        options: {
            responsive: true, maintainAspectRatio: false, animation: false,
            plugins: { legend: { position: 'bottom' }, tooltip: { callbacks: { label: (c) => c.dataset.label + ': ' + money(c.parsed.y) } } },
            scales: { y: { ticks: { callback: money }, grid: { color: (c) => c.tick.value === 0 ? '#9ca3af' : '#eef2f7' } } },
        },
    });
})();
</script>
@endpush
