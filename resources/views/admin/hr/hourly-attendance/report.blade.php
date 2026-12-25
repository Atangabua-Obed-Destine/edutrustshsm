@extends('layouts.admin')

@section('title', __('Lessons of the month'))
@section('breadcrumb', __('Human Resources > Register of lessons > Monthly Report'))

@section('content')
<div class="space-y-4">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <h3 class="text-lg font-semibold text-gray-700">{{ __('Lessons of the month') }}</h3>
        @can('hourly-attendance.view')
        <a href="{{ route('admin.hourly-attendance.index') }}" class="border border-gray-300 hover:bg-gray-50 px-3 py-2 rounded-lg text-sm">{{ __('Register of lessons') }}</a>
        @endcan
    </div>

    <form method="GET" class="bg-white rounded-xl shadow-sm border border-gray-200 p-4 flex flex-wrap items-end gap-3 text-sm">
        <div><label class="block text-xs text-gray-500 mb-1">{{ __('Month') }}</label><input type="month" name="month" value="{{ $month }}" class="px-3 py-2 border border-gray-300 rounded-lg"></div>
        <button class="bg-blue-500 hover:bg-blue-600 text-white px-4 py-2 rounded-lg font-medium">{{ __('Filter') }}</button>
    </form>

    <div class="bg-white rounded-xl shadow-sm border border-gray-200 overflow-x-auto">
        <table class="w-full text-sm">
            <thead class="bg-gray-50 text-xs text-gray-500 uppercase tracking-wider">
                <tr>
                    <th class="px-4 py-3 text-left">{{ __('Staff') }}</th>
                    @foreach($statuses as $label)<th class="px-4 py-3 text-right">{{ __($label) }}</th>@endforeach
                    <th class="px-4 py-3 text-right">{{ __('Hours to pay') }}</th>
                    <th class="px-4 py-3"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
                @forelse($rows as $r)
                <tr class="hover:bg-gray-50">
                    <td class="px-4 py-3 font-medium text-gray-900">{{ $r->user->full_name }} <span class="text-xs text-gray-400">{{ $r->user->staff_id }}</span></td>
                    @foreach(array_keys($statuses) as $key)<td class="px-4 py-3 text-right tabular-nums">{{ $r->counts->get($key, 0) ?: '—' }}</td>@endforeach
                    <td class="px-4 py-3 text-right font-semibold tabular-nums">{{ \App\Models\HourlyRate::plain($r->hours) }}
                        @if($r->untimed)<span class="block text-xs font-normal text-amber-700">{{ trans_choice(':count lesson without times is not counted|:count lessons without times are not counted', $r->untimed, ['count' => $r->untimed]) }}</span>@endif</td>
                    <td class="px-4 py-3 text-right"><a href="{{ route('admin.hourly-attendance.details', ['staff' => $r->user->id, 'month' => $month]) }}" class="text-blue-600 hover:underline">{{ __('Lessons') }}</a></td>
                </tr>
                @empty
                <tr><td colspan="{{ count($statuses) + 3 }}" class="px-4 py-8 text-center text-gray-500">{{ __('Nobody is paid by the hour. On the staff record, choose the salary type "Hourly".') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
