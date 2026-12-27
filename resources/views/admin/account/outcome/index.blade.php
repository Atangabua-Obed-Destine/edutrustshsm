@extends('layouts.admin')

@section('title', __('Outcome Overview'))
@section('breadcrumb', __('Income & Expense > Outcome Overview'))

@php($currency = \App\Models\SchoolSetting::current()->money_name ?? 'FCFA')

@section('content')
<div class="space-y-4">
    <h3 class="text-lg font-semibold text-gray-700">{{ __('Outcome Overview') }}</h3>

    <form method="GET" class="bg-white rounded-xl shadow-sm border border-gray-200 p-4 grid grid-cols-1 md:grid-cols-4 gap-3 items-end">
        <div>
            <label class="block text-xs font-medium text-gray-500 mb-1">{{ __('Start Date') }}</label>
            <input type="date" name="from_date" value="{{ $from }}" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">
        </div>
        <div>
            <label class="block text-xs font-medium text-gray-500 mb-1">{{ __('End Date') }}</label>
            <input type="date" name="to_date" value="{{ $to }}" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">
        </div>
        <div>
            <button type="submit" class="bg-slate-800 hover:bg-slate-900 text-white px-4 py-2 rounded-lg text-sm font-medium">{{ __('Search') }}</button>
        </div>
    </form>

    <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
        <x-stat :label="__('Overall Income')" :value="format_amount($totalIncome).' '.$currency" tone="green" />
        <x-stat :label="__('Overall Expense')" :value="format_amount($totalExpense).' '.$currency" tone="red" />
        <x-stat :label="__('Total Outcome')" :value="format_amount($net).' '.$currency" :tone="$net < 0 ? 'red' : 'blue'" />
    </div>

    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
        <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-5">
            <h4 class="text-center text-sm font-semibold text-gray-600 mb-3">{{ __('Incomes') }}</h4>
            <canvas id="incomeChart" height="220"></canvas>
        </div>
        <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-5">
            <h4 class="text-center text-sm font-semibold text-gray-600 mb-3">{{ __('Expenses') }}</h4>
            <canvas id="expenseChart" height="220"></canvas>
        </div>
    </div>

    <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-5">
        <h4 class="text-center text-sm font-semibold text-gray-600 mb-3">{{ __('Monthly Trend') }} ({{ now()->year }})</h4>
        <canvas id="trendChart" height="90"></canvas>
    </div>
</div>

@push('scripts')
{{-- Served from the app: a school server may have no internet. --}}
<script src="{{ asset('vendor/chartjs/chart.umd.min.js') }}"></script>
<script>
    const palette = ['#34d399','#a5b4fc','#38bdf8','#1e293b','#f59e0b','#ef4444','#10b981','#8b5cf6','#06b6d4','#64748b','#f97316','#0ea5e9'];

    function donut(id, data) {
        const ctx = document.getElementById(id);
        if (!ctx) return;
        new Chart(ctx, {
            type: 'doughnut',
            data: {
                labels: data.map(d => d.label),
                datasets: [{ data: data.map(d => d.value), backgroundColor: palette }],
            },
            options: { plugins: { legend: { position: 'bottom', labels: { boxWidth: 12, font: { size: 10 } } } } }
        });
    }

    donut('incomeChart', @json($incomeByCategory));
    donut('expenseChart', @json($expenseByCategory));

    new Chart(document.getElementById('trendChart'), {
        type: 'bar',
        data: {
            labels: @json($months),
            datasets: [
                { label: '{{ __('Overall Income') }}', data: @json($monthlyIncome), backgroundColor: '#06b6d4' },
                { label: '{{ __('Overall Expense') }}', data: @json($monthlyExpense), backgroundColor: '#a5b4fc' },
            ]
        },
        options: { scales: { y: { beginAtZero: true } } }
    });
</script>
@endpush
@endsection
