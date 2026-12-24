{{--
    One preview, as App\Services\Accounting\Concerns\Previews builds it.
    The root's data-ok tells the review dialog whether Confirm may be offered.
--}}
<div class="review-preview space-y-4 text-sm" data-ok="{{ $p['ok'] ? '1' : '0' }}">
    @if($p['title'] ?? '')
        <h4 class="font-semibold text-gray-900">{{ $p['title'] }}</h4>
    @endif

    @foreach($p['problems'] as $problem)
        <div class="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-red-800">{{ $problem }}</div>
    @endforeach
    @foreach($p['warnings'] as $warning)
        <div class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-amber-800">{{ $warning }}</div>
    @endforeach

    @if($p['summary'])
        <dl class="grid grid-cols-1 sm:grid-cols-2 gap-x-6 border border-gray-200 rounded-lg divide-y divide-gray-100 sm:divide-y-0">
            @foreach($p['summary'] as [$label, $value])
                <div class="flex justify-between gap-4 px-3 py-1.5 sm:border-b sm:border-gray-100">
                    <dt class="text-gray-500">{{ $label }}</dt>
                    <dd class="text-right font-medium text-gray-900 tabular-nums">{{ $value }}</dd>
                </div>
            @endforeach
        </dl>
    @endif

    @foreach($p['entries'] as $e)
        @continue(! $e)
        <div class="border border-gray-200 rounded-lg overflow-hidden">
            <div class="flex flex-wrap items-baseline justify-between gap-2 bg-gray-50 px-3 py-2 border-b border-gray-200">
                <span class="font-medium text-gray-800">{{ $e['title'] }}</span>
                <span class="text-xs text-gray-500">
                    {{ $e['number'] ?? '' }} · {{ $e['date'] }}@if($e['period']) · {{ __('Month') }}: {{ $e['period'] }}@endif
                </span>
            </div>
            <table class="w-full text-sm">
                <thead class="text-xs uppercase tracking-wide text-gray-500">
                    <tr>
                        <th class="px-3 py-1.5 text-left font-medium">{{ __('Account') }}</th>
                        <th class="px-3 py-1.5 text-left font-medium">{{ __('Description') }}</th>
                        <th class="px-3 py-1.5 text-right font-medium">{{ __('Debit') }}</th>
                        <th class="px-3 py-1.5 text-right font-medium">{{ __('Credit') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @foreach($e['lines'] as $l)
                        <tr>
                            <td class="px-3 py-1.5 text-gray-800">{{ $l['account'] }}</td>
                            <td class="px-3 py-1.5 text-gray-500">{{ $l['description'] }}</td>
                            <td class="px-3 py-1.5 text-right tabular-nums">{{ $l['debit'] > 0 ? format_amount($l['debit']) : '' }}</td>
                            <td class="px-3 py-1.5 text-right tabular-nums">{{ $l['credit'] > 0 ? format_amount($l['credit']) : '' }}</td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot class="border-t border-gray-200 font-semibold">
                    <tr>
                        <td class="px-3 py-1.5" colspan="2">{{ __('Total') }}</td>
                        <td class="px-3 py-1.5 text-right tabular-nums">{{ format_amount($e['debit']) }}</td>
                        <td class="px-3 py-1.5 text-right tabular-nums">{{ format_amount($e['credit']) }}</td>
                    </tr>
                </tfoot>
            </table>
        </div>
    @endforeach

    @foreach($p['effects'] as $effect)
        <div class="border border-gray-200 rounded-lg overflow-hidden">
            <div class="bg-gray-50 px-3 py-2 border-b border-gray-200 font-medium text-gray-800">{{ $effect['title'] }}</div>
            <table class="w-full text-sm">
                <thead class="text-xs uppercase tracking-wide text-gray-500">
                    <tr>
                        @foreach($effect['headers'] as $i => $h)
                            <th class="px-3 py-1.5 font-medium {{ $i === 0 ? 'text-left' : 'text-right' }}">{{ $h }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @foreach($effect['rows'] as $row)
                        <tr>
                            @foreach($row as $i => $cell)
                                <td class="px-3 py-1.5 {{ $i === 0 ? 'text-gray-800' : 'text-right tabular-nums' }}">{{ $cell }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endforeach

    @foreach($p['notes'] as $note)
        <p class="text-gray-500">{{ $note }}</p>
    @endforeach
</div>
