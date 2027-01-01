@extends('layouts.admin')
@section('title', $person->full_name)

@section('content')
<div class="max-w-5xl mx-auto space-y-6">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div class="flex items-start gap-4">
            @if($person->photo)
                <img src="{{ private_file_url('gce-external', $person, 'photo') }}" alt="" class="w-16 h-20 object-cover rounded-lg border border-gray-100">
            @endif
            <div>
                <a href="{{ route('admin.gce.external.index') }}" class="text-xs text-gray-400 hover:text-gray-600">&larr; {{ __('Outside candidates') }}</a>
                <h1 class="text-2xl font-bold text-gray-800 mt-1">{{ $person->full_name }}</h1>
                <p class="text-sm text-gray-500 mt-1">
                    {{ __($person->gender === 'male' ? 'Male' : 'Female') }} · {{ __('born :date', ['date' => format_date($person->date_of_birth)]) }}@if($person->place_of_birth), {{ $person->place_of_birth }}@endif
                    @if($person->id_card_number) · {{ __('ID card') }} {{ $person->id_card_number }} @endif
                    @if($person->phone) · {{ $person->phone }} @endif
                </p>
            </div>
        </div>
        @if(\App\Support\GceCentre::enabled())
        @can('gce-external.enter')
        <div class="flex gap-2">
            <a href="{{ route('admin.gce.external.edit', $person) }}" class="text-sm font-medium border border-gray-200 hover:bg-gray-50 rounded-lg px-4 py-2">{{ __('Edit') }}</a>
            @if($person->entries->isEmpty())
            <form method="POST" action="{{ route('admin.gce.external.destroy', $person) }}" data-ask="{{ __('Remove this person?') }}">
                @csrf @method('DELETE')
                <button type="submit" class="text-sm font-medium text-red-600 border border-red-200 hover:bg-red-50 rounded-lg px-4 py-2">{{ __('Remove') }}</button>
            </form>
            @endif
        </div>
        @endcan
        @endif
    </div>

    @include('admin.gce._flash')

    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
        <div class="bg-white rounded-xl border border-gray-100 p-5">
            <h2 class="text-sm font-semibold text-gray-700 mb-3">{{ __('Papers') }}</h2>
            <ul class="text-sm space-y-1">
                @foreach(\App\Models\GceExternalCandidate::DOCUMENTS as $key => $label)
                    @php($has = ! empty(($person->documents ?? [])[$key]))
                    <li class="{{ $has ? 'text-emerald-700' : 'text-amber-700' }}">{{ $has ? '✓' : '✗' }} {{ __($label) }}</li>
                @endforeach
            </ul>
            @if($person->notes)<p class="text-xs text-gray-500 mt-3">{{ $person->notes }}</p>@endif
        </div>

        <div class="bg-white rounded-xl border border-gray-100 p-5 space-y-3">
            <h2 class="text-sm font-semibold text-gray-700">{{ __('Earlier GCE results') }}</h2>
            <p class="text-xs text-gray-500">{{ __('Passes count for single-subject entries, compulsory subjects already passed, and A Level.') }}</p>
            <table class="w-full text-sm">
                @forelse($person->priorResults as $result)
                <tr class="border-b border-gray-50">
                    <td class="py-1">{{ $result->exam_year }}</td>
                    <td class="py-1">{{ $result->level === 'a_level' ? __('A Level') : __('O Level') }}</td>
                    <td class="py-1">{{ $result->subject }}</td>
                    <td class="py-1 font-semibold {{ $result->isPass() ? 'text-emerald-700' : 'text-gray-400' }}">{{ $result->grade }}</td>
                    <td class="py-1 text-right">
                        @if(\App\Support\GceCentre::enabled())
                        @can('gce-external.enter')
                        <form method="POST" action="{{ route('admin.gce.external.results.destroy', [$person, $result]) }}" data-ask="{{ __('Remove this result?') }}">
                            @csrf @method('DELETE')
                            <button type="submit" class="text-xs text-red-500">{{ __('Remove') }}</button>
                        </form>
                        @endcan
                        @endif
                    </td>
                </tr>
                @empty
                <tr><td class="py-2 text-gray-400">{{ __('None recorded.') }}</td></tr>
                @endforelse
            </table>
            @if(\App\Support\GceCentre::enabled())
            @can('gce-external.enter')
            <form method="POST" action="{{ route('admin.gce.external.results.store', $person) }}" class="grid grid-cols-2 sm:grid-cols-5 gap-2">
                @csrf
                <input type="number" name="exam_year" required min="1970" max="{{ now()->year }}" placeholder="{{ __('Year') }}" class="rounded-lg border-gray-200 text-sm">
                <select name="level" class="rounded-lg border-gray-200 text-sm">
                    <option value="o_level">{{ __('O Level') }}</option>
                    <option value="a_level">{{ __('A Level') }}</option>
                </select>
                <input type="text" name="subject" required maxlength="150" placeholder="{{ __('Subject') }}" class="rounded-lg border-gray-200 text-sm sm:col-span-2">
                <div class="flex gap-1">
                    <input type="text" name="grade" required maxlength="5" placeholder="{{ __('Grade') }}" class="w-16 rounded-lg border-gray-200 text-sm">
                    <button type="submit" class="text-sm font-medium border border-gray-200 hover:bg-gray-50 rounded-lg px-3">+</button>
                </div>
            </form>
            @endcan
            @endif
        </div>
    </div>

    <div class="bg-white rounded-xl border border-gray-100 p-5 space-y-3">
        <h2 class="text-sm font-semibold text-gray-700">{{ __('Entries') }}</h2>
        <table class="w-full text-sm">
            @forelse($person->entries as $entry)
            <tr class="border-b border-gray-50">
                <td class="py-2"><a href="{{ route('admin.gce.candidates.edit', $entry) }}" class="text-indigo-600 hover:underline">{{ $entry->registrationSession?->name }}</a></td>
                <td class="py-2 font-mono text-xs">{{ $entry->candidate_number }}</td>
                <td class="py-2 text-xs">{{ $entry->subjects->pluck('code')->join(', ') }}</td>
                <td class="py-2">{{ __(ucfirst($entry->status)) }}</td>
                <td class="py-2 text-right tabular-nums">{{ format_amount($entry->amount_paid) }} / {{ format_amount($entry->fee_amount) }}</td>
            </tr>
            @empty
            <tr><td class="py-2 text-gray-400">{{ __('Not entered for any series yet.') }}</td></tr>
            @endforelse
        </table>
        @if(\App\Support\GceCentre::enabled() && $series->isNotEmpty())
        @can('gce-external.enter')
        <div class="flex flex-wrap gap-2 pt-2">
            @foreach($series as $s)
            <a href="{{ route('admin.gce.candidates.create', [$s, 'external' => $person->id]) }}#external" class="text-sm font-medium border border-gray-200 hover:bg-gray-50 rounded-lg px-3 py-1.5">{{ __('Enter for :series', ['series' => $s->name]) }}</a>
            @endforeach
        </div>
        @endcan
        @endif
    </div>
</div>
@endsection
