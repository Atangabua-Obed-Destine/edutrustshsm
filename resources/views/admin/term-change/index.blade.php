@extends('layouts.admin')
@section('title', __('Change of term'))
@section('breadcrumb', __('Academics > Change of term'))

@section('content')
<div class="space-y-5 max-w-4xl">

    <div>
        <h2 class="text-lg font-semibold text-gray-800">{{ __('Change of term') }}</h2>
        <p class="text-sm text-gray-500 mt-0.5">
            {{ __('What has to be done before the next term or the next school year, checked by the system. Each line opens the screen that settles it.') }}
        </p>
    </div>

    @if(! $year)
        <div class="bg-amber-50 border border-amber-200 rounded-xl px-4 py-3 text-sm text-amber-900">{{ __('No current academic year is set.') }}</div>
    @else
        <div class="bg-white rounded-xl shadow-sm border border-gray-200 px-5 py-4 flex flex-wrap gap-x-8 gap-y-2 text-sm">
            <div><span class="text-gray-500">{{ __('School year') }}:</span> <span class="font-semibold text-gray-800">{{ $year->name }}</span></div>
            <div><span class="text-gray-500">{{ __('Current term') }}:</span>
                <span class="font-semibold text-gray-800">{{ $term?->name ?? __('none') }}</span>
                @if($term)<span class="text-gray-500">({{ $term->start_date->translatedFormat('j M Y') }} – {{ $term->end_date->translatedFormat('j M Y') }})</span>@endif
            </div>
            @if($next)
                <div><span class="text-gray-500">{{ __('Next term') }}:</span> <span class="font-semibold text-gray-800">{{ $next->name }}</span>
                    <span class="text-gray-500">({{ $next->start_date->translatedFormat('j M Y') }})</span></div>
            @endif
        </div>

        @if($reminder)
            <div class="rounded-xl px-4 py-3 text-sm border {{ $reminder['tone'] === 'due' ? 'bg-orange-50 border-orange-200 text-orange-900' : 'bg-sky-50 border-sky-200 text-sky-900' }}">
                {{ $reminder['text'] }}
            </div>
        @endif

        {{-- After the change: the students follow the term. --}}
        @if($canTerm && $toMove > 0)
            <section class="bg-white rounded-xl shadow-sm border border-orange-300 overflow-hidden">
                <header class="px-5 py-3 border-b border-gray-100">
                    <h3 class="font-semibold text-gray-800">{{ __('Move every class into :term', ['term' => $term->name]) }}</h3>
                    <p class="text-xs text-gray-500 mt-0.5">{{ __('Each student keeps their class, stream, residence and subjects. Their place in the earlier term stays, with its marks and report card.') }}</p>
                </header>
                <div class="px-5 py-4 flex flex-wrap items-center justify-between gap-3">
                    <p class="text-sm text-gray-700">{{ trans_choice('{1} :count student is still on an earlier term.|[2,*] :count students are still on an earlier term.', $toMove, ['count' => $toMove]) }}</p>
                    @if($canMove)
                        <form method="POST" action="{{ route('admin.term-change.move') }}" data-ask="{{ __('Move every class into :term now?', ['term' => $term->name]) }}">
                            @csrf
                            <button type="submit" class="px-4 py-2 rounded-lg bg-teal-600 text-white text-sm font-medium hover:bg-teal-700">{{ __('Move every class into :term', ['term' => $term->name]) }}</button>
                        </form>
                    @else
                        <span class="text-xs text-gray-500">{{ __('Someone allowed to use Group Enrol does this.') }}</span>
                    @endif
                </div>
            </section>
        @endif

        {{-- Before the next term. --}}
        @if($canTerm && $next && ! $stale)
            @include('admin.term-change._checks', [
                'title' => __('Before :next', ['next' => $next->name]),
                'checks' => $termChecks,
            ])
            @php $open = collect($termChecks)->where('ok', false)->where('advice', false)->count(); @endphp
            <div class="bg-white rounded-xl shadow-sm border border-gray-200 px-5 py-4 flex flex-wrap items-center justify-between gap-3">
                <p class="text-sm text-gray-700">
                    {{ $open === 0
                        ? __('Everything is done. :next can be made current.', ['next' => $next->name])
                        : trans_choice('{1} :count thing is still open. You can still change the term, on purpose.|[2,*] :count things are still open. You can still change the term, on purpose.', $open, ['count' => $open]) }}
                </p>
                <form method="POST" action="{{ route('admin.term-change.switch') }}"
                      data-ask="{{ $open === 0
                          ? __('Make :next the current term?', ['next' => $next->name])
                          : __('Some work of :term is still open. Make :next the current term anyway?', ['term' => $term->name, 'next' => $next->name]) }}">
                    @csrf
                    <input type="hidden" name="term_id" value="{{ $next->id }}">
                    <button type="submit" class="px-4 py-2 rounded-lg {{ $open === 0 ? 'bg-teal-600 hover:bg-teal-700' : 'bg-gray-700 hover:bg-gray-800' }} text-white text-sm font-medium">{{ __('Make :next current', ['next' => $next->name]) }}</button>
                </form>
            </div>
        @endif

        {{-- The year changed but the terms kept last year's dates. --}}
        @if($canTerm && $stale)
            <section class="bg-white rounded-xl shadow-sm border border-orange-300 px-5 py-4 space-y-2">
                <h3 class="font-semibold text-gray-800">{{ __('Give the terms this year\'s dates') }}</h3>
                <p class="text-sm text-gray-700">{{ __(':year is current, but the terms still carry last year\'s dates. Edit each term\'s dates for :year, then make the First Term current.', ['year' => $year->name]) }}</p>
                <a href="{{ route('admin.terms.index') }}" class="inline-block text-sm text-teal-700 underline">{{ __('Open Terms') }}</a>
            </section>
        @endif

        {{-- The end of the school year. --}}
        @if($showYear)
            @include('admin.term-change._checks', [
                'title' => __('Before the next school year'),
                'checks' => $yearChecks,
            ])
            @if($nextYear)
                @php $openYear = collect($yearChecks)->where('ok', false)->where('advice', false)->count(); @endphp
                <div class="bg-white rounded-xl shadow-sm border border-gray-200 px-5 py-4 flex flex-wrap items-center justify-between gap-3">
                    <p class="text-sm text-gray-700">
                        {{ $openYear === 0
                            ? __(':year can be opened. Then give the terms their dates for :year and make the First Term current.', ['year' => $nextYear->name])
                            : trans_choice('{1} :count thing is still open before :year.|[2,*] :count things are still open before :year.', $openYear, ['count' => $openYear, 'year' => $nextYear->name]) }}
                    </p>
                    <form method="POST" action="{{ route('admin.sessions.activate', $nextYear) }}" data-ask="{{ __('Make :year the current school year?', ['year' => $nextYear->name]) }}">
                        @csrf
                        <button type="submit" class="px-4 py-2 rounded-lg {{ $openYear === 0 ? 'bg-teal-600 hover:bg-teal-700' : 'bg-gray-700 hover:bg-gray-800' }} text-white text-sm font-medium">{{ __('Make :year current', ['year' => $nextYear->name]) }}</button>
                    </form>
                </div>
            @endif
        @endif

        @if(! $canTerm && ! $showYear)
            <p class="text-sm text-gray-500">{{ __('Nothing here is for you to do yet.') }}</p>
        @endif
    @endif
</div>
@endsection
