@extends('layouts.admin')

@section('title', __('Review the Bill'))
@section('breadcrumb', __('Fees > Review the Bill'))

@section('content')
<div class="max-w-5xl space-y-5">

    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <h2 class="text-xl font-bold text-gray-800">{{ __('Review the bill of :name', ['name' => $student?->full_name]) }}</h2>
            <p class="text-sm text-gray-500 mt-0.5">{{ $student?->student_id }} · {{ $place->academicSession?->name }}</p>
        </div>
        <a href="{{ route('admin.student-fees', $place->student_id) }}" class="px-3 py-2 text-sm rounded-lg border border-gray-300 text-gray-700 hover:bg-gray-50">{{ __('All fees of this pupil') }}</a>
    </div>

    <div class="grid md:grid-cols-2 gap-5">
        <div class="bg-white rounded-xl border border-gray-200 p-4">
            <p class="text-xs text-gray-500">{{ __('The bill was made for') }}</p>
            <p class="text-lg font-bold text-gray-800">{{ $was }}</p>
        </div>
        <div class="bg-white rounded-xl border border-gray-200 p-4">
            <p class="text-xs text-gray-500">{{ __('The pupil is now') }}</p>
            <p class="text-lg font-bold text-gray-800">{{ $is }}</p>
        </div>
    </div>

    @if($errors->any())
        <div class="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-900">
            @foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach
        </div>
    @endif

    <form method="GET" class="bg-white rounded-xl border border-gray-200 p-5 flex flex-wrap items-center gap-3 text-sm">
        <label for="from_term_pick" class="text-gray-700">{{ __('"By terms" counts the new price from') }}</label>
        <select id="from_term_pick" name="from_term" onchange="this.form.submit()" class="px-3 py-2 border border-gray-300 rounded-lg text-sm">
            @foreach($terms as $term)
                <option value="{{ $term->term_number }}" @selected((int) $term->term_number === $fromTerm)>{{ __($term->name) }}</option>
            @endforeach
        </select>
        <noscript><button class="px-3 py-2 rounded-lg border border-gray-300">{{ __('Show') }}</button></noscript>
        <span class="text-gray-500">{{ __('The old price counts for the terms before it, each term as an equal part of the year.') }}</span>
    </form>

    <form method="POST" action="{{ route('admin.bill-review.update', $place) }}" class="space-y-5" id="billForm" data-before="{{ $bill['before'] }}" data-owes="{{ $bill['owes'] }}">
        @csrf
        @method('PUT')
        <input type="hidden" name="from_term" value="{{ $fromTerm }}">

        <div class="bg-white rounded-xl border border-gray-200 overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="bg-gray-50 text-gray-600 text-left">
                    <tr>
                        <th class="px-4 py-3">{{ __('Fee') }}</th>
                        <th class="px-4 py-3 text-right">{{ __('Paid') }}</th>
                        @foreach($choices as $label)<th class="px-4 py-3">{{ $label }}</th>@endforeach
                    </tr>
                </thead>
                <tbody>
                    @forelse($lines as $id => $line)
                        <tr class="border-t border-gray-100" data-line="{{ $line['category']->name }}">
                            <td class="px-4 py-3 font-medium text-gray-800">
                                {{ $line['category']->name }}
                                @if($line['blocked'])<span class="block text-xs text-amber-700">{{ $line['blocked'] }}</span>@endif
                                @if(! $line['blocked'] && $line['paid'] > $line['new'])<span class="block text-xs text-gray-500">{{ __('What was paid above the new price goes to what the pupil still owes, then to their credit.') }}</span>@endif
                            </td>
                            <td class="px-4 py-3 text-right font-mono">{{ format_amount($line['paid']) }}</td>
                            @foreach($line['amounts'] as $choice => $amount)
                                <td class="px-4 py-3">
                                    <label class="inline-flex items-center gap-2 cursor-pointer">
                                        <input type="radio" name="choice[{{ $id }}]" value="{{ $choice }}" data-change="{{ $line['net'][$choice] - $line['net']['keep'] }}" @checked($line['chosen'] === $choice) @disabled($line['blocked'] && $choice !== 'keep') required>
                                        <span class="font-mono">{{ $amount > 0 ? format_amount($amount) : ($line['fee'] && $choice !== 'keep' ? __('taken off') : __('not billed')) }}</span>
                                    </label>
                                </td>
                            @endforeach
                        </tr>
                    @empty
                        <tr><td colspan="5" class="px-4 py-6 text-center text-gray-500">{{ __('The prices are the same in both places. Save to close the question.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="grid md:grid-cols-3 gap-4" aria-live="polite">
            <div class="bg-white rounded-xl border border-gray-200 p-4">
                <p class="text-xs text-gray-500">{{ __('The bill of the year now') }}</p>
                <p class="text-lg font-bold text-gray-800 font-mono">{{ format_amount($bill['before']) }}</p>
            </div>
            <div class="bg-white rounded-xl border border-gray-200 p-4">
                <p class="text-xs text-gray-500">{{ __('The bill after this') }}</p>
                <p class="text-lg font-bold text-gray-800 font-mono" data-bill-after>{{ format_amount($bill['before'] + $change) }}</p>
            </div>
            <div class="bg-white rounded-xl border border-gray-200 p-4">
                <p class="text-xs text-gray-500">{{ __('Left to pay after this') }}</p>
                <p class="text-lg font-bold text-gray-800 font-mono" data-bill-owes>{{ format_amount(max(0, $bill['owes'] + $change)) }}</p>
                <p class="text-xs text-gray-500" data-bill-credit @if($bill['owes'] + $change >= 0) hidden @endif>{{ __('and kept as the pupil\'s credit:') }} <span>{{ format_amount(max(0, -$bill['owes'] - $change)) }}</span></p>
            </div>
        </div>
        <p class="text-xs text-gray-500">{{ __('The three figures above are after discounts.') }} {{ __('Prices are for the year, before discounts. A percentage discount is worked out again on the new price. Fees given to this pupil alone are not listed and do not change.') }}</p>

        <div class="bg-white rounded-xl border border-gray-200 p-5">
            <label for="reason" class="block text-sm font-medium text-gray-700 mb-1">{{ __('Reason') }} *</label>
            <textarea id="reason" name="reason" rows="2" required minlength="3" maxlength="500" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm" placeholder="{{ __('Example: boards from the second term, agreed with the parent') }}">{{ old('reason') }}</textarea>
            <div class="mt-4 flex justify-end">
                <button type="submit" class="bg-[#1e293b] hover:bg-[#334155] text-white px-4 py-2 rounded-lg text-sm font-medium">{{ __('Save the Bill') }}</button>
            </div>
        </div>
    </form>
</div>
@push('scripts')
<script>
// The bill and what is left to pay, as the lines are answered.
(() => {
    const form = document.getElementById('billForm');
    const figure = (n) => String(Math.round(Math.max(0, n))).replace(/\B(?=(\d{3})+(?!\d))/g, '\u00a0');
    form.addEventListener('change', () => {
        const change = [...form.querySelectorAll('input[type=radio]:checked')].reduce((sum, r) => sum + Number(r.dataset.change || 0), 0);
        const owes = Number(form.dataset.owes) + change;
        form.querySelector('[data-bill-after]').textContent = figure(Number(form.dataset.before) + change);
        form.querySelector('[data-bill-owes]').textContent = figure(owes);
        const credit = form.querySelector('[data-bill-credit]');
        credit.hidden = owes >= 0;
        credit.querySelector('span').textContent = figure(-owes);
    });
})();
</script>
@endpush
@endsection
