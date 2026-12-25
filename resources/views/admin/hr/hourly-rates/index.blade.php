@extends('layouts.admin')

@section('title', __('Hourly rate card'))
@section('breadcrumb', __('Human Resources > Payroll > Hourly rate card'))

@section('content')
<div class="space-y-4">
    <div>
        <h3 class="text-lg font-semibold text-gray-700">{{ __('Hourly rate card') }}</h3>
        <p class="text-sm text-gray-500">{{ __('What an hour is paid. A person\'s own rate here comes first, then the hourly rate on their staff record, then the rates for everyone. When several fit, the most exact one is used: a class before a cycle, a cycle before all classes.') }} {{ __('Marked scripts and other work not counted in hours are paid only from a rate made for that work.') }}</p>
    </div>

    @if($errors->any())
    <div class="bg-red-50 border border-red-200 rounded-lg p-4">
        <ul class="text-sm text-red-800 space-y-1">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
    </div>
    @endif

    <div class="grid grid-cols-1 xl:grid-cols-3 gap-4">
        {{-- One form, for a new rate and for changing one --}}
        <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-5" id="rate-form">
            <h4 class="text-base font-semibold text-gray-700 mb-4">{{ $editing ? __('Change this rate') : __('Add a rate') }}</h4>
            <form method="POST" action="{{ $editing ? route('admin.hourly-rates.update', $editing) : route('admin.hourly-rates.store') }}" class="space-y-3">
                @csrf
                @if($editing) @method('PUT') @endif
                @if($editing?->hour_lines_count)
                    <p class="text-xs text-amber-700">{{ __('Payslips have used this rate: its amount, start date and note can change, not who it is for.') }}</p>
                @endif
                <div>
                    <label class="block text-xs font-medium text-gray-500 mb-1">{{ __('Amount for one hour (or script, or unit)') }} *</label>
                    <input type="text" inputmode="decimal" name="rate" value="{{ old('rate', $editing ? \App\Models\HourlyRate::plain($editing->rate) : '') }}" placeholder="2500" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm" required>
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-500 mb-1">{{ __('Staff') }}</label>
                    <select name="user_id" style="appearance:auto;-webkit-appearance:menulist;" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">
                        <option value="">{{ __('Everyone') }}</option>
                        @foreach($staff as $s)<option value="{{ $s->id }}" @selected((string) old('user_id', $editing?->user_id) === (string) $s->id)>{{ $s->full_name }}{{ $s->staff_id ? ' ('.$s->staff_id.')' : '' }}</option>@endforeach
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-500 mb-1">{{ __('Class') }}</label>
                    <select name="form_id" style="appearance:auto;-webkit-appearance:menulist;" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">
                        <option value="">{{ __('Every class') }}</option>
                        @foreach($forms as $f)<option value="{{ $f->id }}" @selected((string) old('form_id', $editing?->form_id) === (string) $f->id)>{{ $f->name }}</option>@endforeach
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-500 mb-1">{{ __('Or a whole cycle') }}</label>
                    <select name="level" style="appearance:auto;-webkit-appearance:menulist;" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">
                        <option value="">—</option>
                        @foreach($levels as $l)<option value="{{ $l }}" @selected(old('level', $editing?->level) === $l)>{{ \App\Models\Form::levelLabel($l) }}</option>@endforeach
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-500 mb-1">{{ __('For') }}</label>
                    <select name="activity" style="appearance:auto;-webkit-appearance:menulist;" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">
                        <option value="">{{ __('Everything') }}</option>
                        @foreach($activities as $key => $a)<option value="{{ $key }}" @selected(old('activity', $editing?->activity) === $key)>{{ __($a['label']) }}</option>@endforeach
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-500 mb-1">{{ __('Starts on') }}</label>
                    <input type="date" name="effective_from" value="{{ old('effective_from', $editing?->effective_from?->toDateString()) }}" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">
                    <p class="text-xs text-gray-400 mt-1">{{ __('For a rise, add a second rate with the day it starts: earlier months keep the old one.') }}</p>
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-500 mb-1">{{ __('Note') }}</label>
                    <input type="text" name="note" maxlength="255" value="{{ old('note', $editing?->note) }}" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">
                </div>
                <button type="submit" class="w-full bg-emerald-500 hover:bg-emerald-600 text-white px-4 py-2 rounded-lg text-sm font-medium">{{ $editing ? __('Save') : __('Add') }}</button>
                @if($editing)<a href="{{ route('admin.hourly-rates.index') }}" class="block text-center text-sm text-gray-500 hover:underline">{{ __('Cancel') }}</a>@endif
            </form>
        </div>

        <div class="xl:col-span-2 space-y-4">
            <div class="bg-white rounded-xl shadow-sm border border-gray-200 overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="bg-gray-50 text-xs text-gray-500 uppercase tracking-wider">
                        <tr>
                            <th class="px-4 py-3 text-left">{{ __('Applies to') }}</th>
                            <th class="px-4 py-3 text-right">{{ __('Rate') }}</th>
                            <th class="px-4 py-3 text-left">{{ __('Starts on') }}</th>
                            <th class="px-4 py-3 text-left">{{ __('Note') }}</th>
                            <th class="px-4 py-3 text-right">{{ __('Action') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @forelse($rates as $r)
                        <tr class="{{ $r->status ? 'hover:bg-gray-50' : 'text-gray-400' }}">
                            <td class="px-4 py-3">
                                {{ $r->conditionsLabel() }}
                                @unless($r->status)<span class="inline-flex px-2 py-0.5 rounded-full text-xs bg-gray-100 text-gray-600 ml-1">{{ __('Switched off') }}</span>@endunless
                                @if($r->hour_lines_count)<span class="block text-xs text-gray-400">{{ trans_choice('Used on :count line of hours|Used on :count lines of hours', $r->hour_lines_count, ['count' => $r->hour_lines_count]) }}</span>@endif
                            </td>
                            <td class="px-4 py-3 text-right font-medium tabular-nums">{{ format_amount($r->rate) }}</td>
                            <td class="px-4 py-3">{{ $r->effective_from ? format_date($r->effective_from) : __('Always') }}</td>
                            <td class="px-4 py-3 text-gray-500">{{ $r->note }}</td>
                            <td class="px-4 py-3 text-right whitespace-nowrap">
                                <a href="{{ route('admin.hourly-rates.index', ['edit' => $r->id]) }}#rate-form" class="text-blue-600 hover:underline">{{ __('Edit') }}</a>
                                <form method="POST" action="{{ route('admin.hourly-rates.toggle', $r) }}" class="inline">@csrf<button class="text-amber-700 hover:underline ml-2">{{ $r->status ? __('Switch off') : __('Switch on') }}</button></form>
                                @unless($r->hour_lines_count)
                                <form method="POST" action="{{ route('admin.hourly-rates.destroy', $r) }}" class="inline" data-ask="{{ __('Delete this rate?') }}">@csrf @method('DELETE')<button class="text-red-600 hover:underline ml-2">{{ __('Delete') }}</button></form>
                                @endunless
                            </td>
                        </tr>
                        @empty
                        <tr><td colspan="5" class="px-4 py-8 text-center text-gray-500">{{ __('No rate yet. Without one, staff are paid the hourly rate on their own staff record.') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-5">
                <h4 class="text-base font-semibold text-gray-700 mb-3">{{ __('Which rate applies?') }}</h4>
                <form method="GET" class="flex flex-wrap items-end gap-3 text-sm">
                    <div><label class="block text-xs text-gray-500 mb-1">{{ __('Staff') }}</label>
                        <select name="check_staff" style="appearance:auto;-webkit-appearance:menulist;" class="px-3 py-2 border border-gray-300 rounded-lg" required>
                            <option value="">—</option>
                            @foreach($staff as $s)<option value="{{ $s->id }}" @selected((string) request('check_staff') === (string) $s->id)>{{ $s->full_name }}</option>@endforeach
                        </select></div>
                    <div><label class="block text-xs text-gray-500 mb-1">{{ __('Class') }}</label>
                        <select name="check_form" style="appearance:auto;-webkit-appearance:menulist;" class="px-3 py-2 border border-gray-300 rounded-lg">
                            <option value="">—</option>
                            @foreach($forms as $f)<option value="{{ $f->id }}" @selected((string) request('check_form') === (string) $f->id)>{{ $f->name }}</option>@endforeach
                        </select></div>
                    <div><label class="block text-xs text-gray-500 mb-1">{{ __('For') }}</label>
                        <select name="check_activity" style="appearance:auto;-webkit-appearance:menulist;" class="px-3 py-2 border border-gray-300 rounded-lg">
                            @foreach($activities as $key => $a)<option value="{{ $key }}" @selected(request('check_activity') === $key)>{{ __($a['label']) }}</option>@endforeach
                        </select></div>
                    <div><label class="block text-xs text-gray-500 mb-1">{{ __('Month') }}</label>
                        <input type="month" name="check_month" value="{{ $check ? $check['month']->format('Y-m') : now()->format('Y-m') }}" class="px-3 py-2 border border-gray-300 rounded-lg"></div>
                    <button class="bg-blue-500 hover:bg-blue-600 text-white px-4 py-2 rounded-lg font-medium">{{ __('Check') }}</button>
                </form>
                @if($check)
                <p class="mt-3 text-sm {{ $check['rate'] === null ? 'text-amber-700' : 'text-gray-700' }}" id="rate-check">
                    @if($check['rate'] === null)
                        {{ __('No rate applies: type one on the payslip, or add one here.') }}
                    @else
                        <strong class="tabular-nums">{{ format_currency($check['rate']) }}</strong> · {{ $check['label'] }}
                    @endif
                </p>
                @endif
            </div>

            <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-5 text-sm">
                <h4 class="text-base font-semibold text-gray-700 mb-3">{{ __('Staff paid by the hour') }}</h4>
                @forelse($hourlyStaff as $s)
                    <div class="flex justify-between border-b border-gray-100 py-1.5">
                        <span>{{ $s->full_name }} <span class="text-xs text-gray-400">{{ $s->staff_id }}</span></span>
                        <span class="text-gray-500 tabular-nums">{{ (float) $s->basic_salary > 0 ? __(':rate an hour on the staff record', ['rate' => format_amount($s->basic_salary)]) : __('Paid from the rate card') }}</span>
                    </div>
                @empty
                    <p class="text-gray-500">{{ __('Nobody yet. On the staff record, choose the salary type "Hourly".') }}</p>
                @endforelse
            </div>
        </div>
    </div>
</div>
@endsection
