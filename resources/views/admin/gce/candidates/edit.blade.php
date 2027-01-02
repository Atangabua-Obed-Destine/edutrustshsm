@extends('layouts.admin')
@section('title', __('GCE Entry'))

@section('content')
<div class="max-w-6xl mx-auto space-y-6">

    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <a href="{{ route('admin.gce.candidates.index', $session) }}" class="text-xs text-gray-400 hover:text-gray-600">&larr; {{ __('Candidates') }}</a>
            <h1 class="text-2xl font-bold text-gray-800 mt-1">{{ $candidate->person_name }}</h1>
            <p class="text-sm text-gray-500 mt-1">
                {{ __('Candidate') }} {{ $candidate->candidate_number }} ·
                {{ $session->name }} · {{ $session->level_label }} ·
                @if($candidate->isExternal())
                    <span class="text-violet-600">{{ __('Outside candidate') }}</span>
                    @canany(['gce-external.view', 'gce-external.enter'])
                        · <a href="{{ route('admin.gce.external.show', $candidate->external) }}" class="text-indigo-600 hover:underline">{{ __('Their record') }}</a>
                    @endcanany
                @else
                    {{ $candidate->student?->student_id }}
                    @canany(['gce-registration.create', 'gce-registration.edit'])
                        · <a href="{{ route('admin.gce.prior-results.index', $candidate->student_id) }}" class="text-indigo-600 hover:underline">{{ __('Earlier GCE results') }}</a>
                    @endcanany
                @endif
            </p>
        </div>
        @can('gce-registration.export')
        <a href="{{ route('admin.gce.candidates.slip', $candidate) }}" target="_blank" class="text-sm font-medium border border-gray-200 hover:bg-gray-50 rounded-lg px-4 py-2">{{ __('Entry slip') }}</a>
        @endcan
    </div>

    @include('admin.gce._flash')

    @if(session('open_receipt'))
    <div class="bg-emerald-50 border border-emerald-200 rounded-xl p-4 text-sm text-emerald-800">
        <a href="{{ session('open_receipt') }}" target="_blank" class="font-semibold underline">{{ __('Print the receipt') }}</a>
    </div>
    @endif

    @if($candidate->override_reason)
    <div class="bg-amber-50 border border-amber-200 rounded-xl p-4 text-sm text-amber-800">
        <strong>{{ __('Entered against the rules') }}:</strong> {{ $candidate->override_reason }}
    </div>
    @endif
    @if($candidate->status === 'withdrawn')
    <div class="bg-red-50 border border-red-200 rounded-xl p-4 text-sm text-red-700">
        <strong>{{ __('Withdrawn') }}:</strong> {{ $candidate->withdrawn_reason ?: '—' }}
    </div>
    @endif

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">

        <div class="lg:col-span-2 space-y-6">
            @if(auth()->user()->can('gce-registration.edit') && $mayChange)
            <form method="POST" action="{{ route('admin.gce.candidates.update', $candidate) }}"
                  class="bg-white rounded-xl border border-gray-100 p-6 space-y-5">
                @csrf @method('PUT')
                @include('admin.gce._subjects', ['chosen' => old('gce_subject_ids', $candidate->subjects->pluck('id')->all())])
                <div class="flex justify-end border-t border-gray-100 pt-5">
                    <button type="submit" class="bg-indigo-600 hover:bg-indigo-700 text-white text-sm font-medium rounded-lg px-5 py-2">{{ __('Save Subjects') }}</button>
                </div>
            </form>
            @else
            <div class="bg-white rounded-xl border border-gray-100 p-6">
                <h2 class="text-sm font-semibold text-gray-700 mb-2">{{ __('Subjects') }}</h2>
                <p class="text-sm text-gray-700">{{ $candidate->subjects->map(fn ($s) => $s->code.' '.$s->name)->implode(', ') }}</p>
            </div>
            @endif

            {{-- Payments --}}
            <div class="bg-white rounded-xl border border-gray-100 overflow-x-auto" data-gce-payments>
                <div class="px-5 py-4 border-b border-gray-100">
                    <h2 class="text-sm font-semibold text-gray-700">{{ __('Payments') }}</h2>
                    <p class="text-xs text-gray-500 mt-1">{{ __('Each payment pays the Board\'s part first, then the school\'s service charge. A payment is never changed: reverse it, with a reason.') }}</p>
                </div>
                <table class="w-full text-sm">
                    <thead class="bg-gray-50 text-xs uppercase tracking-wide text-gray-500">
                        <tr>
                            <th class="px-4 py-2 text-left">{{ __('Receipt') }}</th>
                            <th class="px-4 py-2 text-left">{{ __('Date') }}</th>
                            <th class="px-4 py-2 text-right">{{ __('Amount') }}</th>
                            <th class="px-4 py-2 text-right">{{ __('Board') }}</th>
                            <th class="px-4 py-2 text-right">{{ __('Service') }}</th>
                            <th class="px-4 py-2 text-left">{{ __('By') }}</th>
                            <th class="px-4 py-2"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-50">
                        @forelse($candidate->payments as $payment)
                        <tr class="{{ $payment->isReversed() ? 'text-gray-400' : '' }}">
                            <td class="px-4 py-2 font-mono text-xs">
                                @if((float) $payment->amount == 0)
                                    <span class="{{ $payment->isReversed() ? 'line-through' : '' }}">{{ $payment->receipt_number }}</span>
                                    <span class="ml-1 text-[10px] uppercase text-indigo-600">{{ __('Moved to the service charge') }}</span>
                                @else
                                <a href="{{ route('admin.gce.payments.receipt', $payment) }}" target="_blank" class="hover:underline {{ $payment->isReversed() ? 'line-through' : '' }}">{{ $payment->receipt_number }}</a>
                                @endif
                                @if($payment->kind === 'refund')<span class="ml-1 text-[10px] uppercase text-red-600">{{ __('Refund') }}</span>@endif
                                @if($payment->carried_over)<span class="ml-1 text-[10px] uppercase text-amber-600">{{ __('Carried over, not posted') }}</span>@endif
                            </td>
                            <td class="px-4 py-2">{{ format_date($payment->payment_date) }}</td>
                            <td class="px-4 py-2 text-right tabular-nums {{ $payment->isReversed() ? 'line-through' : '' }}">{{ $payment->kind === 'refund' ? '−' : '' }}{{ format_amount($payment->amount) }}</td>
                            <td class="px-4 py-2 text-right tabular-nums">{{ format_amount($payment->board_part) }}</td>
                            <td class="px-4 py-2 text-right tabular-nums">{{ format_amount($payment->service_part) }}</td>
                            <td class="px-4 py-2 text-xs">{{ $payment->takenBy?->full_name ?? '—' }}@if($payment->payment_method)<br>{{ __($payment->payment_method) }}@endif</td>
                            <td class="px-4 py-2 text-right">
                                @if($payment->isReversed())
                                    <span class="text-xs">{{ __('Reversed') }}: {{ $payment->reversal_reason }}</span>
                                @else
                                    @can('gce-money.manage')
                                    <form method="POST" action="{{ route('admin.gce.payments.reverse', $payment) }}" class="flex gap-1 justify-end"
                                          data-review="{{ __('I have checked the entry that reverses this.') }}">
                                        @csrf
                                        <input type="text" name="reason" required maxlength="500" placeholder="{{ __('Reason') }}" class="border w-32 rounded-lg border-gray-200 text-xs">
                                        <button type="submit" class="text-xs text-red-600 hover:text-red-700">{{ __('Reverse') }}</button>
                                    </form>
                                    @endcan
                                @endif
                            </td>
                        </tr>
                        @empty
                        <tr><td colspan="7" class="px-4 py-6 text-center text-sm text-gray-400">{{ __('No payment yet.') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
                @if($movable > 0)
                <div class="px-5 py-4 border-t border-gray-100 bg-indigo-50/50 space-y-2" data-gce-move>
                    <p class="text-xs text-indigo-800">{{ __(':amount of the Board\'s money on this entry is no longer owed to the Board, and the service charge is short by at least as much. No further payment will carry it across.', ['amount' => format_amount($movable)]) }}</p>
                    @can('gce-money.manage')
                    <form method="POST" action="{{ route('admin.gce.payments.move', $candidate) }}" class="flex flex-wrap gap-2"
                          data-review="{{ __('I have checked the entry that moves this money: the Board\'s money down, the service charge up, no cash.') }}">
                        @csrf
                        <input type="text" name="reason" required maxlength="500" placeholder="{{ __('Reason') }}" class="border flex-1 rounded-lg border-gray-200 text-sm">
                        <button type="submit" class="text-sm font-medium border border-indigo-200 text-indigo-700 hover:bg-indigo-50 rounded-lg px-4 py-2">{{ __('Move to the service charge') }}</button>
                    </form>
                    @endcan
                </div>
                @endif
            </div>

            {{-- Result slip and certificate --}}
            <form method="POST" action="{{ route('admin.gce.candidates.collection', $candidate) }}" class="bg-white rounded-xl border border-gray-100 p-6 space-y-4" data-gce-collection>
                @csrf @method('PUT')
                <div>
                    <h2 class="text-sm font-semibold text-gray-700">{{ __('Result slip and certificate') }}</h2>
                    <p class="text-xs text-gray-500 mt-1">{{ __('When they come from the Board, and who collected them, when, showing what ID.') }}</p>
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <label class="block text-xs font-medium text-gray-500 mb-1">{{ __('Result slip received on') }}</label>
                        <input type="date" name="slip_received_on" value="{{ old('slip_received_on', $candidate->slip_received_on?->format('Y-m-d')) }}" class="border w-full rounded-lg border-gray-200 text-sm">
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-500 mb-1">{{ __('Certificate received on') }}</label>
                        <input type="date" name="certificate_received_on" value="{{ old('certificate_received_on', $candidate->certificate_received_on?->format('Y-m-d')) }}" class="border w-full rounded-lg border-gray-200 text-sm">
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-500 mb-1">{{ __('Collected by') }}</label>
                        <input type="text" name="collected_by" value="{{ old('collected_by', $candidate->collected_by) }}" maxlength="150" class="border w-full rounded-lg border-gray-200 text-sm">
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-500 mb-1">{{ __('Collected on') }}</label>
                        <input type="date" name="collected_on" value="{{ old('collected_on', $candidate->collected_on?->format('Y-m-d')) }}" class="border w-full rounded-lg border-gray-200 text-sm">
                    </div>
                    <div class="sm:col-span-2">
                        <label class="block text-xs font-medium text-gray-500 mb-1">{{ __('ID shown') }}</label>
                        <input type="text" name="collected_id_shown" value="{{ old('collected_id_shown', $candidate->collected_id_shown) }}" maxlength="100" placeholder="{{ __('e.g. ID card 123456789') }}" class="border w-full rounded-lg border-gray-200 text-sm">
                    </div>
                </div>
                @can('gce-registration.edit')
                <div class="flex justify-end">
                    <button type="submit" class="text-sm font-medium border border-gray-200 hover:bg-gray-50 rounded-lg px-4 py-2">{{ __('Save') }}</button>
                </div>
                @endcan
            </form>
        </div>

        <div class="space-y-6">

            <div class="bg-white rounded-xl border border-gray-100 p-5 space-y-3">
                <h2 class="text-sm font-semibold text-gray-700">{{ __('Entry Fee') }}</h2>
                <div class="text-sm text-gray-600 space-y-1">
                    @foreach($candidate->feeLines as $line)
                    <div class="flex justify-between gap-2">
                        <span>{{ __($line->label) }}@if($line->quantity > 1) <span class="text-gray-400">× {{ $line->quantity }}</span>@endif
                            @unless($line->for_board)<span class="text-[10px] uppercase text-gray-400">{{ __('school') }}</span>@endunless</span>
                        <span class="tabular-nums">{{ format_amount($line->amount) }}</span>
                    </div>
                    @endforeach
                    <div class="flex justify-between border-t border-gray-100 pt-1"><span>{{ __('Due') }}</span><span class="font-medium text-gray-900 tabular-nums">{{ format_amount($candidate->fee_amount) }}</span></div>
                    <div class="flex justify-between"><span>{{ __('Paid') }}</span><span class="font-medium text-gray-900 tabular-nums">{{ format_amount($paid['total']) }}</span></div>
                    <div class="flex justify-between border-t border-gray-100 pt-1">
                        <span>{{ $candidate->balance < 0 ? __('Paid beyond what is owed') : __('Balance') }}</span>
                        <span class="font-bold tabular-nums {{ $candidate->isPaid() ? 'text-emerald-600' : 'text-amber-600' }}">{{ format_amount(abs($candidate->balance)) }}</span>
                    </div>
                </div>
                <p class="text-[11px] text-gray-400">{{ __('The prices the entry was made at. A later change to the series does not change them.') }}</p>
            </div>

            @can('gce-money.collect')
            @if($candidate->status !== 'withdrawn' && $candidate->balance > 0)
            <form method="POST" action="{{ route('admin.gce.payments.store', $candidate) }}" class="bg-white rounded-xl border border-gray-100 p-5 space-y-3"
                  data-review="{{ __('I have checked the payment and how it is split.') }}" data-take-payment>
                @csrf
                <h2 class="text-sm font-semibold text-gray-700">{{ __('Take a payment') }}</h2>
                @include('admin.gce._money-fields', ['amount' => $candidate->balance])
                <input type="text" name="note" maxlength="500" value="{{ old('note') }}" placeholder="{{ __('Note (optional)') }}" class="border w-full rounded-lg border-gray-200 text-sm">
                <button type="submit" class="w-full bg-indigo-600 hover:bg-indigo-700 text-white text-sm font-medium rounded-lg px-4 py-2">{{ __('Take payment') }}</button>
            </form>
            @endif
            @endcan

            @can('gce-money.manage')
            @php($over = round($paid['total'] - ($candidate->status === 'withdrawn' ? 0 : (float) $candidate->fee_amount), 2))
            @if($over > 0)
            <form method="POST" action="{{ route('admin.gce.payments.refund', $candidate) }}" class="bg-white rounded-xl border border-red-100 p-5 space-y-3"
                  data-review="{{ __('I have checked the money given back and where it comes from.') }}" data-refund>
                @csrf
                <h2 class="text-sm font-semibold text-gray-700">{{ __('Give money back') }}</h2>
                <p class="text-xs text-gray-500">{{ __(':amount has been paid beyond what the entry owes. Say how much of the Board\'s money and of the service charge goes back.', ['amount' => format_amount($over)]) }}</p>
                <div class="grid grid-cols-2 gap-2">
                    <div>
                        <label class="block text-xs font-medium text-gray-500 mb-1">{{ __('Board\'s money') }}</label>
                        <input type="number" step="1" min="0" name="board_part" value="{{ old('board_part', min($over, $postedPaid['board'])) }}" class="border w-full rounded-lg border-gray-200 text-sm">
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-500 mb-1">{{ __('Service charge') }}</label>
                        <input type="number" step="1" min="0" name="service_part" value="{{ old('service_part', max(0, $over - min($over, $postedPaid['board']))) }}" class="border w-full rounded-lg border-gray-200 text-sm">
                    </div>
                </div>
                @include('admin.gce._money-fields', ['amount' => null])
                <textarea name="reason" required rows="2" maxlength="500" placeholder="{{ __('Why the money is given back') }}" class="border w-full rounded-lg border-gray-200 text-sm">{{ old('reason') }}</textarea>
                <button type="submit" class="w-full text-sm font-medium text-red-600 border border-red-200 hover:bg-red-50 rounded-lg px-4 py-2">{{ __('Give money back') }}</button>
            </form>
            @endif
            @endcan

            @if(auth()->user()->can('gce-registration.edit') && $mayChange)
            <div class="bg-white rounded-xl border border-gray-100 p-5 space-y-3" x-data="{ status: @js(old('status', $candidate->status)) }">
                <h2 class="text-sm font-semibold text-gray-700">{{ __('Entry Status') }}</h2>
                <p class="text-xs text-gray-500">{{ __('An entry cannot be confirmed while its fee is unpaid.') }}</p>
                <form method="POST" action="{{ route('admin.gce.candidates.status', $candidate) }}" class="space-y-2">
                    @csrf
                    <div class="flex gap-2">
                        <select name="status" x-model="status" class="border w-full rounded-lg border-gray-200 text-sm">
                            @foreach(['draft', 'submitted', 'confirmed', 'withdrawn'] as $option)
                                <option value="{{ $option }}">{{ __(ucfirst($option)) }}</option>
                            @endforeach
                        </select>
                        <button type="submit" class="text-sm font-medium border border-gray-200 hover:bg-gray-50 rounded-lg px-3 py-2">{{ __('Apply') }}</button>
                    </div>
                    <textarea name="reason" x-show="status === 'withdrawn'" x-cloak rows="2" maxlength="1000" placeholder="{{ __('Why the entry is withdrawn') }}" class="border w-full rounded-lg border-gray-200 text-sm">{{ old('reason') }}</textarea>
                </form>
                @if($candidate->sent_to_board_at)
                    <p class="text-[11px] text-gray-400">{{ __('Sent to the Board on :date', ['date' => format_date($candidate->sent_to_board_at)]) }}</p>
                @endif
            </div>
            @endif

            @can('gce-registration.delete')
            @if($candidate->payments->isEmpty() && $mayChange)
            <form method="POST" action="{{ route('admin.gce.candidates.destroy', $candidate) }}"
                  data-ask="{{ __('Remove this entry?') }}">
                @csrf @method('DELETE')
                <button type="submit" class="w-full text-sm font-medium text-red-600 border border-red-200 hover:bg-red-50 rounded-lg px-4 py-2">
                    {{ __('Remove Entry') }}
                </button>
            </form>
            @endif
            @endcan

        </div>
    </div>

</div>
@endsection
