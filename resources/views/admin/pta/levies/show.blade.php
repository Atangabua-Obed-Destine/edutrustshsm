@extends('layouts.admin')
@section('title', __('PTA Levy'))
@section('breadcrumb', __('PTA Management'))

@section('content')
<div class="max-w-6xl mx-auto space-y-4">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <a href="{{ route('admin.pta.index') }}" class="text-xs text-gray-500 hover:text-gray-700">← {{ __('PTA Levies') }}</a>
            <h3 class="text-lg font-semibold text-gray-800">{{ $levy->title() }}</h3>
            <p class="text-sm text-gray-500">{{ __('Each pupil') }}: <strong class="text-gray-800">{{ format_amount($levy->amount) }} {{ $currency }}</strong>@if($levy->due_date) · {{ __('Due') }} {{ format_date($levy->due_date) }}@endif</p>
        </div>
        @can('pta.edit')
        <details class="text-sm" @if($errors->hasAny(['amount', 'due_date', 'description'])) open @endif>
            <summary class="cursor-pointer rounded-lg border border-gray-300 bg-white px-3 py-2 text-gray-700 hover:bg-gray-50">{{ __('Change this levy') }}</summary>
            <form method="POST" action="{{ route('admin.pta.levies.update', $levy) }}" class="mt-2 grid grid-cols-1 gap-3 rounded-xl border border-gray-200 bg-white p-4 shadow-sm md:grid-cols-3">
                @csrf @method('PUT')
                <div>
                    <label for="levy-amount" class="block text-xs font-medium text-gray-600 mb-1">{{ __('Amount') }} ({{ $currency }}) *</label>
                    <input id="levy-amount" type="number" name="amount" step="any" min="1" required value="{{ old('amount', (float) $levy->amount) }}" class="w-full text-sm border border-gray-300 rounded-lg px-3 py-2">
                </div>
                <div>
                    <label for="levy-due" class="block text-xs font-medium text-gray-600 mb-1">{{ __('Due Date') }}</label>
                    <input id="levy-due" type="date" name="due_date" value="{{ old('due_date', $levy->due_date?->toDateString()) }}" class="w-full text-sm border border-gray-300 rounded-lg px-3 py-2">
                </div>
                <div>
                    <label for="levy-description" class="block text-xs font-medium text-gray-600 mb-1">{{ __('Description') }}</label>
                    <input id="levy-description" type="text" name="description" maxlength="255" value="{{ old('description', $levy->description) }}" class="w-full text-sm border border-gray-300 rounded-lg px-3 py-2">
                </div>
                <div class="md:col-span-3 text-right">
                    <button type="submit" class="bg-teal-600 text-white px-4 py-2 rounded-lg text-sm font-semibold hover:bg-teal-700">{{ __('Save') }}</button>
                </div>
            </form>
        </details>
        @endcan
    </div>

    @if(session('success'))
        <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-green-200 bg-green-50 p-3 text-sm text-green-800">
            <span>{{ session('success') }}</span>
            @if(session('pta_receipt'))
                <a href="{{ route('admin.pta.payments.receipt', session('pta_receipt')) }}" target="_blank" rel="noopener" class="rounded-lg bg-teal-600 px-4 py-2 text-sm font-semibold text-white hover:bg-teal-700">{{ __('Print the receipt') }}</a>
            @endif
        </div>
    @endif
    @if(session('error'))
        <div class="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800">{{ session('error') }}</div>
    @endif
    @if($errors->any())
        <div class="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800">
            @foreach($errors->all() as $e)<div>• {{ $e }}</div>@endforeach
        </div>
    @endif

    <div class="grid grid-cols-2 gap-3 md:grid-cols-4">
        @foreach([
            [__('Pupils asked'), number_format($totals['pupils'], 0, ',', ' ')],
            [__('Pupils who paid in full'), number_format($totals['settled'], 0, ',', ' ')],
            [__('Received'), format_amount($totals['received']).' '.$currency],
            [__('Left to pay'), format_amount($totals['left']).' '.$currency],
        ] as [$label, $figure])
            <div class="rounded-xl border border-gray-100 bg-white p-4 shadow-sm">
                <div class="text-xs text-gray-500">{{ $label }}</div>
                <div class="text-lg font-bold tabular-nums text-gray-800">{{ $figure }}</div>
            </div>
        @endforeach
    </div>
    @if($elsewhere > 0)
        <p class="text-sm text-gray-600">{{ __(':amount more was received from pupils who are not on this list any more: they left, or their class has a levy of its own now.', ['amount' => format_amount($elsewhere).' '.$currency]) }}</p>
    @endif

    <div class="space-y-4" data-list-region="pta-levy">
        <form method="GET" class="grid grid-cols-1 items-end gap-3 rounded-xl border border-gray-200 bg-white p-4 shadow-sm md:grid-cols-4" data-auto-submit>
            <div>
                <label for="levy-search" class="block text-xs font-medium text-gray-500 mb-1">{{ __('Name or matricule') }}</label>
                <input id="levy-search" type="text" name="search" value="{{ $search }}" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm outline-none focus:ring-2 focus:ring-blue-500">
            </div>
            <div>
                <label for="levy-class" class="block text-xs font-medium text-gray-500 mb-1">{{ __('Class') }}</label>
                <select id="levy-class" name="class_section_id" style="appearance:auto;-webkit-appearance:menulist;" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm outline-none focus:ring-2 focus:ring-blue-500">
                    <option value="">{{ __('All') }}</option>
                    @foreach($classes as $c)<option value="{{ $c->id }}" @selected($class?->id === $c->id)>{{ $c->name }}</option>@endforeach
                </select>
            </div>
            <div>
                <label for="levy-state" class="block text-xs font-medium text-gray-500 mb-1">{{ __('Paid') }}</label>
                <select id="levy-state" name="state" style="appearance:auto;-webkit-appearance:menulist;" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm outline-none focus:ring-2 focus:ring-blue-500">
                    <option value="">{{ __('All') }}</option>
                    <option value="owing" @selected($state === 'owing')>{{ __('Still owing') }}</option>
                    <option value="settled" @selected($state === 'settled')>{{ __('Paid in full') }}</option>
                </select>
            </div>
            <div>
                <button type="submit" class="w-full bg-blue-500 hover:bg-blue-600 text-white px-4 py-2 rounded-lg text-sm font-medium">{{ __('Filter') }}</button>
            </div>
        </form>

        <div class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm">
            <x-list.toolbar :list="$list" :rows="$pupils" />
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="bg-gray-50 border-b border-gray-200">
                        <tr>
                            <x-list.th :list="$list" key="student_id" class="px-4 py-3 text-left text-xs font-semibold text-gray-500 uppercase" />
                            <x-list.th :list="$list" key="name" class="px-4 py-3 text-left text-xs font-semibold text-gray-500 uppercase" />
                            <x-list.th :list="$list" key="class" class="px-4 py-3 text-left text-xs font-semibold text-gray-500 uppercase" />
                            <x-list.th :list="$list" key="paid" class="px-4 py-3 text-right text-xs font-semibold text-gray-500 uppercase" />
                            <th class="px-4 py-3 text-right text-xs font-semibold text-gray-500 uppercase">{{ __('Left to pay') }}</th>
                            <th class="px-4 py-3"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @forelse($pupils as $row)
                            <?php $rowLeft = max(0, (float) $levy->amount - (float) $row->paid); ?>
                            <tr class="hover:bg-gray-50">
                                <td class="px-4 py-3 text-gray-500">{{ $row->student?->student_id }}</td>
                                <td class="px-4 py-3 font-medium text-gray-800">{{ $row->student?->full_name }}</td>
                                <td class="px-4 py-3 text-gray-600">{{ $row->classSection?->name }}</td>
                                <td class="px-4 py-3 text-right tabular-nums text-gray-800">{{ format_amount($row->paid) }}</td>
                                <td class="px-4 py-3 text-right tabular-nums {{ $rowLeft > 0 ? 'text-red-600' : 'text-gray-500' }}">{{ format_amount($rowLeft) }}</td>
                                <td class="px-4 py-3 text-right whitespace-nowrap">
                                    @if($rowLeft <= 0)
                                        <span class="rounded-full bg-green-100 px-2 py-0.5 text-xs text-green-700">{{ __('Paid in full') }}</span>
                                    @elseif(auth()->user()->can('pta.create'))
                                        <a href="{{ route('admin.pta.levies.payments.create', [$levy, $row->student_id]) }}" class="text-sm font-medium text-teal-600 hover:text-teal-700">{{ __('Record a payment') }}</a>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="px-4 py-8 text-center text-gray-500">{{ $totals['pupils'] ? __('No pupil matches what you asked for.') : __('Nobody is asked for this levy: no pupil is on the roll of these classes for that year.') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
        <div>{{ $pupils->links() }}</div>
    </div>

    <div class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm">
        <div class="border-b border-gray-100 px-5 py-4"><h3 class="text-sm font-semibold text-gray-800">{{ __('Payments received') }}</h3></div>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="bg-gray-50 text-left text-xs text-gray-500 uppercase">
                    <tr>
                        <th class="px-4 py-3">{{ __('Receipt') }}</th><th class="px-4 py-3">{{ __('Date') }}</th><th class="px-4 py-3">{{ __('Name') }}</th>
                        <th class="px-4 py-3 text-right">{{ __('Amount') }}</th><th class="px-4 py-3">{{ __('Method') }}</th><th class="px-4 py-3">{{ __('Where the money went') }}</th><th class="px-4 py-3"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse($payments as $payment)
                        <tr class="{{ $payment->trashed() ? 'text-gray-400' : 'text-gray-700' }}">
                            <td class="px-4 py-3"><a href="{{ route('admin.pta.payments.receipt', $payment->id) }}" target="_blank" rel="noopener" class="text-blue-600 hover:underline">{{ $payment->receipt_ref }}</a></td>
                            <td class="px-4 py-3 whitespace-nowrap">{{ format_date($payment->payment_date) }}</td>
                            <td class="px-4 py-3">{{ $payment->student?->full_name }}</td>
                            <td class="px-4 py-3 text-right tabular-nums {{ $payment->trashed() ? 'line-through' : '' }}">{{ format_amount($payment->amount_paid) }}</td>
                            <td class="px-4 py-3">{{ $payment->payment_method ? __($payment->payment_method) : '—' }}@if($payment->reference)<div class="text-xs text-gray-500">{{ $payment->reference }}</div>@endif</td>
                            <td class="px-4 py-3">
                                @if($payment->trashed())
                                    {{ __('Taken back on :date by :who: :why', ['date' => format_date($payment->deleted_at), 'who' => $payment->takenBackBy?->full_name ?? '—', 'why' => $payment->taken_back_reason]) }}
                                @elseif($payment->income_id)
                                    {{ __('The school\'s accounts') }}@if($payment->income?->paymentAccount) · {{ $payment->income->paymentAccount->title }}@endif
                                @else
                                    {{ __('Kept by the PTA') }}
                                @endif
                            </td>
                            <td class="px-4 py-3 text-right">
                                @if(! $payment->trashed() && auth()->user()->can('pta.delete') && (! $payment->income_id || auth()->user()->can('income.delete')))
                                    <details class="inline-block text-left">
                                        <summary class="cursor-pointer whitespace-nowrap text-xs text-red-600 hover:text-red-700">{{ __('Take back') }}</summary>
                                        <form method="POST" action="{{ route('admin.pta.payments.destroy', $payment) }}" class="mt-2 space-y-2">
                                            @csrf @method('DELETE')
                                            <label for="why-{{ $payment->id }}" class="block text-xs text-gray-600">{{ __('Why?') }}</label>
                                            <input id="why-{{ $payment->id }}" type="text" name="reason" required minlength="3" maxlength="255" class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
                                            <button type="submit" class="rounded-lg bg-red-600 px-3 py-2 text-xs font-semibold text-white hover:bg-red-700">{{ $payment->income_id ? __('Take it back, and out of the school\'s accounts') : __('Take it back') }}</button>
                                        </form>
                                    </details>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="px-4 py-8 text-center text-gray-500">{{ __('Nothing received yet.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="px-4 py-2">{{ $payments->links() }}</div>
    </div>
</div>
@endsection
