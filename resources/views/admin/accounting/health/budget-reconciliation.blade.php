@extends('layouts.admin')

@section('title', __('Budget Sheet against the Ledger'))
@section('breadcrumb', __('Accounting > Reports > Budget Sheet against the Ledger'))

@section('content')
@php
    $titles = ['expenditure' => __('Expenditure against class 6'), 'income' => __('Income against class 7')];
    $query = request()->only(['budget_id', 'from', 'to']);
    $sourceLabels = ['expenses' => __('Expenses'), 'incomes' => __('Other income'), 'fees' => __('Fees'), 'payroll' => __('Payroll')];
@endphp
<div class="space-y-4 max-w-6xl">
    <div class="flex flex-col lg:flex-row lg:items-end lg:justify-between gap-3">
        <div>
            <h3 class="text-lg font-semibold text-gray-700">{{ __('Budget Sheet against the Ledger') }}</h3>
            <p class="text-sm text-gray-500 mt-1">
                {{ __(':from to :to. What the budget sheet counts as received and spent, against posted class 6 and 7 movements. Every known cause of a difference is named with its amount; what is left is unexplained, and should be zero.', ['from' => format_date($from), 'to' => format_date($to)]) }}
            </p>
        </div>
        <div class="flex flex-wrap items-end gap-2">
            <form method="GET" class="flex items-end gap-2">
                <div>
                    <label class="block text-xs text-gray-500 mb-1" for="br-sheet">{{ __('Budget sheet') }}</label>
                    <select id="br-sheet" name="budget_id" class="px-3 py-2 border border-gray-300 rounded-lg text-sm">
                        @forelse($sheets as $sheet)
                            <option value="{{ $sheet->id }}" @selected($budget && $budget->id === $sheet->id)>{{ $sheet->title }} ({{ format_date($sheet->start_date) }} – {{ format_date($sheet->end_date) }})</option>
                        @empty
                            <option value="">{{ __('No budget sheet yet') }}</option>
                        @endforelse
                    </select>
                </div>
                <button class="bg-slate-800 hover:bg-slate-900 text-white px-4 py-2 rounded-lg text-sm font-medium">{{ __('View') }}</button>
            </form>
            <form method="GET" class="flex items-end gap-2">
                <div>
                    <label class="block text-xs text-gray-500 mb-1" for="br-from">{{ __('From') }}</label>
                    <input id="br-from" type="date" name="from" value="{{ $from }}" class="px-3 py-2 border border-gray-300 rounded-lg text-sm">
                </div>
                <div>
                    <label class="block text-xs text-gray-500 mb-1" for="br-to">{{ __('To') }}</label>
                    <input id="br-to" type="date" name="to" value="{{ $to }}" class="px-3 py-2 border border-gray-300 rounded-lg text-sm">
                </div>
                <button class="border border-gray-300 hover:bg-gray-50 px-3 py-2 rounded-lg text-sm">{{ __('Use these dates') }}</button>
            </form>
            <a href="{{ route('admin.financial-health.budget-reconciliation', $query + ['export' => 'csv']) }}" class="border border-gray-300 hover:bg-gray-50 px-3 py-2 rounded-lg text-sm">CSV</a>
        </div>
    </div>

    <div class="px-4 py-3 rounded-lg text-sm border {{ $agrees ? 'bg-emerald-50 text-emerald-900 border-emerald-200' : 'bg-red-50 text-red-900 border-red-200' }}">
        {{ $agrees
            ? __('Every difference between the sheet and the ledger is explained.')
            : __('Part of the difference has no known cause. It is broken down below so it can be traced.') }}
    </div>

    @foreach($sections as $key => $s)
        <div class="bg-white rounded-lg border border-gray-200">
            <div class="px-5 py-3 border-b border-gray-100">
                <h4 class="text-sm font-semibold text-gray-700">{{ $titles[$key] ?? $key }}</h4>
            </div>
            <div class="grid grid-cols-2 lg:grid-cols-4 gap-4 p-5">
                <x-stat :label="__('Sheet total')" :value="format_amount($s['sheet'])" />
                <x-stat :label="__('Ledger total')" :value="format_amount($s['ledger'])" :hint="__('Class :class, posted', ['class' => $s['class']])" />
                <x-stat :label="__('Difference')" :value="format_amount($s['difference'])" :hint="__('Sheet less ledger')" />
                <x-stat :label="__('Unexplained')" :value="format_amount($s['unexplained'])" :tone="abs($s['unexplained']) < 0.01 ? 'green' : 'red'" />
            </div>
            <table class="w-full text-sm">
                <thead class="text-xs text-gray-500 uppercase border-y border-gray-100 bg-gray-50">
                    <tr>
                        <th class="py-2 px-5 text-left">{{ __('Known difference') }}</th>
                        <th class="py-2 px-3 text-right">{{ __('Records') }}</th>
                        <th class="py-2 px-5 text-right">{{ __('Sheet less ledger') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse($s['explained'] as $item)
                        <tr>
                            <td class="py-2 px-5 text-gray-700">
                                {{ $item['label'] }}
                                @if($item['note'])
                                    <p class="text-xs text-gray-500 mt-0.5">
                                        @if($item['records'] !== null){{ __(':amount received this way.', ['amount' => format_amount($item['records'])]) }} @endif{{ $item['note'] }}
                                    </p>
                                @endif
                            </td>
                            <td class="py-2 px-3 text-right tabular-nums text-gray-500">{{ $item['count'] ?: '' }}</td>
                            <td class="py-2 px-5 text-right tabular-nums">{{ format_amount($item['amount']) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="3" class="py-2 px-5 text-gray-500">{{ __('No known difference in this period.') }}</td></tr>
                    @endforelse
                    @if(abs($s['closing_excluded']) >= 0.01)
                        <tr>
                            <td class="py-2 px-5 text-gray-500">{{ __('Year-end closing entries, left out of the ledger total') }}</td>
                            <td class="py-2 px-3"></td>
                            <td class="py-2 px-5 text-right tabular-nums text-gray-500">({{ format_amount($s['closing_excluded']) }})</td>
                        </tr>
                    @endif
                </tbody>
                <tfoot class="border-t border-gray-300">
                    <tr class="font-semibold">
                        <td class="py-2 px-5">{{ __('Unexplained remainder') }}</td>
                        <td class="py-2 px-3"></td>
                        <td class="py-2 px-5 text-right tabular-nums {{ abs($s['unexplained']) < 0.01 ? 'text-emerald-700' : 'text-red-700' }}">{{ format_amount($s['unexplained']) }}</td>
                    </tr>
                    @foreach($s['breakdown'] as $b)
                        <tr class="text-xs text-gray-600">
                            <td class="py-1 px-5 pl-8">{{ $b['label'] }}</td>
                            <td class="py-1 px-3"></td>
                            <td class="py-1 px-5 text-right tabular-nums">{{ format_amount($b['amount']) }}</td>
                        </tr>
                    @endforeach
                </tfoot>
            </table>
            @if($s['mismatches'])
                <div class="px-5 py-3 border-t border-gray-100">
                    <p class="text-xs font-semibold text-gray-600 mb-1">{{ __('Records whose sheet and ledger amounts differ') }}</p>
                    <table class="w-full text-xs">
                        @foreach($s['mismatches'] as $m)
                            <tr class="border-t border-gray-50">
                                <td class="py-1 pr-3 text-gray-700">{{ $m['label'] }}</td>
                                <td class="py-1 px-3 text-right tabular-nums">{{ __('Sheet') }} {{ format_amount($m['sheet']) }}</td>
                                <td class="py-1 px-3 text-right tabular-nums">{{ __('Ledger') }} {{ format_amount($m['ledger']) }}</td>
                                <td class="py-1 pl-3 text-right tabular-nums">{{ format_amount($m['difference']) }}</td>
                            </tr>
                        @endforeach
                    </table>
                </div>
            @endif
        </div>
    @endforeach

    @if(collect($unallocated)->filter(fn ($v) => abs((float) $v) >= 0.01)->isNotEmpty())
        <div class="bg-white rounded-lg border border-gray-200 p-5">
            <h4 class="text-sm font-semibold text-gray-700">{{ __('Recorded but on no line of the sheet') }}</h4>
            <p class="text-xs text-gray-500 mt-0.5">{{ __('Money the sheet could not place on a budget line. It is on neither side of the totals above unless it was posted; when it was, it shows as posted but on no line of the sheet.') }}</p>
            <table class="w-full text-sm mt-2">
                @foreach($unallocated as $source => $amount)
                    @if(abs((float) $amount) >= 0.01)
                        <tr class="border-t border-gray-50">
                            <td class="py-1 text-gray-700">{{ $sourceLabels[$source] ?? $source }}</td>
                            <td class="py-1 text-right tabular-nums">{{ format_amount($amount) }}</td>
                        </tr>
                    @endif
                @endforeach
            </table>
        </div>
    @endif

    <p class="text-xs text-gray-500">
        {{ __('Amounts in :currency. A positive figure is more on the sheet than in the ledger; a negative one is in the ledger only.', ['currency' => $currency]) }}
        <a href="{{ route('admin.financial-health.index') }}" class="text-blue-600 hover:underline">{{ __('Financial Health') }}</a>
    </p>
</div>
@endsection
