{{--
    The income and the expense lists, as on paxhitestbed. Read from the top
    they say: which period, how much, how it moved, and then the records.

    $kind income|expense, $rows, $categories, $filter, $address, $summary, $list.
--}}
<?php
    $currency = \App\Models\SchoolSetting::current()->money_name ?? 'FCFA';
    $base = 'admin.account.'.$kind;
    $window = $filter['window'];
    // Shades of one colour: these are parts of the same money, not different things.
    $shades = $kind === 'expense' ? ['#eb6834', '#f08a5f', '#f5ac8a', '#f9cdb5', '#fde6da'] : ['#2a78d6', '#5593e0', '#7faeea', '#aac9f3', '#d4e4f9'];
    $th = 'px-4 py-3 text-left text-xs font-semibold text-gray-500 uppercase';
    $small = 'w-full px-3 py-2 border border-gray-300 rounded-lg text-sm outline-none focus:ring-2 focus:ring-blue-500';
    $colour = $kind === 'income' ? 'text-green-700' : 'text-red-700';
?>
<div class="space-y-4" x-data="{ record: null }" @keydown.escape.window="record = null">
    {{-- Filters, sorting and paging redraw only this part (data-list-region). --}}
    <div class="space-y-4" data-list-region="{{ $kind }}s">
        <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-5" data-band>
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div>
                    <p class="text-xs font-semibold uppercase tracking-wide text-gray-500">{{ __('Showing') }}</p>
                    <h3 class="text-lg font-semibold text-gray-800">{{ $window['label'] }}</h3>
                    @if($window['start'] && $window['end'])
                        <p class="text-xs text-gray-500">{{ format_date($window['start']) }} – {{ format_date($window['end']) }}</p>
                    @endif
                </div>
                <div class="text-right">
                    <p class="text-xs font-semibold uppercase tracking-wide text-gray-500">{{ $kind === 'income' ? __('Income') : __('Expenses') }}</p>
                    <p class="text-2xl font-bold tabular-nums text-gray-900">{{ format_amount($summary['total']) }} <span class="text-sm font-medium text-gray-500">{{ $currency }}</span></p>
                    <p class="text-xs text-gray-500">{{ trans_choice('{0} no records|{1} :count record|[2,*] :count records', $summary['count'], ['count' => format_amount($summary['count'])]) }}</p>
                </div>
            </div>
            @if($summary['total'] > 0)
                <div class="mt-4 flex overflow-hidden rounded-full" style="height: 8px" aria-hidden="true">
                    @foreach($summary['methods'] as $i => $m)
                        <span style="width: {{ round($m['total'] / $summary['total'] * 100, 2) }}%; background: {{ $shades[$i % 5] }}" title="{{ $m['label'] }}"></span>
                    @endforeach
                </div>
                <div class="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-xs text-gray-600">
                    @foreach($summary['methods'] as $i => $m)
                        <span class="inline-flex items-center gap-1.5"><span class="rounded-full" style="width: 8px; height: 8px; background: {{ $shades[$i % 5] }}"></span>{{ $m['label'] }} <b class="tabular-nums text-gray-800">{{ format_amount($m['total']) }}</b> <span class="text-gray-500">({{ $m['count'] }})</span></span>
                    @endforeach
                </div>
            @endif
        </div>

        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex flex-wrap gap-2" data-ranges>
                @foreach($window['ranges'] as $range)
                    <a href="{{ route($base.'.index', array_filter(['title' => $filter['title'], 'category_id' => $filter['categories'] ?: null, 'from_date' => $range['start'], 'to_date' => $range['end'], 'all' => $range['start'] === null ? 1 : null])) }}"
                       @if($range['active']) aria-current="true" @endif
                       class="px-3 py-1.5 rounded-lg border text-sm {{ $range['active'] ? 'bg-[#1e293b] text-white border-gray-800' : 'bg-white text-gray-600 border-gray-300 hover:bg-gray-50' }}">{{ $range['label'] }}</a>
                @endforeach
            </div>
            <div class="flex items-center gap-2">
                <a href="{{ route($base.'.report', $address) }}" data-no-swap data-no-busy class="px-4 py-2 rounded-lg border border-gray-300 bg-white text-sm font-medium text-gray-700 hover:bg-gray-50" title="{{ __('This filtered list as a report under the letterhead, with every record') }}">{{ __('Printed report') }}</a>
                @can($kind.'.create')
                    <a href="{{ route($base.'.create') }}" class="bg-[#1e293b] hover:bg-[#334155] text-white px-4 py-2 rounded-lg text-sm font-medium">+ {{ __('Add New') }}</a>
                @endcan
            </div>
        </div>

        <form method="GET" class="bg-white rounded-xl shadow-sm border border-gray-200 p-4 grid grid-cols-1 md:grid-cols-5 gap-3 items-end" data-auto-submit>
            @if(request('sort'))<input type="hidden" name="sort" value="{{ request('sort') }}"><input type="hidden" name="dir" value="{{ request('dir') }}">@endif
            <div>
                <label for="find-title" class="block text-xs font-medium text-gray-500 mb-1">{{ __('Title') }}</label>
                <input type="text" name="title" id="find-title" value="{{ $filter['title'] }}" class="{{ $small }}">
            </div>
            {{-- Several at once, so two kinds of income are one question. None ticked means every one. --}}
            <div>
                <span class="block text-xs font-medium text-gray-500 mb-1">{{ __('Category') }}</span>
                <details class="relative" onchange="event.stopPropagation()">
                    <summary class="{{ $small }} bg-white cursor-pointer truncate">{{ $filter['categories'] === [] ? __('All') : $categories->whereIn('id', $filter['categories'])->pluck('title')->implode(', ') }}</summary>
                    <div class="absolute z-20 mt-1 w-64 max-h-64 overflow-y-auto rounded-lg border border-gray-200 bg-white p-2 shadow-lg">
                        @forelse($categories as $c)
                            <label class="flex items-start gap-2 rounded px-2 py-1 text-sm text-gray-700 hover:bg-gray-50"><input type="checkbox" name="category_id[]" value="{{ $c->id }}" class="mt-0.5 rounded" @checked(in_array($c->id, $filter['categories'], true))><span>{{ $c->title }}</span></label>
                        @empty
                            <p class="px-2 py-1 text-sm text-gray-500">{{ __('No categories yet.') }}</p>
                        @endforelse
                    </div>
                </details>
            </div>
            <div>
                <label for="find-from" class="block text-xs font-medium text-gray-500 mb-1">{{ __('From Date') }}</label>
                <input type="date" name="from_date" id="find-from" value="{{ $window['start'] }}" class="{{ $small }}">
            </div>
            <div>
                <label for="find-to" class="block text-xs font-medium text-gray-500 mb-1">{{ __('To Date') }}</label>
                <input type="date" name="to_date" id="find-to" value="{{ $window['end'] }}" class="{{ $small }}">
            </div>
            <button type="submit" class="w-full bg-slate-800 hover:bg-slate-900 text-white px-4 py-2 rounded-lg text-sm font-medium">{{ __('Filter') }}</button>
        </form>

        <div class="bg-white rounded-xl shadow-sm border border-gray-200 overflow-hidden">
            <x-list.toolbar :list="$list" :rows="$rows" />
            <div class="overflow-x-auto">
            <table class="w-full">
                <thead class="bg-gray-50 border-b border-gray-200">
                    <tr>
                        <th class="{{ $th }}">#</th>
                        @foreach(['date', 'title', 'category', 'method', 'invoice_id'] as $key)
                            <x-list.th :list="$list" :key="$key" class="{{ $th }}" />
                        @endforeach
                        <x-list.th :list="$list" key="amount" class="px-4 py-3 text-right text-xs font-semibold text-gray-500 uppercase" />
                        <th class="px-4 py-3 text-right text-xs font-semibold text-gray-500 uppercase">{{ __('Actions') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200">
                    @forelse($rows as $i => $row)
                    <?php $seen = [
                        'title' => $row->title, 'amount' => format_amount($row->amount), 'note' => $row->note,
                        'file' => private_file_url($kind, $row, 'attach'), 'edit' => auth()->user()->can($kind.'.edit') ? route($base.'.edit', $row) : null,
                        'lines' => array_values(array_filter([
                            [__('Category'), $row->category?->title ?? '—'],
                            $row->budgetLine ? [__('Budget line'), $row->budgetLine->label] : null,
                            [__('Date'), format_date($row->date)],
                            [__('Payment Method'), say_code($row->payment_method, __('Not recorded'))],
                            [__('Payment Account'), $row->paymentAccount?->title ?? __('Unlinked')],
                            $row->invoice_id ? [__('Invoice ID'), $row->invoice_id] : null,
                            $row->reference ? [__('Reference'), $row->reference] : null,
                            [__('Recorded by'), ($row->recordedBy?->full_name ?? '—').' · '.format_date($row->created_at, true)],
                        ])),
                    ]; ?>
                    <tr class="hover:bg-gray-50">
                        <td class="px-4 py-3 text-sm text-gray-500">{{ $rows->firstItem() + $i }}</td>
                        <td class="px-4 py-3 text-sm text-gray-600 whitespace-nowrap">{{ format_date($row->date) }}</td>
                        <td class="px-4 py-3 text-sm font-medium text-gray-900">{{ $row->title }}@if($row->attach) <span title="{{ __('Attachment') }}" aria-label="{{ __('Attachment') }}">📎</span>@endif</td>
                        <td class="px-4 py-3 text-sm text-gray-600">{{ $row->category?->title }}</td>
                        <td class="px-4 py-3 text-sm text-gray-600">{{ say_code($row->payment_method) }}</td>
                        <td class="px-4 py-3 text-sm text-gray-500">{{ $row->invoice_id ?? '—' }}</td>
                        <td class="px-4 py-3 text-sm text-right font-medium tabular-nums whitespace-nowrap {{ $colour }}">{{ format_amount($row->amount) }}</td>
                        <td class="px-4 py-3 text-right space-x-2 whitespace-nowrap">
                            <button type="button" @click="record = @js($seen)" class="text-gray-600 hover:text-gray-900 text-sm font-medium">{{ __('View') }}</button>
                            @can($kind.'.edit')
                                <a href="{{ route($base.'.edit', $row) }}" class="text-blue-600 hover:text-blue-800 text-sm font-medium">{{ __('Edit') }}</a>
                            @endcan
                            @can($kind.'.delete')
                                <form method="POST" action="{{ route($base.'.destroy', $row) }}" class="inline" data-ask="{{ $kind === 'income' ? __('Delete this income?') : __('Delete this expense?') }}">
                                    @csrf @method('DELETE')
                                    <button type="submit" class="text-red-600 hover:text-red-800 text-sm font-medium">{{ __('Delete') }}</button>
                                </form>
                            @endcan
                        </td>
                    </tr>
                    @empty
                    <tr><td colspan="8" class="px-4 py-8 text-center text-gray-500">{{ __('Nothing recorded in this period.') }}<br><span class="text-xs">{{ __('Widen the dates, or clear the filters, to see more.') }}</span></td></tr>
                    @endforelse
                </tbody>
                @if($rows->count())
                <tfoot class="bg-gray-50 border-t border-gray-200">
                    <tr>
                        <td colspan="6" class="px-4 py-3 text-sm font-semibold text-gray-700 text-right">{{ __('Total (filtered)') }}</td>
                        <td class="px-4 py-3 text-sm font-bold text-right tabular-nums whitespace-nowrap {{ $colour }}">{{ format_amount($summary['total']) }} {{ $currency }}</td>
                        <td></td>
                    </tr>
                </tfoot>
                @endif
            </table>
            </div>
        </div>

        <div>{{ $rows->links() }}</div>
    </div>

    {{-- One record, read back: its amount first, for that is what it was opened to check. --}}
    <div x-show="record" x-cloak class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4">
        <div class="bg-white rounded-xl shadow-xl w-full max-w-md overflow-y-auto p-6" style="max-height: 90vh" role="dialog" aria-modal="true" data-record @click.outside="record = null">
            <p class="text-xs font-semibold uppercase tracking-wide text-gray-500">{{ $kind === 'income' ? __('Income') : __('Expense') }}</p>
            <p class="text-2xl font-bold tabular-nums text-gray-900"><span x-text="record?.amount"></span> <span class="text-sm font-medium text-gray-500">{{ $currency }}</span></p>
            <p class="text-sm font-medium text-gray-700 mb-4" x-text="record?.title"></p>
            <dl class="divide-y divide-gray-100 text-sm">
                <template x-for="line in (record?.lines || [])" :key="line[0]">
                    <div class="flex justify-between gap-4 py-2"><dt class="text-gray-500" x-text="line[0]"></dt><dd class="text-right font-medium text-gray-800 break-words" x-text="line[1]"></dd></div>
                </template>
                <div class="flex justify-between gap-4 py-2"><dt class="text-gray-500">{{ __('Attachment') }}</dt>
                    <dd class="text-right font-medium"><a x-show="record?.file" :href="record?.file || '#'" target="_blank" rel="noopener" class="text-blue-600 hover:underline">{{ __('Open the file') }}</a><span x-show="!record?.file" class="text-gray-500">{{ __('No receipt attached.') }}</span></dd></div>
            </dl>
            <div x-show="record?.note" class="mt-3 rounded-lg bg-gray-50 px-3 py-2 text-sm text-gray-700 whitespace-pre-line break-words" x-text="record?.note"></div>
            <div class="mt-5 flex justify-end gap-3">
                <a x-show="record?.edit" :href="record?.edit || '#'" class="px-4 py-2 rounded-lg border border-gray-300 text-sm text-gray-700">{{ __('Edit') }}</a>
                <button type="button" @click="record = null" class="bg-[#1e293b] hover:bg-[#334155] text-white px-5 py-2 rounded-lg text-sm font-medium">{{ __('Close') }}</button>
            </div>
        </div>
    </div>
</div>
