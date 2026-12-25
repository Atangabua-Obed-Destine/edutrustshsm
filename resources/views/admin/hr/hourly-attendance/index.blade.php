@extends('layouts.admin')

@section('title', __('Register of lessons'))
@section('breadcrumb', __('Human Resources > Register of lessons'))

@section('content')
<div class="space-y-4">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h3 class="text-lg font-semibold text-gray-700">{{ __('Register of lessons') }}</h3>
            <p class="text-sm text-gray-500">{{ __('For staff paid by the hour: was each lesson of the day given? The hours marked here are proposed on their payslip.') }}</p>
        </div>
        @can('hourly-attendance.report')
        <a href="{{ route('admin.hourly-attendance.report', ['month' => $date->format('Y-m')]) }}" class="border border-gray-300 hover:bg-gray-50 px-3 py-2 rounded-lg text-sm">{{ __('Monthly Report') }}</a>
        @endcan
    </div>

    @if($errors->any())
    <div class="bg-red-50 border border-red-200 rounded-lg p-4">
        <ul class="text-sm text-red-800 space-y-1">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
    </div>
    @endif

    <form method="GET" class="bg-white rounded-xl shadow-sm border border-gray-200 p-4 flex flex-wrap items-end gap-3 text-sm">
        <div><label class="block text-xs text-gray-500 mb-1">{{ __('Date') }}</label>
            <input type="date" name="date" value="{{ $date->toDateString() }}" max="{{ now()->toDateString() }}" class="px-3 py-2 border border-gray-300 rounded-lg"></div>
        <div><label class="block text-xs text-gray-500 mb-1">{{ __('Staff') }}</label>
            <select name="staff" style="appearance:auto;-webkit-appearance:menulist;" class="px-3 py-2 border border-gray-300 rounded-lg">
                <option value="">{{ __('Everyone paid by the hour') }}</option>
                @foreach($staff as $s)<option value="{{ $s->id }}" @selected($chosen === $s->id)>{{ $s->full_name }}</option>@endforeach
            </select></div>
        <button class="bg-blue-500 hover:bg-blue-600 text-white px-4 py-2 rounded-lg font-medium">{{ __('Load') }}</button>
    </form>

    @if($staff->isEmpty())
        <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-12 text-center text-gray-500">{{ __('Nobody is paid by the hour. On the staff record, choose the salary type "Hourly".') }}</div>
    @elseif($byStaff->isEmpty())
        <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-12 text-center text-gray-500">{{ __('No lesson on the timetable for :day.', ['day' => $date->translatedFormat('l').' '.format_date($date)]) }}</div>
    @else
    <form method="POST" action="{{ route('admin.hourly-attendance.store') }}" class="space-y-4">
        @csrf
        <input type="hidden" name="date" value="{{ $date->toDateString() }}">
        @can('hourly-attendance.mark')
        <div class="flex flex-wrap items-center gap-2 text-sm">
            <span class="text-gray-500">{{ __('Mark all as') }}</span>
            @foreach(['present' => __('Present'), 'absent' => __('Absent'), 'holiday' => __('Holiday')] as $value => $label)
            <button type="button" data-mark-all="{{ $value }}" class="px-3 py-1 rounded-full text-xs font-medium bg-slate-100 text-slate-700 hover:bg-slate-200">{{ $label }}</button>
            @endforeach
        </div>
        @endcan
        @foreach($byStaff as $row)
        <div class="bg-white rounded-xl shadow-sm border border-gray-200 overflow-x-auto">
            <p class="px-4 py-3 font-semibold text-gray-700">{{ $row->user->full_name }} <span class="text-xs font-normal text-gray-400">{{ $row->user->staff_id }}</span>
                @if($row->onLeave)<span class="ml-2 inline-flex px-2 py-0.5 rounded-full text-xs bg-blue-100 text-blue-700">{{ __('On approved leave') }}</span>@endif</p>
            <table class="w-full text-sm">
                <thead class="bg-gray-50 text-xs text-gray-500 uppercase tracking-wider">
                    <tr>
                        <th class="px-4 py-2 text-left">{{ __('Time') }}</th>
                        <th class="px-4 py-2 text-left">{{ __('Subject') }}</th>
                        <th class="px-4 py-2 text-left">{{ __('Class') }}</th>
                        <th class="px-4 py-2 text-left">{{ __('Status') }}</th>
                        <th class="px-4 py-2 text-left">{{ __('Note') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @foreach($row->lessons as $lesson)
                    <tr>
                        <td class="px-4 py-2 whitespace-nowrap tabular-nums">{{ substr((string) $lesson->shown->start_time, 0, 5) ?: '—' }} – {{ substr((string) $lesson->shown->end_time, 0, 5) ?: '—' }}</td>
                        <td class="px-4 py-2">{{ $lesson->shown->subject?->name ?? '—' }}</td>
                        <td class="px-4 py-2">{{ $lesson->shown->classSection?->name ?? '—' }}
                            @unless($lesson->entry)<span class="block text-xs text-gray-400">{{ __('No longer on the timetable') }}</span>@endunless</td>
                        <td class="px-4 py-2">
                            <input type="hidden" name="lessons[{{ $row->user->id }}-{{ $loop->index }}][entry]" value="{{ $lesson->entry?->id }}">
                            <input type="hidden" name="lessons[{{ $row->user->id }}-{{ $loop->index }}][record]" value="{{ $lesson->record?->id }}">
                            <select name="lessons[{{ $row->user->id }}-{{ $loop->index }}][status]" style="appearance:auto;-webkit-appearance:menulist;" class="lesson-status px-3 py-2 border border-gray-300 rounded-lg text-sm" @cannot('hourly-attendance.mark') disabled @endcannot>
                                @unless($lesson->record)<option value="">{{ __('Not marked') }}</option>@endunless
                                @foreach($statuses as $value => $label)<option value="{{ $value }}" @selected(($lesson->record?->status ?? ($row->onLeave ? 'leave' : '')) === $value)>{{ __($label) }}</option>@endforeach
                            </select>
                        </td>
                        <td class="px-4 py-2"><input type="text" name="lessons[{{ $row->user->id }}-{{ $loop->index }}][note]" maxlength="255" value="{{ $lesson->record?->note }}" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm" @cannot('hourly-attendance.mark') disabled @endcannot></td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @endforeach
        @can('hourly-attendance.mark')
        <button type="submit" class="bg-blue-600 hover:bg-blue-700 text-white px-4 py-2 rounded-lg text-sm font-medium">{{ __('Save the register') }}</button>
        @endcan
    </form>
    @push('scripts')
    <script>
        // Only the lessons not marked when the page opened, nor set by hand since:
        // leave and what is recorded stay, and a second button can replace the first.
        (() => {
            const blank = new Set([...document.querySelectorAll('.lesson-status')].filter(s => s.value === ''));
            blank.forEach(s => s.addEventListener('change', () => blank.delete(s)));
            document.querySelectorAll('[data-mark-all]').forEach(b => b.addEventListener('click', () => {
                blank.forEach(s => { s.value = b.dataset.markAll; });
            }));
        })();
    </script>
    @endpush
    @endif
</div>
@endsection
