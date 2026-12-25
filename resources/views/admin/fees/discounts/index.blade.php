@extends('layouts.admin')
@section('title', __('Fee Discounts & Waivers'))

@section('content')
<div class="max-w-6xl mx-auto space-y-6">
    <div class="flex items-center justify-between">
        <div>
            <h1 class="text-2xl font-bold text-gray-800">{{ __('Discounts & Waivers') }}</h1>
            <p class="text-sm text-gray-500 mt-1">{{ __('Manage scholarships, staff discounts, and financial aid') }}</p>
        </div>
        @can('fee-discount.create')<a href="{{ route('admin.fee-discounts.create') }}" class="px-4 py-2.5 bg-[#1e293b] text-white rounded-lg hover:bg-[#334155] text-sm font-medium">{{ $asks ? __('+ Ask for a discount') : __('+ Apply Discount') }}</a>@endcan
    </div>

    {{-- Asked for, and waiting for an administrator --}}
    @if($waiting->isNotEmpty())
    <div class="bg-white rounded-xl shadow-sm border border-gray-200 border-l-4 border-l-amber-500">
        <div class="px-6 py-4 border-b border-gray-200">
            <h2 class="font-semibold text-gray-800">{{ __('Waiting for approval') }}</h2>
            <p class="text-xs text-gray-500">{{ __('Nothing changes on the bill until an administrator approves.') }}</p>
        </div>
        <div class="divide-y divide-gray-100">
            @foreach($waiting as $w)
            <div class="px-6 py-4 space-y-3">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <p class="font-semibold text-gray-900">{{ $w->request->enrollment?->student?->full_name ?? '—' }} <span class="text-xs font-normal text-gray-500">{{ $w->request->enrollment?->student?->student_id }} · {{ $w->request->enrollment?->classSection?->name }}</span>
                            {{-- Which year's bill it comes off: a request can outlast the year it was made in. --}}
                            @if($currentYear && $w->request->enrollment && (int) $w->request->enrollment->academic_session_id !== (int) $currentYear)
                            <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-amber-100 text-amber-800">{{ __('Bill of :year, not this year', ['year' => $w->request->enrollment->academicSession?->name ?? '—']) }}</span>
                            @else
                            <span class="text-xs font-normal text-gray-500">· {{ $w->request->enrollment?->academicSession?->name }}</span>
                            @endif
                        </p>
                        <p class="text-sm text-gray-800">{{ $w->request->inWords() }} · {{ __($reasons[$w->request->reason] ?? $w->request->reason) }}</p>
                        @if($w->request->description)<p class="text-sm text-gray-600">{{ $w->request->description }}</p>@endif
                        <p class="text-xs text-gray-400 mt-1">{{ __('Asked :date by :user', ['date' => $w->request->created_at->format('d/m/Y H:i'), 'user' => $w->request->requestedBy?->full_name ?? '—']) }}</p>
                    </div>
                    <div class="text-sm text-right">
                        @foreach($w->off as $o)
                        <p class="text-gray-600">{{ $o['fee']->feeCategory?->name }}: <span class="font-medium text-gray-900 tabular-nums">−{{ format_amount($o['amount']) }}</span> <span class="text-xs text-gray-400">({{ __('owes :amount now', ['amount' => format_amount($o['fee']->balance)]) }})</span></p>
                        @endforeach
                    </div>
                </div>
                @if($w->held->isNotEmpty())<p class="text-sm text-amber-800">{{ __('Already has: :what', ['what' => $w->held->map->inWords()->join(', ')]) }}</p>@endif
                @if($w->problem)<p class="text-sm text-red-700">{{ $w->problem }}</p>
                @elseif($w->off->isEmpty())<p class="text-sm text-amber-800">{{ \App\Services\FeeDiscounts::nothingComesOff(given: false) }}</p>@endif
                <div class="flex flex-wrap items-center gap-2">
                    @can('fee-discount.approve')
                    @if((int) $w->request->requested_by === (int) auth()->id() && ! auth()->user()->isAdmin())
                    <p class="text-sm text-amber-800">{{ __('You asked for this discount: someone else approves it.') }}</p>
                    @elseif(! $w->problem)
                    <form method="POST" action="{{ route('admin.fee-discounts.requests.approve', $w->request) }}"
                          data-ask="{{ __('Give this discount? What the family owes goes down at once: :what.', ['what' => $w->request->inWords()]) }}">@csrf
                        <button type="submit" class="bg-blue-600 hover:bg-blue-700 text-white px-3 py-1.5 rounded-lg text-sm">{{ __('Approve') }}</button>
                    </form>
                    @endif
                    <form method="POST" action="{{ route('admin.fee-discounts.requests.reject', $w->request) }}" class="flex gap-2" data-ask="{{ __('Refuse this discount?') }}">@csrf
                        <input type="text" name="rejection_reason" required minlength="5" maxlength="500" placeholder="{{ __('Why is it refused?') }}"
                               class="px-3 py-1.5 border border-gray-300 rounded-lg text-sm">
                        <button type="submit" class="border border-red-200 text-red-600 hover:bg-red-50 px-3 py-1.5 rounded-lg text-sm">{{ __('Refuse') }}</button>
                    </form>
                    @endcan
                    @if((int) $w->request->requested_by === (int) auth()->id())
                    @can('fee-discount.create')
                    <form method="POST" action="{{ route('admin.fee-discounts.requests.withdraw', $w->request) }}" data-ask="{{ __('Take back this request?') }}">@csrf @method('DELETE')
                        <button type="submit" class="border border-gray-300 hover:bg-gray-50 px-3 py-1.5 rounded-lg text-sm">{{ __('Take back the request') }}</button>
                    </form>
                    @endcan
                    @endif
                </div>
            </div>
            @endforeach
        </div>
    </div>
    @endif

    @if($refused->isNotEmpty())
    <details class="bg-white rounded-xl shadow-sm border border-gray-200 px-6 py-4">
        <summary class="cursor-pointer text-sm font-medium text-gray-700">{{ __('Refused in the last 30 days') }} ({{ $refused->count() }})</summary>
        <div class="mt-3 space-y-2 text-sm">
            @foreach($refused as $r)
            <p><span class="font-medium text-gray-900">{{ $r->enrollment?->student?->full_name ?? '—' }}</span> · {{ $r->inWords() }}<br>
                <span class="text-red-700">{{ $r->rejection_reason }}</span>
                <span class="text-xs text-gray-400">{{ __('Asked by :asker, refused :date by :user', ['asker' => $r->requestedBy?->full_name ?? '—', 'date' => $r->reviewed_at->format('d/m/Y'), 'user' => $r->reviewedBy?->full_name ?? '—']) }}</span></p>
            @endforeach
        </div>
    </details>
    @endif

    {{-- Stats Cards --}}
    <div class="grid grid-cols-2 md:grid-cols-4 gap-4">
        <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-4">
            <p class="text-xs text-gray-500 uppercase tracking-wider">{{ __('Total Discounts') }}</p>
            <p class="text-2xl font-bold text-gray-800 mt-1">{{ $stats['total'] }}</p>
        </div>
        <div class="bg-white rounded-lg border border-gray-200 border-l-4 border-l-purple-500 p-4">
            <p class="text-xs text-purple-600 uppercase tracking-wider">{{ __('Scholarships') }}</p>
            <p class="text-2xl font-bold text-purple-700 mt-1">{{ $stats['scholarship'] }}</p>
        </div>
        <div class="bg-white rounded-lg border border-gray-200 border-l-4 border-l-blue-500 p-4">
            <p class="text-xs text-blue-600 uppercase tracking-wider">{{ __('Staff Children') }}</p>
            <p class="text-2xl font-bold text-blue-700 mt-1">{{ $stats['staff_child'] }}</p>
        </div>
        <div class="bg-white rounded-lg border border-gray-200 border-l-4 border-l-amber-500 p-4">
            <p class="text-xs text-amber-600 uppercase tracking-wider">{{ __('Financial Hardship') }}</p>
            <p class="text-2xl font-bold text-amber-700 mt-1">{{ $stats['hardship'] }}</p>
        </div>
    </div>

    {{-- Filters, sorting and paging redraw only this part (data-list-region). --}}
    <div class="space-y-6" data-list-region="fee-discounts">
    {{-- Filter --}}
    <form method="GET" class="flex items-center gap-3 bg-white rounded-lg shadow-sm border px-4 py-3" data-auto-submit>
        @if(request('sort'))<input type="hidden" name="sort" value="{{ request('sort') }}"><input type="hidden" name="dir" value="{{ request('dir') }}">@endif
        <select name="reason" class="rounded-lg border border-gray-300 text-sm px-3 py-2">
            <option value="">{{ __('All Reasons') }}</option>
            @foreach(['scholarship' => 'Scholarship', 'staff_child' => 'Staff Child', 'sibling' => 'Sibling', 'financial_hardship' => 'Financial Hardship', 'merit' => 'Merit', 'other' => 'Other'] as $val => $label)
                <option value="{{ $val }}" {{ request('reason') == $val ? 'selected' : '' }}>{{ __($label) }}</option>
            @endforeach
        </select>
    </form>

    {{-- Table --}}
    <div class="bg-white rounded-xl shadow-sm border border-gray-200 overflow-hidden">
        <x-list.toolbar :list="$list" :rows="$discounts" />
        <table class="w-full text-sm">
            <thead class="bg-gray-50 text-xs text-gray-500 uppercase tracking-wider">
                <tr>
                    <x-list.th :list="$list" key="student" class="px-6 py-3 text-left" />
                    <x-list.th :list="$list" key="class" class="px-6 py-3 text-left" />
                    <x-list.th :list="$list" key="reason" class="px-6 py-3 text-left" />
                    <x-list.th :list="$list" key="type" class="px-6 py-3 text-center" />
                    <x-list.th :list="$list" key="value" class="px-6 py-3 text-right" />
                    <x-list.th :list="$list" key="applies_to" class="px-6 py-3 text-left" />
                    <x-list.th :list="$list" key="approved_by" class="px-6 py-3 text-left" />
                    <th class="px-6 py-3 text-right">{{ __('Actions') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
                @forelse($discounts as $d)
                <tr class="hover:bg-gray-50">
                    <td class="px-6 py-4 font-medium text-gray-900">
                        {{ $d->enrollment->student->full_name ?? __('N/A') }}
                        <div class="text-xs text-gray-400">{{ $d->enrollment->student->student_id ?? '' }}</div>
                    </td>
                    <td class="px-6 py-4 text-gray-600">{{ $d->enrollment->classSection->name ?? __('N/A') }}
                        @if($currentYear && $d->enrollment && (int) $d->enrollment->academic_session_id !== (int) $currentYear)<div class="text-xs text-amber-700">{{ $d->enrollment->academicSession?->name }}</div>@endif
                    </td>
                    <td class="px-6 py-4">
                        @php $reasonColors = ['scholarship' => 'purple', 'staff_child' => 'blue', 'sibling' => 'cyan', 'financial_hardship' => 'amber', 'merit' => 'emerald', 'other' => 'gray']; $c = $reasonColors[$d->reason] ?? 'gray'; @endphp
                        <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-{{ $c }}-100 text-{{ $c }}-800">
                            {{ say_code($d->reason) }}
                        </span>
                    </td>
                    <td class="px-6 py-4 text-center">
                        <span class="font-mono text-xs bg-gray-100 px-2 py-0.5 rounded">{{ __(ucfirst($d->discount_type)) }}</span>
                    </td>
                    <td class="px-6 py-4 text-right font-semibold">
                        {{ $d->discount_type === 'percentage' ? number_format($d->value, 1) . '%' : format_amount($d->value) . ' FCFA' }}
                    </td>
                    <td class="px-6 py-4 text-gray-600 text-xs">
                        {{ $d->apply_to === 'all_fees' ? __('All fees') : ($d->feeCategory->name ?? __('Specific')) }}
                    </td>
                    <td class="px-6 py-4 text-gray-500 text-xs">{{ $d->approvedBy->full_name ?? __('System') }}</td>
                    <td class="px-6 py-4 text-right">
                        @can('fee-discount.delete')
                        <form action="{{ route('admin.fee-discounts.destroy', $d) }}" method="POST" data-ask="{{ __('Remove this discount? Student fees will be recalculated.') }}">
                            @csrf @method('DELETE')
                            <button class="text-red-600 hover:text-red-800 text-xs font-medium">{{ __('Remove') }}</button>
                        </form>
                        @endcan
                    </td>
                </tr>
                @empty
                <tr><td colspan="8" class="px-6 py-12 text-center text-gray-400">{{ __('No discounts applied yet.') }}</td></tr>
                @endforelse
            </tbody>
        </table>

        @if($discounts->hasPages())
        <div class="px-6 py-3 border-t border-gray-200">{{ $discounts->links() }}</div>
        @endif
    </div>
    </div>
</div>
@endsection
