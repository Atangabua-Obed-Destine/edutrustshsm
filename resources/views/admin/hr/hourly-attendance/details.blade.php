@extends('layouts.admin')

@section('title', __('Lessons of :name', ['name' => $staff->full_name]))
@section('breadcrumb', __('Human Resources > Register of lessons > Monthly Report'))

@section('content')
<div class="space-y-4">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h3 class="text-lg font-semibold text-gray-700">{{ $staff->full_name }}</h3>
            <p class="text-sm text-gray-500">{{ \Illuminate\Support\Carbon::parse($month.'-01')->translatedFormat('F Y') }} · {{ __(':hours hours to pay', ['hours' => \App\Models\HourlyRate::plain($hours)]) }}</p>
        </div>
        <div class="flex flex-wrap gap-2 text-sm">
            <a href="{{ route('admin.hourly-attendance.report', ['month' => $month]) }}" class="border border-gray-300 hover:bg-gray-50 px-3 py-2 rounded-lg">{{ __('Everyone') }}</a>
            @can('payroll.generate')
            <a href="{{ route('admin.payroll.generate', ['staff' => $staff->id, 'month' => (int) substr($month, 5), 'year' => (int) substr($month, 0, 4)]) }}" class="bg-blue-500 hover:bg-blue-600 text-white px-3 py-2 rounded-lg">{{ __('Payslip of this month') }}</a>
            @endcan
        </div>
    </div>

    <form method="GET" class="bg-white rounded-xl shadow-sm border border-gray-200 p-4 flex flex-wrap items-end gap-3 text-sm">
        <div><label class="block text-xs text-gray-500 mb-1">{{ __('Month') }}</label><input type="month" name="month" value="{{ $month }}" class="px-3 py-2 border border-gray-300 rounded-lg"></div>
        <button class="bg-blue-500 hover:bg-blue-600 text-white px-4 py-2 rounded-lg font-medium">{{ __('Filter') }}</button>
    </form>

    @if($bySubject->isNotEmpty())
    <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-5 text-sm">
        <h4 class="text-base font-semibold text-gray-700 mb-3">{{ __('As they go on the payslip') }}</h4>
        @foreach($bySubject as $s)
        <div class="flex justify-between border-b border-gray-100 py-1.5"><span>{{ $s->subject ?? '—' }}{{ $s->form ? ' ('.$s->form.')' : '' }}</span>
            <span class="tabular-nums">{{ trans_choice(':count lesson|:count lessons', $s->lessons, ['count' => $s->lessons]) }} · {{ \App\Models\HourlyRate::plain($s->hours) }} h</span></div>
        @endforeach
    </div>
    @endif

    <div class="bg-white rounded-xl shadow-sm border border-gray-200 overflow-x-auto">
        <table class="w-full text-sm">
            <thead class="bg-gray-50 text-xs text-gray-500 uppercase tracking-wider">
                <tr>
                    <th class="px-4 py-3 text-left">{{ __('Date') }}</th>
                    <th class="px-4 py-3 text-left">{{ __('Time') }}</th>
                    <th class="px-4 py-3 text-left">{{ __('Subject') }}</th>
                    <th class="px-4 py-3 text-left">{{ __('Class') }}</th>
                    <th class="px-4 py-3 text-left">{{ __('Status') }}</th>
                    <th class="px-4 py-3 text-right">{{ __('Hours') }}</th>
                    <th class="px-4 py-3 text-left">{{ __('Note') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
                @forelse($records as $r)
                <tr class="hover:bg-gray-50">
                    <td class="px-4 py-2 whitespace-nowrap"><a href="{{ route('admin.hourly-attendance.index', ['date' => $r->date->toDateString(), 'staff' => $staff->id]) }}" class="text-blue-600 hover:underline">{{ $r->date->translatedFormat('D') }} {{ format_date($r->date) }}</a></td>
                    <td class="px-4 py-2 whitespace-nowrap tabular-nums">{{ substr((string) $r->start_time, 0, 5) ?: '—' }} – {{ substr((string) $r->end_time, 0, 5) ?: '—' }}</td>
                    <td class="px-4 py-2">{{ $r->subject?->name ?? '—' }}</td>
                    <td class="px-4 py-2">{{ $r->classSection?->name ?? '—' }}</td>
                    <td class="px-4 py-2">{{ __($statuses[$r->status] ?? $r->status) }}</td>
                    <td class="px-4 py-2 text-right tabular-nums">
                        @if($r->share() > 0 && ! $paidIds->has($r->id)){{ __('With the other class') }}
                        @elseif($r->share() > 0 && ! $r->hasTimes())<span class="text-amber-700">{{ __('No times') }}</span>
                        @else{{ $r->paidMinutes() > 0 ? \App\Models\HourlyRate::plain($r->paidMinutes() / 60) : '—' }}@endif
                    </td>
                    <td class="px-4 py-2 text-gray-500">{{ $r->note }}</td>
                </tr>
                @empty
                <tr><td colspan="7" class="px-4 py-8 text-center text-gray-500">{{ __('No lesson marked this month.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
