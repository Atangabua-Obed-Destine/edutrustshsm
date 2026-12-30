{{-- One checklist: done, still to do, or advice (orange, does not hold the change back). --}}
<section class="bg-white rounded-xl shadow-sm border border-gray-200 overflow-hidden">
    <header class="px-5 py-3 border-b border-gray-100">
        <h3 class="font-semibold text-gray-800">{{ $title }}</h3>
    </header>
    <ul class="divide-y divide-gray-100">
        @foreach($checks as $c)
            <li class="px-5 py-3 flex items-start gap-3">
                <span class="mt-0.5 shrink-0 inline-flex items-center justify-center w-5 h-5 rounded-full text-xs font-bold
                    {{ $c['ok'] ? 'bg-emerald-100 text-emerald-700' : ($c['advice'] ? 'bg-amber-100 text-amber-700' : 'bg-red-100 text-red-700') }}">
                    {{ $c['ok'] ? '✓' : ($c['advice'] ? '!' : '✕') }}
                </span>
                <div class="flex-1 min-w-0">
                    <p class="text-sm {{ $c['ok'] ? 'text-gray-600' : 'text-gray-800 font-medium' }}">
                        {{ $c['label'] }}
                        @if(! $c['ok'] && $c['advice'])<span class="text-xs font-normal text-amber-700">({{ __('advice') }})</span>@endif
                    </p>
                    @if($c['detail'])
                        <p class="text-xs text-gray-500 mt-0.5">{{ $c['detail'] }}</p>
                    @endif
                </div>
                @if(! $c['ok'] && $c['route'])
                    <a href="{{ $c['route'] }}" class="shrink-0 text-xs text-teal-700 underline">{{ __('Open') }}</a>
                @endif
            </li>
        @endforeach
    </ul>
</section>
