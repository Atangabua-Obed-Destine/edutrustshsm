@extends('layouts.admin')
@section('title', __('Outside candidates'))

@section('content')
<div class="max-w-6xl mx-auto space-y-6">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <h1 class="text-2xl font-bold text-gray-800">{{ __('Outside candidates') }}</h1>
            <p class="text-sm text-gray-500 mt-1">{{ __('People who are not pupils of the school and register for the GCE at this centre. They appear in no list of pupils.') }}</p>
        </div>
        @if(\App\Support\GceCentre::enabled())
        @can('gce-external.enter')
        <a href="{{ route('admin.gce.external.create') }}" class="bg-indigo-600 hover:bg-indigo-700 text-white text-sm font-medium rounded-lg px-4 py-2">{{ __('Add an outside candidate') }}</a>
        @endcan
        @else
        <span class="text-xs text-amber-700 bg-amber-50 border border-amber-100 rounded-lg px-3 py-2">{{ __('The school is not an approved centre at the moment: records can be read, not added.') }}</span>
        @endif
    </div>

    @include('admin.gce._flash')

    <form method="GET" class="flex gap-2">
        <input type="search" name="q" value="{{ $term }}" placeholder="{{ __('Name, ID card or phone') }}" class="border w-full sm:w-80 rounded-lg border-gray-200 text-sm">
        <button type="submit" class="text-sm font-medium border border-gray-200 hover:bg-gray-50 rounded-lg px-4 py-2">{{ __('Search') }}</button>
    </form>

    <div class="bg-white rounded-xl border border-gray-100 overflow-x-auto">
        <table class="w-full text-sm">
            <thead class="bg-gray-50 text-xs uppercase tracking-wide text-gray-500">
                <tr>
                    <th class="px-4 py-3 text-left">{{ __('Name') }}</th>
                    <th class="px-4 py-3 text-left">{{ __('Date of Birth') }}</th>
                    <th class="px-4 py-3 text-left">{{ __('ID card') }}</th>
                    <th class="px-4 py-3 text-left">{{ __('Phone') }}</th>
                    <th class="px-4 py-3 text-center">{{ __('Entries') }}</th>
                    <th class="px-4 py-3 text-left">{{ __('Papers') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-50">
                @forelse($people as $person)
                <tr class="hover:bg-gray-50">
                    <td class="px-4 py-3"><a href="{{ route('admin.gce.external.show', $person) }}" class="font-medium text-indigo-600 hover:underline">{{ $person->full_name }}</a></td>
                    <td class="px-4 py-3">{{ format_date($person->date_of_birth) }}</td>
                    <td class="px-4 py-3 font-mono text-xs">{{ $person->id_card_number ?: '—' }}</td>
                    <td class="px-4 py-3">{{ $person->phone ?: '—' }}</td>
                    <td class="px-4 py-3 text-center">{{ $person->entries_count }}</td>
                    <td class="px-4 py-3 text-xs">
                        @php($missing = count($person->missingDocuments()))
                        <span class="{{ $missing ? 'text-amber-600' : 'text-emerald-600' }}">{{ $missing ? trans_choice('{1} one missing|[2,*] :count missing', $missing, ['count' => $missing]) : __('complete') }}</span>
                    </td>
                </tr>
                @empty
                <tr><td colspan="6" class="px-4 py-12 text-center text-sm text-gray-400">{{ __('No outside candidate yet.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    {{ $people->links() }}
</div>
@endsection
