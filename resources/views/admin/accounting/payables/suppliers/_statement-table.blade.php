{{--
    The statement's lines, shared by the screen and the printed copy.
    $links: true on screen (numbers open the bill or payment).
--}}
<table class="w-full text-sm statement">
    <thead class="bg-gray-50 text-xs text-gray-500 uppercase">
        <tr>
            <th class="px-4 py-2 text-left">{{ __('Date') }}</th>
            <th class="px-4 py-2 text-left">{{ __('Document') }}</th>
            <th class="px-4 py-2 text-left">{{ __('Their invoice') }}</th>
            <th class="px-4 py-2 text-left">{{ __('Description') }}</th>
            <th class="px-4 py-2 text-left">{{ __('Due date') }}</th>
            <th class="px-4 py-2 text-right">{{ __('Billed') }}</th>
            <th class="px-4 py-2 text-right">{{ __('Paid') }}</th>
            <th class="px-4 py-2 text-right">{{ __('Balance') }}</th>
        </tr>
    </thead>
    <tbody class="divide-y divide-gray-100">
        <tr class="bg-gray-50/50">
            <td class="px-4 py-2">{{ $statement['from'] ? format_date($statement['from']) : '—' }}</td>
            <td class="px-4 py-2 text-gray-600" colspan="6">{{ __('Owed at the start of the period') }}</td>
            <td class="px-4 py-2 text-right tabular-nums font-medium">{{ format_amount($statement['opening']) }}</td>
        </tr>
        @forelse($statement['rows'] as $row)
            <tr>
                <td class="px-4 py-2 whitespace-nowrap">{{ format_date($row['date']) }}</td>
                <td class="px-4 py-2 whitespace-nowrap">
                    @if($links)
                        <a href="{{ in_array($row['type'], ['bill', 'bill_void'], true) ? route('admin.supplier-bills.show', $row['model_id']) : route('admin.supplier-payments.show', $row['model_id']) }}" class="text-blue-600 hover:underline">{{ $row['number'] }}</a>
                    @else
                        {{ $row['number'] }}
                    @endif
                </td>
                <td class="px-4 py-2 text-gray-600">{{ $row['reference'] ?: '—' }}</td>
                <td class="px-4 py-2 text-gray-700">{{ $row['description'] }}</td>
                <td class="px-4 py-2 whitespace-nowrap text-gray-600">{{ $row['due_date'] ? format_date($row['due_date']) : '' }}</td>
                <td class="px-4 py-2 text-right tabular-nums">{{ $row['billed'] != 0 ? format_amount($row['billed']) : '' }}</td>
                <td class="px-4 py-2 text-right tabular-nums">{{ $row['paid'] != 0 ? format_amount($row['paid']) : '' }}</td>
                <td class="px-4 py-2 text-right tabular-nums font-medium">{{ format_amount($row['balance']) }}</td>
            </tr>
        @empty
            <tr><td colspan="8" class="px-4 py-6 text-center text-gray-500">{{ __('Nothing billed or paid in this period.') }}</td></tr>
        @endforelse
    </tbody>
    <tfoot class="border-t border-gray-200 font-semibold">
        <tr>
            <td class="px-4 py-2" colspan="5">{{ __('Owed at the end of the period') }}</td>
            <td class="px-4 py-2 text-right tabular-nums">{{ format_amount($statement['billed']) }}</td>
            <td class="px-4 py-2 text-right tabular-nums">{{ format_amount($statement['paid']) }}</td>
            <td class="px-4 py-2 text-right tabular-nums">{{ format_amount($statement['closing']) }}</td>
        </tr>
    </tfoot>
</table>
