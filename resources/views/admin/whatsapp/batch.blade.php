@extends('layouts.admin')
@section('title', $batch->title)
@section('breadcrumb', __('WhatsApp messages') . ' > ' . $batch->title)

@section('content')
@include('admin.whatsapp._style')
@php
    use App\Models\WhatsAppBatch;
    use App\Services\WhatsApp\Texts;
    $toCheck = $batch->status === WhatsAppBatch::CHECK;
    $may = $toCheck && auth()->user()->can('whatsapp.send');
    $left = collect($batch->left_out ?? [])->groupBy('why')->sortByDesc(fn ($g) => $g->count());
    $closed = \App\Services\WhatsApp\Outbox::closedNow($account, now());
    $tone = ['waiting' => 'acc', 'sending' => 'acc', 'sent' => 'good', 'delivered' => 'good', 'read' => 'good', 'failed' => 'bad', 'unsure' => 'warn'];
    $footers = array_map(Texts::footer(...), Texts::LANGUAGES);
@endphp
<div class="wo">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold text-gray-800">{{ $batch->title }}</h2>
            <p class="wo-sub">
                @if($toCheck) {{ __('Nothing has been sent. Untick whoever should not get it, then let it go.') }}
                @elseif($batch->status === WhatsAppBatch::DROPPED) {{ __('Dropped :when. Nobody was written to.', ['when' => format_date($batch->decided_at, true)]) }}
                @elseif($batch->decider) {{ __('Let go by :name, :when.', ['name' => $batch->decider->full_name, 'when' => format_date($batch->decided_at, true)]) }}
                @else {{ __('Sent by itself, :when.', ['when' => format_date($batch->created_at, true)]) }}
                @endif
            </p>
        </div>
        <a class="wo-btn" href="{{ route('admin.whatsapp.index') }}">{{ __('All messages') }}</a>
    </div>

    @error('messages')<div class="wo-note bad" role="alert">{{ $message }}</div>@enderror
    @if($toCheck && ! $account->ready())<div class="wo-note bad">{{ $account->trouble() ?? __('WhatsApp is switched off, so these messages would wait until it is on again.') }}</div>@endif

    <form method="post" action="{{ route('admin.whatsapp.let-go', $batch) }}">
        @csrf
        <div class="wo-card" style="padding:0">
            <div class="wo-wrap">
                <table class="wo-table fold">
                    <thead><tr>
                        @if($may)<th style="width:46px"><input class="wo-tick" type="checkbox" id="woAll" checked aria-label="{{ __('Tick everybody') }}"></th>@endif
                        <th>{{ __('Person') }}</th><th>{{ __('What they will read') }}</th>@unless($toCheck)<th>{{ __('What became of it') }}</th>@endunless
                    </tr></thead>
                    <tbody>
                    @foreach($messages as $m)
                        <tr>
                            @if($may)<td><input class="wo-tick wo-one" type="checkbox" name="messages[]" value="{{ $m->id }}" id="m{{ $m->id }}" checked></td>@endif
                            <td><label for="m{{ $m->id }}" class="font-semibold text-gray-800">{{ $m->personName() ?: '—' }}</label><small class="whitespace-nowrap">{{ \App\Support\WhatsAppNumber::show($m->number) }}</small></td>
                            <td class="wo-say" style="min-width:240px;max-width:70ch">{{ trim(str_replace($footers, '', $m->body)) }}</td>
                            @unless($toCheck)<td><span class="wo-pill {{ $tone[$m->status] ?? '' }}">{{ $m->statusLabel() }}</span>@if($m->error)<small>{{ $m->error }}</small>@endif</td>@endunless
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            @if($may)
            <div class="wo-row" style="padding:14px 18px;border-top:1px solid #e5e7eb">
                <button class="wo-btn go" id="woGo">{{ trans_choice('{1} Send to 1 person|[2,*] Send to :count people', $messages->count(), ['count' => $messages->count()]) }}</button>
                <span class="wo-small">{{ $closed ? $closed.' '.__('They will go after that.') : __('They leave one after the other over the next minutes. Whoever has paid by then is left out.') }}</span>
            </div>
            @endif
        </div>
    </form>

    @if($may)
    <form method="post" action="{{ route('admin.whatsapp.drop', $batch) }}" data-ask="{{ __('Drop the whole list? Nobody on it will be written to.') }}">
        @csrf
        <button class="wo-btn bad">{{ __('Drop the whole list') }}</button>
    </form>
    @endif

    @if($left->isNotEmpty())
    <section>
        <h3 class="wo-h">{{ __('Left out') }}</h3>
        <div class="wo-card">
            @foreach($left as $why => $people)
            <details class="mb-2"><summary>{{ $why }} ({{ $people->count() }})</summary><p class="wo-say wo-small mt-2">{{ $people->pluck('name')->sort()->implode(', ') }}</p></details>
            @endforeach
        </div>
    </section>
    @endif
</div>
@endsection

@if($may)
@push('scripts')
<script>
(function () {
    var all = document.getElementById('woAll'), ones = [].slice.call(document.querySelectorAll('.wo-one')), go = document.getElementById('woGo');
    var ONE = @js(__('Send to 1 person')), MANY = @js(__('Send to :n people')), NONE = @js(__('Tick at least one person'));
    function count() {
        var n = ones.filter(function (o) { return o.checked; }).length;
        go.disabled = !n;
        go.textContent = n ? (n === 1 ? ONE : MANY.replace(':n', n)) : NONE;
        all.checked = n === ones.length;
        all.indeterminate = n > 0 && n < ones.length;
    }
    all.addEventListener('change', function () { ones.forEach(function (o) { o.checked = all.checked; }); count(); });
    ones.forEach(function (o) { o.addEventListener('change', count); });
    count();
})();
</script>
@endpush
@endif
