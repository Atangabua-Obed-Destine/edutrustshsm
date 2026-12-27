@extends('layouts.admin')
@section('title', __('WhatsApp messages'))
@section('breadcrumb', __('WhatsApp messages'))

@section('content')
@include('admin.whatsapp._style')
@php
    use App\Models\WhatsAppAccount;
    use App\Support\WhatsAppNumber;
    $practice = WhatsAppAccount::practice();
    $tone = ['waiting' => 'acc', 'sending' => 'acc', 'sent' => 'good', 'delivered' => 'good', 'read' => 'good', 'failed' => 'bad', 'unsure' => 'warn'];
    $limit = $account->dailyLimit();
    $trouble = $account->trouble();
@endphp
<div class="wo">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold text-gray-800">{{ __('WhatsApp messages') }}</h2>
            <p class="wo-sub">
                @if($practice) {{ __('Practice system: messages are prepared here, but nothing is ever really sent.') }}
                @elseif(! $account->connected()) {{ __('The school\'s number is not connected yet, so the system sends nothing by itself. The green "Send on WhatsApp" buttons work all the same: they open your own WhatsApp.') }}
                @elseif(! $account->enabled) {{ __('Switched off: the system sends nothing by itself.') }}
                @else {{ __('The system writes from :number.', ['number' => $account->display_number ?: __('the school\'s number')]) }}
                @endif
            </p>
        </div>
        <div class="wo-row">
            <a class="wo-btn" href="{{ route('admin.whatsapp.families') }}">{{ __('Who agreed to WhatsApp') }}</a>
            @can('whatsapp.setting')<a class="wo-btn" href="{{ route('admin.whatsapp-settings.show') }}">{{ __('Settings') }}</a>@endcan
        </div>
    </div>

    @if($trouble)
        <div class="wo-note bad" role="alert"><b>{{ __('Sending has stopped.') }}</b> {{ $trouble }}
            @can('whatsapp.setting') <a href="{{ route('admin.whatsapp-settings.show') }}#connection">{{ __('Put it right') }}</a> @else {{ __('Tell whoever looks after the WhatsApp settings.') }} @endcan
        </div>
    @endif

    <div class="wo-card wo-sum">
        <span><b>{{ $waiting }}</b> {{ __('waiting to go') }}</span>
        @if($account->ready())<span><b>{{ $today }}</b> {{ $limit === PHP_INT_MAX ? __('people written to in the last 24 hours') : __('of :n people allowed in 24 hours', ['n' => number_format($limit, 0, '', ' ')]) }}</span>@endif
        <span><b>{{ $families['yes'] }}</b> {{ __('of :n parents said yes, :no said no', ['n' => $families['all'], 'no' => $families['no']]) }}</span>
    </div>
    @if($waiting && $closed)<div class="wo-note">{{ $closed }} {{ __('What is waiting goes after that.') }}</div>@endif

    @if($lists->isNotEmpty())
    <section>
        <h3 class="wo-h">{{ __('Lists to check') }}</h3>
        @foreach($lists as $list)
        <div class="wo-card flex flex-wrap items-center justify-between gap-3 mb-3">
            <div>
                <b class="text-gray-800">{{ $list->title }}</b>
                <p class="wo-small">{{ trans_choice('{1} 1 message|[2,*] :count messages', $list->messages_count, ['count' => $list->messages_count]) }}@if($list->left_out), {{ trans_choice('{1} 1 left out|[2,*] :count left out', count($list->left_out), ['count' => count($list->left_out)]) }}@endif.
                {{ __('Made :when. Dropped by itself if nobody checks it by :date.', ['when' => $list->created_at->diffForHumans(), 'date' => format_date($list->created_at->copy()->addDays(\App\Models\WhatsAppBatch::KEEP_DAYS + 1))]) }}</p>
            </div>
            <a class="wo-btn main" href="{{ route('admin.whatsapp.batch', $list) }}">{{ auth()->user()->can('whatsapp.send') ? __('Check the list') : __('See the list') }}</a>
        </div>
        @endforeach
    </section>
    @endif

    @if($replies->isNotEmpty())
    <section id="replies">
        <h3 class="wo-h">{{ __('What people wrote back') }}</h3>
        <div class="wo-card" style="padding-top:4px;padding-bottom:4px">
            @foreach($replies as $r)
            <div class="wo-reply">
                <b class="text-gray-800">{{ $r->personName() ?: __('Unknown number') }}</b>
                <span class="wo-small">{{ WhatsAppNumber::show($r->number) }}, {{ format_date($r->sent_at, true) }}</span>
                <blockquote>{{ $r->body }}</blockquote>
                @can('whatsapp.send')
                @if($r->sent_at && $r->sent_at->gt(now()->subDay()) && $account->ready())
                <form method="post" action="{{ route('admin.whatsapp.reply', $r) }}" class="mb-2">
                    @csrf
                    <input type="hidden" name="for" value="{{ $r->id }}">
                    <textarea class="wo-in" name="text" rows="2" maxlength="1000" required aria-label="{{ __('Your answer to :name', ['name' => $r->personName() ?: $r->number]) }}" placeholder="{{ __('Write an answer. It goes at once, from the school\'s number.') }}">{{ (int) old('for') === $r->id ? old('text') : '' }}</textarea>
                    <button class="wo-btn go mt-2">{{ __('Send answer') }}</button>
                </form>
                @else
                <p class="wo-small mb-2">{{ __('WhatsApp only lets the school answer within a day of their message. Phone them instead.') }}</p>
                @endif
                <form method="post" action="{{ route('admin.whatsapp.seen', $r) }}">@csrf<button class="wo-btn">{{ __('Done, no answer needed') }}</button></form>
                @endcan
            </div>
            @endforeach
        </div>
    </section>
    @endif

    <section>
        <h3 class="wo-h">{{ __('Every message') }}</h3>
        <div class="flex flex-wrap items-center justify-between gap-3 mb-3">
            <nav class="wo-tabs" aria-label="{{ __('Show') }}">
                @foreach(['' => __('All'), 'waiting' => __('Waiting'), 'gone' => __('Sent'), 'problems' => __('Not sent'), 'hand' => __('Opened by hand')] as $key => $label)
                <a href="{{ route('admin.whatsapp.index', array_filter(['show' => $key, 'q' => $word])) }}" @if((string) $show === $key) aria-current="page" @endif>{{ $label }}</a>
                @endforeach
            </nav>
            <form method="get" action="{{ route('admin.whatsapp.index') }}" class="wo-row">
                @if($show)<input type="hidden" name="show" value="{{ $show }}">@endif
                <input class="wo-in" type="search" name="q" value="{{ $word }}" placeholder="{{ __('Name or phone number') }}" aria-label="{{ __('Name or phone number') }}">
                <button class="wo-btn">{{ __('Search') }}</button>
            </form>
        </div>
        <div class="wo-card" style="padding:0">
            <div class="wo-wrap">
                <table class="wo-table fold">
                    <thead><tr><th>{{ __('When') }}</th><th>{{ __('Person') }}</th><th>{{ __('Message') }}</th><th>{{ __('What became of it') }}</th></tr></thead>
                    <tbody>
                    @forelse($messages as $m)
                        <tr>
                            <td class="whitespace-nowrap">{{ format_date($m->sent_at ?? $m->created_at, true) }}</td>
                            <td>{{ $m->personName() ?: '—' }}<small>{{ WhatsAppNumber::show($m->number) }}@if($m->student && $m->person_id) · {{ $m->student->full_name }}@endif</small></td>
                            <td><details><summary>{{ \App\Services\WhatsApp\Texts::label($m->kind) }}</summary><div class="wo-say mt-2">{{ $m->body }}</div></details></td>
                            <td>
                                <span class="wo-pill {{ $tone[$m->status] ?? '' }}">{{ $m->statusLabel() }}</span>
                                @if($m->error)<small>{{ $m->error }}</small>@endif
                                @if($m->status === 'waiting' && $m->send_after?->isFuture())<small>{{ __('Not before :time', ['time' => format_date($m->send_after, true)]) }}</small>@endif
                                @if($m->status === 'opened')<small>{{ __('by :name, in their own WhatsApp', ['name' => $m->creator?->full_name ?: '—']) }}</small>@endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="text-center" style="padding:32px;color:#6b7280">{{ $show || $word !== '' ? __('No message like that.') : __('No message yet.') }}</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div>
        @if($messages->hasPages())<div class="mt-4">{{ $messages->links() }}</div>@endif
    </section>
</div>
@endsection
