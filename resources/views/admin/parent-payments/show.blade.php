@extends('layouts.admin')
@section('title', __('Review Submission'))

@section('content')
@php
    $currency = (\App\Models\SchoolSetting::current()->money_name ?? 'FCFA');
    $isImage = \Illuminate\Support\Str::endsWith(strtolower($submission->receipt_path), ['.jpg', '.jpeg', '.png']);
    $statusColors = [
        'pending' => ['bg-amber-100', 'text-amber-700'],
        'approved' => ['bg-green-100', 'text-green-700'],
        'rejected' => ['bg-red-100', 'text-red-700'],
    ];
    $sc = $statusColors[$submission->status] ?? ['bg-gray-100', 'text-gray-600'];
@endphp

<div class="max-w-5xl mx-auto" x-data="{ showReject: false }">
    @if(session('error'))
        <div class="mb-5 bg-red-50 border border-red-200 rounded-lg p-3 text-sm text-red-800">{{ session('error') }}</div>
    @endif

    <a href="{{ route('admin.parent-payments.index') }}" class="inline-flex items-center gap-1 text-sm text-gray-500 hover:text-gray-700 mb-4">
        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/></svg>
        {{ __('Back to submissions') }}
    </a>

    <div class="grid grid-cols-1 lg:grid-cols-5 gap-6">
        {{-- Left: details + actions --}}
        <div class="lg:col-span-3 space-y-6">
            <div class="bg-white rounded-xl shadow-sm border border-gray-100 p-6">
                <div class="flex items-center justify-between mb-5">
                    <h3 class="text-base font-semibold text-gray-800">{{ __('Submission') }} #{{ $submission->id }}</h3>
                    <span class="px-3 py-1 rounded-full {{ $sc[0] }} {{ $sc[1] }} text-xs font-semibold capitalize">{{ say_code($submission->status) }}</span>
                </div>

                <dl class="space-y-3">
                    @php
                        $rows = [
                            __('Parent') => $submission->guardian->display_name ?? '—',
                            __('Contact') => ($submission->guardian->primary_phone ?? '') . ' ' . ($submission->guardian->primary_email ?? ''),
                            __('Child') => $submission->enrollment->student->full_name ?? '—',
                            __('Class') => $submission->enrollment->classSection->name ?? '—',
                            __('Paying For') => $submission->studentFee ? ($submission->studentFee->feeCategory->name ?? __('Specific fee')) : __('Any outstanding fee (FIFO)'),
                            __('Amount') => format_amount($submission->amount) . ' ' . $currency,
                            __('Method') => \App\Models\Payment::methodLabel($submission->payment_method),
                            __('Payment Date') => $submission->payment_date?->format('d/m/Y'),
                            __('Reference') => $submission->transaction_ref ?: '—',
                            __('Bank') => $submission->bank_name ?: '—',
                        ];
                    @endphp
                    @foreach($rows as $label => $value)
                        <div class="flex justify-between border-b border-gray-50 pb-2">
                            <dt class="text-sm text-gray-500">{{ $label }}</dt>
                            <dd class="text-sm font-medium text-gray-800 text-right">{{ $value }}</dd>
                        </div>
                    @endforeach
                </dl>

                @if($submission->notes)
                    <div class="mt-4 bg-gray-50 rounded-lg p-3">
                        <p class="text-xs text-gray-400 uppercase">{{ __('Parent note') }}</p>
                        <p class="text-sm text-gray-600 mt-1">{{ $submission->notes }}</p>
                    </div>
                @endif
            </div>

            {{-- Outstanding fees preview --}}
            <div class="bg-white rounded-xl shadow-sm border border-gray-100 p-6">
                <h3 class="text-sm font-semibold text-gray-800 mb-3">{{ __('Current Fee Status') }}</h3>
                @if($fees->isEmpty())
                    <p class="text-sm text-gray-400">{{ __('No fees on this enrollment.') }}</p>
                @else
                    <table class="w-full text-sm">
                        <tbody class="divide-y divide-gray-50">
                            @foreach($fees as $fee)
                                <tr>
                                    <td class="py-2 text-gray-700">{{ $fee->feeCategory->name ?? '—' }}@if($otherYear = $fee->yearInWords($submission->enrollment?->academicSession))<span class="block text-xs text-red-600">{{ $otherYear }}</span>@endif</td>
                                    <td class="py-2 text-right text-gray-500">{{ format_amount($fee->paid_amount) }} / {{ format_amount($fee->net_amount) }}</td>
                                    <td class="py-2 text-right font-semibold {{ $fee->balance > 0 ? 'text-red-600' : 'text-green-600' }}">{{ format_amount($fee->balance) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                    <p class="text-xs text-gray-400 mt-3">{{ __('On approval, the amount is allocated to outstanding fees oldest-first.') }}</p>
                @endif
            </div>

            {{-- Actions --}}
            @if($submission->isPending())
                <div class="bg-white rounded-xl shadow-sm border border-gray-100 p-6">
                    <h3 class="text-sm font-semibold text-gray-800 mb-4">{{ __('Decision') }}</h3>
                    <div class="flex flex-wrap gap-3">
                        @php
                            $owedOnFee = $submission->studentFee ? (float) $submission->studentFee->balance : null;
                            $confirmApprove = [
                                'title' => __('Approve this payment?'),
                                'warning' => __('Approving records the amount below as received and issues the official receipt the parent sees. Approve only once the money is in the school\'s account.'),
                                'amountLabel' => __('Amount the parent says they paid'), 'amount' => (float) $submission->amount,
                                'rows' => [
                                    [__('Parent'), $submission->guardian->display_name ?? '—'],
                                    [__('Child'), $submission->enrollment->student->full_name ?? '—'],
                                    [__('Paying For'), $submission->studentFee ? ($submission->studentFee->feeCategory->name ?? '') : __('All outstanding fees')],
                                    [__('Method'), \App\Models\Payment::methodLabel($submission->payment_method)],
                                    [__('Reference'), $submission->transaction_ref ?: '—'],
                                    [__('Payment Date'), $submission->payment_date?->format('d/m/Y')],
                                    ...($paymentAccounts->isNotEmpty() ? [[__('Paid into'), 'field:payment_account_id']] : []),
                                ],
                                'issues' => array_values(array_filter([
                                    ! $submission->transaction_ref ? ['level' => 'warn', 'text' => __('There is no transaction reference to check against the statement.')] : null,
                                    $owedOnFee !== null && (float) $submission->amount > $owedOnFee + 0.5 ? ['level' => 'warn', 'text' => __('This is more than the :owed still owed on that fee. The extra goes to the child\'s other fees, then to credit.', ['owed' => format_amount($owedOnFee)])] : null,
                                ])),
                                'tick' => __('I have seen this money arrive, and the amount matches.'),
                                'confirm' => __('Yes, approve and issue the receipt'),
                            ];
                        @endphp
                        <form method="POST" action="{{ route('admin.parent-payments.approve', $submission) }}"
                              data-confirm='@json($confirmApprove)'>
                            @csrf
                            @if($paymentAccounts->isNotEmpty())
                                <div class="mb-3 max-w-sm">
                                    <label for="approvePaymentAccount" class="block text-sm font-medium text-gray-700 mb-1">{{ __('Paid into') }} <span class="text-red-500">*</span></label>
                                    <select id="approvePaymentAccount" name="payment_account_id" required class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm" style="appearance:auto;-webkit-appearance:menulist;">
                                        <option value="">{{ __('Choose the account the money arrived in') }}</option>
                                        @foreach($paymentAccounts as $account)
                                            <option value="{{ $account->id }}" @selected(old('payment_account_id') == $account->id)>{{ $account->title }}</option>
                                        @endforeach
                                    </select>
                                    @error('payment_account_id') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
                                </div>
                                @include('partials.money-place', ['paidBy' => $submission->payment_method, 'class' => 'mb-3 max-w-xl'])
                            @endif
                            <x-fees.accept-credit :amount="$creditIfApproved" class="max-w-xl" />
                            @if($sameReference->isNotEmpty())
                                <div class="mb-3 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900">
                                    <p class="font-semibold">{{ __('This reference has already been used:') }}</p>
                                    <ul class="list-disc ml-5 my-1">@foreach($sameReference as $line)<li>{{ $line }}</li>@endforeach</ul>
                                    <label class="flex items-start gap-2 mt-2">
                                        <input type="checkbox" name="reference_checked" value="1" required class="mt-0.5">
                                        <span>{{ __('I checked the statement: this is a different payment.') }}</span>
                                    </label>
                                </div>
                            @endif
                            <button type="submit" class="inline-flex items-center gap-2 bg-green-600 text-white px-5 py-2.5 rounded-lg text-sm font-semibold hover:bg-green-700">
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
                                {{ __('Approve & Record Payment') }}
                            </button>
                        </form>
                        <button type="button" @click="showReject = !showReject" class="inline-flex items-center gap-2 bg-red-50 text-red-600 px-5 py-2.5 rounded-lg text-sm font-semibold hover:bg-red-100">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                            {{ __('Reject') }}
                        </button>
                    </div>

                    <div x-show="showReject" x-cloak class="mt-4 border-t border-gray-100 pt-4">
                        @php $__confirm1 = ['title' => __('Reject this payment?'), 'warning' => __('The parent sees that it was rejected, with your reason. Nothing is recorded as paid.'), 'rows' => [[__('Amount'), format_amount($submission->amount).' '.$currency], [__('Reason'), 'field:reason']], 'tick' => __('I have checked, and this payment did not arrive or does not match.'), 'confirm' => __('Yes, reject it')]; @endphp
                        <form method="POST" action="{{ route('admin.parent-payments.reject', $submission) }}"
                              data-confirm='@json($__confirm1)'>
                            @csrf
                            <label class="block text-sm font-medium text-gray-700 mb-1">{{ __('Reason for rejection') }} <span class="text-red-500">*</span></label>
                            <textarea name="review_notes" rows="2" required placeholder="{{ __('e.g. Receipt unclear, amount mismatch...') }}"
                                      class="w-full text-sm border border-gray-300 rounded-lg px-3 py-2 focus:ring-2 focus:ring-red-400 outline-none"></textarea>
                            <button type="submit" class="mt-2 bg-red-600 text-white px-4 py-2 rounded-lg text-sm font-semibold hover:bg-red-700">{{ __('Confirm Rejection') }}</button>
                        </form>
                    </div>
                </div>
            @elseif($submission->status === 'approved' && $submission->payment)
                <div class="bg-green-50 border border-green-200 rounded-xl p-5">
                    <p class="text-sm text-green-800">{{ __('Approved by') }} {{ $submission->reviewedBy->full_name ?? '—' }} {{ __('on') }} {{ $submission->reviewed_at?->format('d/m/Y H:i') }}.
                    {{ __('Receipt') }}: <a href="{{ route('admin.payments.show', $submission->payment) }}" class="font-mono font-bold underline">{{ $submission->payment->receipt_number }}</a></p>
                    <div class="mt-3">@include('partials.whatsapp-button', ['kind' => 'answer', 'id' => $submission->id, 'waLabel' => __('Tell the parent on WhatsApp')])</div>
                </div>
            @elseif($submission->status === 'rejected')
                <div class="bg-red-50 border border-red-200 rounded-xl p-5">
                    <p class="text-sm text-red-800"><strong>{{ __('Rejected') }}</strong> {{ __('by') }} {{ $submission->reviewedBy->full_name ?? '—' }}.</p>
                    @if($submission->review_notes)<p class="text-sm text-red-700 mt-1">{{ $submission->review_notes }}</p>@endif
                    <div class="mt-3">@include('partials.whatsapp-button', ['kind' => 'answer', 'id' => $submission->id, 'waLabel' => __('Tell the parent on WhatsApp')])</div>
                </div>
            @endif
        </div>

        {{-- Right: receipt preview --}}
        <div class="lg:col-span-2">
            <div class="bg-white rounded-xl shadow-sm border border-gray-100 p-6 lg:sticky lg:top-24">
                <h3 class="text-sm font-semibold text-gray-800 mb-3">{{ __('Uploaded Receipt') }}</h3>
                @if($isImage)
                    <a href="{{ private_file_url('parent-receipt', $submission, 'receipt_path') }}" target="_blank">
                        <img src="{{ private_file_url('parent-receipt', $submission, 'receipt_path') }}" alt="receipt" class="w-full rounded-lg border border-gray-200">
                    </a>
                    <p class="text-xs text-gray-400 mt-2 text-center">{{ __('Click to open full size') }}</p>
                @else
                    <a href="{{ private_file_url('parent-receipt', $submission, 'receipt_path') }}" target="_blank"
                       class="flex items-center gap-3 bg-gray-50 border border-gray-200 rounded-lg p-4 hover:bg-gray-100">
                        <svg class="w-8 h-8 text-red-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 21h10a2 2 0 002-2V9.414a1 1 0 00-.293-.707l-5.414-5.414A1 1 0 0012.586 3H7a2 2 0 00-2 2v14a2 2 0 002 2z"/></svg>
                        <span class="text-sm font-medium text-gray-700">{{ __('Open PDF Receipt') }}</span>
                    </a>
                @endif
            </div>
        </div>
    </div>
</div>
<style>[x-cloak]{display:none!important;}</style>
@endsection
