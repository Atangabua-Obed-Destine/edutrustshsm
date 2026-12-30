{{-- One account on a statement, opening its ledger for the same dates. Contra accounts (depreciation, provisions) show negative. --}}
<div class="flex justify-between text-sm py-1">
    <span class="text-gray-700"><a href="{{ route('admin.accounting-reports.account-ledger', array_filter(['account_id' => $row->account->id, 'start_date' => $from ?? null, 'end_date' => $to ?? null])) }}" class="hover:text-blue-700 hover:underline" title="{{ __('Open its ledger') }}"><span class="font-mono text-gray-400">{{ $row->account->account_code }}</span> {{ $row->account->account_name }}</a>@include('admin.accounting.reports.partials.account-flag', ['flag' => $row->flag ?? null])</span>
    <span class="{{ $row->balance < 0 ? 'text-red-700' : '' }}">{{ format_amount($row->balance, true) }}</span>
</div>
