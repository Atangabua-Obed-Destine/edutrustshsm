{{-- One account on a statement. Contra accounts (depreciation, provisions) show negative. --}}
<div class="flex justify-between text-sm py-1">
    <span class="text-gray-700"><span class="font-mono text-gray-400">{{ $row->account->account_code }}</span> {{ $row->account->account_name }}@include('admin.accounting.reports.partials.account-flag', ['flag' => $row->flag ?? null])</span>
    <span class="{{ $row->balance < 0 ? 'text-red-700' : '' }}">{{ format_amount($row->balance, true) }}</span>
</div>
