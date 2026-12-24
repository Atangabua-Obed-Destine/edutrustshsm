{{--
    The aging table, shared by the screen and the printed copy.
    $links: true on screen. $detail: true to list each bill under its supplier.
--}}
<table class="w-full text-sm aging">
    <thead class="bg-gray-50 text-xs text-gray-500 uppercase">
        <tr>
            <th class="px-4 py-2 text-left">{{ __('Supplier') }}</th>
            @foreach($buckets as $label)
                <th class="px-4 py-2 text-right">{{ $label }}</th>
            @endforeach
            <th class="px-4 py-2 text-right">{{ __('Total') }}</th>
        </tr>
    </thead>
    <tbody class="divide-y divide-gray-100">
        @forelse($aging['suppliers'] as $row)
            <tr class="supplier-row">
                <td class="px-4 py-2 font-medium text-gray-800">
                    @if($links)
                        <a href="{{ route('admin.suppliers.statement', ['supplier' => $row['supplier_id'], 'to' => $aging['as_of']]) }}" class="text-blue-600 hover:underline">{{ $row['name'] }}</a>
                    @else
                        {{ $row['name'] }}
                    @endif
                </td>
                @foreach(array_keys($buckets) as $key)
                    <td class="px-4 py-2 text-right tabular-nums {{ $key !== 'current' && $row[$key] > 0 ? 'text-red-700' : '' }}">{{ $row[$key] > 0 ? format_amount($row[$key]) : '' }}</td>
                @endforeach
                <td class="px-4 py-2 text-right tabular-nums font-semibold">{{ format_amount($row['total']) }}</td>
            </tr>
            @if($detail)
                @foreach($row['bills'] as $b)
                    <tr class="bill-row text-xs text-gray-600">
                        <td class="pl-8 pr-4 py-1">
                            @if($links)
                                <a href="{{ route('admin.supplier-bills.show', $b->id) }}" class="text-blue-600 hover:underline">{{ $b->number }}</a>
                            @else
                                {{ $b->number }}
                            @endif
                            @if($b->supplier_reference) ({{ $b->supplier_reference }})@endif
                            · {{ __('due :date', ['date' => format_date($b->due_date)]) }}
                            @if($b->days_overdue > 0) · {{ __(':days days late', ['days' => $b->days_overdue]) }}@endif
                        </td>
                        @foreach(array_keys($buckets) as $key)
                            <td class="px-4 py-1 text-right tabular-nums">{{ $b->bucket === $key ? format_amount($b->owed) : '' }}</td>
                        @endforeach
                        <td class="px-4 py-1"></td>
                    </tr>
                @endforeach
            @endif
        @empty
            <tr><td colspan="{{ count($buckets) + 2 }}" class="px-4 py-8 text-center text-gray-500">{{ __('Nothing is owed to suppliers on this date.') }}</td></tr>
        @endforelse
    </tbody>
    <tfoot class="border-t border-gray-200 font-semibold">
        <tr>
            <td class="px-4 py-2">{{ __('Total') }}</td>
            @foreach(array_keys($buckets) as $key)
                <td class="px-4 py-2 text-right tabular-nums">{{ format_amount($aging['totals'][$key]) }}</td>
            @endforeach
            <td class="px-4 py-2 text-right tabular-nums">{{ format_amount($aging['totals']['total']) }}</td>
        </tr>
    </tfoot>
</table>
