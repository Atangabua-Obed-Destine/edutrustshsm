@extends('layouts.admin')

@section('title', __('Hours paid'))
@section('breadcrumb', __('Human Resources > Payroll > Hours paid'))

@section('content')
<div class="space-y-4">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h3 class="text-lg font-semibold text-gray-700">{{ __('Hours paid') }}</h3>
            <p class="text-sm text-gray-500">{{ __('Every line of hours on the payslips, to check against the claim forms, and what the teaching paid by the hour costs.') }}</p>
        </div>
        @if($lines->isNotEmpty())
        <a href="{{ request()->fullUrlWithQuery(['export' => 'csv']) }}" class="border border-gray-300 hover:bg-gray-50 px-3 py-2 rounded-lg text-sm">{{ __('Download (CSV)') }}</a>
        @endif
    </div>

    <form method="GET" class="bg-white rounded-xl shadow-sm border border-gray-200 p-4 flex flex-wrap items-end gap-3 text-sm">
        <div><label class="block text-xs text-gray-500 mb-1">{{ __('From') }}</label><input type="month" name="from" value="{{ $from }}" class="px-3 py-2 border border-gray-300 rounded-lg"></div>
        <div><label class="block text-xs text-gray-500 mb-1">{{ __('To') }}</label><input type="month" name="to" value="{{ $to }}" class="px-3 py-2 border border-gray-300 rounded-lg"></div>
        <div><label class="block text-xs text-gray-500 mb-1">{{ __('Staff') }}</label>
            <select name="staff" style="appearance:auto;-webkit-appearance:menulist;" class="px-3 py-2 border border-gray-300 rounded-lg"><option value="">{{ __('All') }}</option>
                @foreach($staff as $s)<option value="{{ $s->id }}" @selected((string) request('staff') === (string) $s->id)>{{ $s->full_name }}</option>@endforeach</select></div>
        <div><label class="block text-xs text-gray-500 mb-1">{{ __('Subject') }}</label>
            <select name="subject" style="appearance:auto;-webkit-appearance:menulist;" class="px-3 py-2 border border-gray-300 rounded-lg"><option value="">{{ __('All') }}</option>
                @foreach($subjects as $s)<option value="{{ $s->id }}" @selected((string) request('subject') === (string) $s->id)>{{ $s->name }}</option>@endforeach</select></div>
        <div><label class="block text-xs text-gray-500 mb-1">{{ __('Class') }}</label>
            <select name="form" style="appearance:auto;-webkit-appearance:menulist;" class="px-3 py-2 border border-gray-300 rounded-lg"><option value="">{{ __('All') }}</option>
                @foreach($forms as $f)<option value="{{ $f->id }}" @selected((string) request('form') === (string) $f->id)>{{ $f->name }}</option>@endforeach</select></div>
        <div><label class="block text-xs text-gray-500 mb-1">{{ __('Status') }}</label>
            <select name="status" style="appearance:auto;-webkit-appearance:menulist;" class="px-3 py-2 border border-gray-300 rounded-lg">
                @foreach(['all' => __('All'), 'paid' => __('Paid'), 'unpaid' => __('Unpaid')] as $v => $l)<option value="{{ $v }}" @selected($status === $v)>{{ $l }}</option>@endforeach</select></div>
        <button class="bg-blue-500 hover:bg-blue-600 text-white px-4 py-2 rounded-lg font-medium">{{ __('Filter') }}</button>
    </form>

    <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
        <div class="bg-white rounded-xl shadow-sm border border-gray-200 overflow-x-auto">
            <p class="px-4 py-3 font-semibold text-gray-700">{{ __('By member of staff') }}</p>
            <table class="w-full text-sm">
                <thead class="bg-gray-50 text-xs text-gray-500 uppercase"><tr><th class="px-4 py-2 text-left">{{ __('Staff') }}</th><th class="px-4 py-2 text-right">{{ __('Hours') }}</th><th class="px-4 py-2 text-right">{{ __('Amount') }}</th></tr></thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse($byStaff as $s)
                    <tr><td class="px-4 py-2">{{ $s->user?->full_name ?? '—' }}
                        @if($s->typed)<span class="block text-xs text-amber-700">{{ trans_choice(':count line with a rate typed by hand|:count lines with a rate typed by hand', $s->typed, ['count' => $s->typed]) }}</span>@endif</td>
                        <td class="px-4 py-2 text-right tabular-nums">{{ \App\Models\HourlyRate::plain($s->hours) }}</td><td class="px-4 py-2 text-right tabular-nums">{{ format_amount($s->amount) }}</td></tr>
                    @empty
                    <tr><td colspan="3" class="px-4 py-6 text-center text-gray-500">{{ __('No hours on a payslip in this period.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="bg-white rounded-xl shadow-sm border border-gray-200 overflow-x-auto">
            <p class="px-4 py-3 font-semibold text-gray-700">{{ __('By subject and class') }}</p>
            <table class="w-full text-sm">
                <thead class="bg-gray-50 text-xs text-gray-500 uppercase"><tr><th class="px-4 py-2 text-left">{{ __('Subject') }}</th><th class="px-4 py-2 text-left">{{ __('Class') }}</th><th class="px-4 py-2 text-right">{{ __('Hours') }}</th><th class="px-4 py-2 text-right">{{ __('Amount') }}</th></tr></thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse($bySubject as $s)
                    <tr><td class="px-4 py-2">{{ $s->subject?->name ?? __('No particular subject') }}</td><td class="px-4 py-2">{{ $s->form?->name ?? '—' }}</td>
                        <td class="px-4 py-2 text-right tabular-nums">{{ \App\Models\HourlyRate::plain($s->hours) }}</td><td class="px-4 py-2 text-right tabular-nums">{{ format_amount($s->amount) }}</td></tr>
                    @empty
                    <tr><td colspan="4" class="px-4 py-6 text-center text-gray-500">{{ __('No hours on a payslip in this period.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    @if($lines->isNotEmpty())
    <div class="bg-white rounded-xl shadow-sm border border-gray-200 overflow-x-auto" id="hour-lines">
        <table class="w-full text-sm">
            <thead class="bg-gray-50 text-xs text-gray-500 uppercase">
                <tr>
                    <th class="px-4 py-3 text-left">{{ __('Month') }}</th><th class="px-4 py-3 text-left">{{ __('Staff') }}</th><th class="px-4 py-3 text-left">{{ __('For') }}</th>
                    <th class="px-4 py-3 text-right">{{ __('Quantity') }}</th><th class="px-4 py-3 text-right">{{ __('Rate') }}</th><th class="px-4 py-3 text-right">{{ __('Amount') }}</th>
                    <th class="px-4 py-3 text-left">{{ __('Rate from') }}</th><th class="px-4 py-3 text-left">{{ __('Claim form') }}</th><th class="px-4 py-3 text-left">{{ __('Status') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
                @foreach($lines as $l)
                <tr class="hover:bg-gray-50">
                    <td class="px-4 py-2 whitespace-nowrap">{{ \Illuminate\Support\Carbon::parse($l->payroll->salary_month.'-01')->translatedFormat('M Y') }}</td>
                    <td class="px-4 py-2">{{ $l->payroll->user?->full_name ?? '—' }}</td>
                    <td class="px-4 py-2">{{ $l->label() }}@if($l->note)<span class="block text-xs text-gray-400">{{ $l->note }}</span>@endif</td>
                    <td class="px-4 py-2 text-right whitespace-nowrap tabular-nums">{{ \App\Models\HourlyRate::plain($l->quantity) }} {{ $l->unit() === 'hour' ? 'h' : __(\App\Models\HourlyRate::UNITS[$l->unit()]['many']) }}</td>
                    <td class="px-4 py-2 text-right tabular-nums">{{ format_amount($l->rate) }}</td>
                    <td class="px-4 py-2 text-right tabular-nums">{{ format_amount($l->amount) }}</td>
                    <td class="px-4 py-2 {{ $l->rate_source === 'typed' ? 'text-amber-700' : 'text-gray-500' }}">{{ __(\App\Models\PayrollHourLine::SOURCES[$l->rate_source] ?? $l->rate_source) }}
                        @if($l->rate_source === 'typed' && $l->card_rate !== null)<span class="block text-xs">{{ __('The card says :rate', ['rate' => format_amount($l->card_rate)]) }}</span>@endif</td>
                    <td class="px-4 py-2">{{ $l->payroll->claim_reference ?: '—' }}</td>
                    <td class="px-4 py-2">{{ $l->payroll->isPaid() ? __('Paid') : __('Unpaid') }}</td>
                </tr>
                @endforeach
            </tbody>
            <tfoot class="bg-gray-50 font-semibold"><tr><td colspan="3" class="px-4 py-2 text-right">{{ __('Total') }}</td><td class="px-4 py-2 text-right tabular-nums">{{ \App\Models\HourlyRate::plain($hours) }} h</td><td></td><td class="px-4 py-2 text-right tabular-nums">{{ format_amount($lines->sum('amount')) }}</td><td colspan="3"></td></tr></tfoot>
        </table>
    </div>
    @endif
</div>
@endsection
