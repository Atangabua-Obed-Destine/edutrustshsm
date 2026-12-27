@extends('layouts.admin')
@section('title', __('Data Migration'))
@section('breadcrumb', __('Academic > Data Migration'))

@section('content')
<?php
    $steps = [
        [__('Read the guide and send the data pack to the school'), __('The workbook is made from this school\'s own classes, subjects and fees, with one sheet per file the school hands back.'), [[__('Guide'), route('admin.data-migration.guide')], [__('Data pack (Excel)'), route('admin.data-migration.pack')]]],
        [__('Finish the set-up'), __('Classes, subjects, fees, budget lines and kinds of income and expense, as a school of this level usually has them.'), [[__('Finish the set-up'), route('admin.school-standard.index')]]],
        [__('Check the classes and the class fees'), __('Every fee the school charges, by class, before any pupil is registered: registering a pupil bills them.'), [[__('Classes'), route('admin.class-sections.index')], [__('Fee Structures'), route('admin.fee-structures.index')]]],
        [__('Register the pupils on the roll today'), __('One file per class, from the data pack.'), [[__('Bulk Upload'), route('admin.bulk-upload.index')]]],
    ];
    if ($earlier->isNotEmpty()) {
        $steps[] = [__('Pupils who changed class or have left this year'), __('Only the exceptions: everyone else is taken to have been in the same class all year.'), [[__('Earlier places'), route('admin.data-migration.marks').'#places']]];
    }
    $steps[] = [__('Fees paid before the switch'), __('Every receipt already given this year, so no parent is asked twice.'), [[__('Fees Paid Before the Switch'), route('admin.prior-payments.index')]]];
    $steps[] = [__('Past years and what is still owed from them'), __('Only if the school wants its earlier years here: where pupils were, results as proclaimed, unpaid fees.'), [[__('Past Years'), route('admin.past-years.index')]]];
    if ($earlier->isNotEmpty()) {
        $steps[] = [__('Marks of the terms that are over'), __(':terms: sequence by sequence for each class, then approved and worked out. Nursery classes: the ratings of each term.', ['terms' => $earlier->pluck('name')->implode(', ')]), [[__('Marks of earlier terms'), route('admin.data-migration.marks')]]];
    }
    $steps[] = [__('Staff'), __('One file for all staff, with their pay. Each gets a login and a temporary password to print.'), [[__('Import staff'), route('admin.data-migration.staff')]]];
    $steps[] = [__('Who teaches what'), __('So teachers enter the marks of their own classes.'), [[__('Teaching Assignments'), route('admin.teaching-assignments.index')]]];
    $steps[] = [__('Parent logins'), __('A printed slip for each parent, with a link and its QR code.'), [[__('Parent slips'), route('admin.data-migration.parents')]]];
    $steps[] = [__('Cash boxes, banks and the opening entry'), __('The accountant adds each cash box and bank and posts one opening entry with the balances of the day.'), [[__('Payment Accounts'), route('admin.payment-account.index')], [__('New journal entry'), route('admin.journal-entries.create')]]];
    $steps[] = [__('Check the figures with the school and sign'), __('Below: pupils, fees expected, paid and owed, against the school\'s own registers and books.'), []];
    $colour = ['ok' => 'bg-green-100 text-green-800', 'warn' => 'bg-amber-100 text-amber-800', 'todo' => 'bg-red-100 text-red-800'];
    $word = ['ok' => __('Done'), 'warn' => __('Look at it'), 'todo' => __('To do')];
?>
<div class="max-w-5xl mx-auto space-y-6">
    <div>
        <h2 class="text-lg font-semibold text-gray-800">{{ __('Data Migration') }}</h2>
        <p class="text-sm text-gray-500 mt-1">{{ __('Bringing in a school that is already running, in whatever term it is. Follow the steps in order; the check at the bottom says what is still missing.') }}</p>
        @if($session && $term)
            <p class="text-sm text-gray-600 mt-2">{{ __('The school joins in :term of :year.', ['term' => $term->name, 'year' => $session->name]) }}
                @if($earlier->isNotEmpty()) {{ __('Terms already over: :terms.', ['terms' => $earlier->pluck('name')->implode(', ')]) }} @endif</p>
        @endif
    </div>

    @if($signed)
        <div class="bg-green-50 border border-green-200 rounded-xl p-4 text-sm text-green-800">
            {{ __('Signed by :name on :date: the school works in this system.', ['name' => $signed['by'] ?? '—', 'date' => $signed['at'] ?? '—']) }}
            @if(!empty($signed['note']))<span class="block text-green-700 mt-1">{{ $signed['note'] }}</span>@endif
        </div>
    @endif

    <div class="bg-white rounded-xl shadow-sm border border-gray-200 divide-y divide-gray-100">
        @foreach($steps as $i => $step)
            <div class="p-4 flex flex-col sm:flex-row sm:items-center gap-3">
                <div class="flex-1">
                    <p class="font-medium text-gray-800">{{ $i + 1 }}. {{ $step[0] }}</p>
                    <p class="text-sm text-gray-500">{{ $step[1] }}</p>
                </div>
                <div class="flex flex-wrap gap-2">
                    @foreach($step[2] as $link)
                        <a href="{{ $link[1] }}" class="px-3 py-1.5 rounded-lg border border-gray-300 text-sm text-gray-700 hover:bg-gray-50">{{ $link[0] }}</a>
                    @endforeach
                </div>
            </div>
        @endforeach
    </div>

    <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6 space-y-3">
        <h3 class="font-semibold text-gray-800">{{ __('Go-live check') }}</h3>
        <table class="w-full text-sm">
            <tbody class="divide-y divide-gray-100">
            @foreach($checks as $c)
                <tr data-check="{{ $c['key'] }}" data-state="{{ $c['state'] }}">
                    <td class="py-2 pr-3 font-medium text-gray-700">{{ $c['label'] }}</td>
                    <td class="py-2 pr-3"><span class="px-2 py-0.5 rounded text-xs font-medium {{ $colour[$c['state']] }}">{{ $word[$c['state']] }}</span></td>
                    <td class="py-2 pr-3 text-gray-600">{{ $c['detail'] }}</td>
                    <td class="py-2 text-right">@if($c['route'] && \Illuminate\Support\Facades\Route::has($c['route']))<a href="{{ route($c['route']) }}" class="text-teal-700 hover:underline">{{ __('Open') }}</a>@endif</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>

    @if($figures)
    <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6 space-y-4">
        <h3 class="font-semibold text-gray-800">{{ __('The figures to compare with the school\'s books') }}</h3>
        <div class="grid grid-cols-2 sm:grid-cols-4 gap-4 text-sm">
            <div><p class="text-xs text-gray-500 uppercase">{{ __('Pupils') }}</p><p class="text-xl font-bold text-gray-800 tabular-nums">{{ number_format($figures['pupils']) }}</p><p class="text-xs text-gray-500">{{ __(':boys boys, :girls girls', ['boys' => $figures['boys'], 'girls' => $figures['girls']]) }}</p></div>
            <div><p class="text-xs text-gray-500 uppercase">{{ __('Fees expected this year') }}</p><p class="text-xl font-bold text-gray-800 tabular-nums">{{ format_amount($figures['expected']) }}</p></div>
            <div><p class="text-xs text-gray-500 uppercase">{{ __('Paid') }}</p><p class="text-xl font-bold text-gray-800 tabular-nums">{{ format_amount($figures['paid']) }}</p><p class="text-xs text-gray-500">{{ __(':count old receipts, :total', ['count' => $figures['prior_count'], 'total' => format_amount($figures['prior_total'])]) }}</p></div>
            <div><p class="text-xs text-gray-500 uppercase">{{ __('Still owed this year') }}</p><p class="text-xl font-bold text-gray-800 tabular-nums">{{ format_amount($figures['owed']) }}</p></div>
            <div><p class="text-xs text-gray-500 uppercase">{{ __('Owed from past years') }}</p><p class="text-xl font-bold text-gray-800 tabular-nums">{{ format_amount($figures['earlier_owed']) }}</p></div>
            <div><p class="text-xs text-gray-500 uppercase">{{ __('Staff') }}</p><p class="text-xl font-bold text-gray-800 tabular-nums">{{ number_format($figures['staff']) }}</p></div>
            <div><p class="text-xs text-gray-500 uppercase">{{ __('Cash and bank') }}</p><p class="text-xl font-bold text-gray-800 tabular-nums">{{ format_amount($figures['cash']) }}</p></div>
        </div>
        @if($figures['classes']->isNotEmpty())
        <table class="w-full text-sm">
            <thead><tr class="text-left text-xs text-gray-500 uppercase"><th class="py-1">{{ __('Class') }}</th><th class="py-1 text-right">{{ __('Pupils') }}</th><th class="py-1 text-right">{{ __('Boys') }}</th><th class="py-1 text-right">{{ __('Girls') }}</th></tr></thead>
            <tbody class="divide-y divide-gray-100">
            @foreach($figures['classes'] as $row)
                <tr><td class="py-1">{{ $row->class }}</td><td class="py-1 text-right tabular-nums">{{ $row->pupils }}</td><td class="py-1 text-right tabular-nums">{{ $row->boys }}</td><td class="py-1 text-right tabular-nums">{{ $row->girls }}</td></tr>
            @endforeach
            </tbody>
        </table>
        @endif

        @can('data-migration.sign-off')
        <?php $confirmSign = ['title' => __('Sign the figures?'), 'warning' => __('Sign only when the head and the bursar have compared these figures with the registers and the cash books, and they agree.'), 'tick' => __('We compared them and they agree.'), 'confirm' => __('Yes, sign')]; ?>
        <form method="POST" action="{{ route('admin.data-migration.sign-off') }}" class="space-y-2 border-t border-gray-100 pt-4" data-confirm='@json($confirmSign)'>
            @csrf
            <label class="block text-sm font-medium text-gray-700">{{ __('Who compared them, and with what') }}</label>
            <textarea name="note" rows="2" required maxlength="1000" class="w-full rounded-lg border border-gray-300 text-sm" placeholder="{{ __('For example: the principal and the bursar, with the class registers and the fees book, on 10 January') }}"></textarea>
            @error('note') <p class="text-xs text-red-500">{{ $message }}</p> @enderror
            <button type="submit" class="px-5 py-2 rounded-lg bg-teal-600 text-white text-sm font-medium hover:bg-teal-700">{{ __('Sign: the figures agree') }}</button>
        </form>
        @endcan
    </div>
    @endif
</div>
@endsection
