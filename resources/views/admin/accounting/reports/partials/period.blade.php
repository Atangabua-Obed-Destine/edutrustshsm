{{-- The period of a statement: a fiscal year, all years, or dates. $choice, $from, $to, $fiscalYears. --}}
<form method="GET" class="{{ $class ?? 'flex flex-wrap items-end gap-2' }}" x-data="{ choice: '{{ $choice }}' }">
    <div>
        <label class="block text-xs text-gray-500 mb-1">{{ __('Fiscal year') }}</label>
        <select name="fiscal_year_id" x-model="choice" style="appearance:auto;-webkit-appearance:menulist;" class="px-3 py-2 border border-gray-300 rounded-lg text-sm">
            @foreach($fiscalYears as $year)
            <option value="{{ $year->id }}" @selected($choice === (string) $year->id)>{{ $year->name }}</option>
            @endforeach
            <option value="all" @selected($choice === 'all')>{{ __('All years') }}</option>
            <option value="dates" @selected($choice === 'dates')>{{ __('Dates chosen') }}</option>
        </select>
    </div>
    <div x-show="choice === 'dates'"><label class="block text-xs text-gray-500 mb-1">{{ __('From') }}</label><input type="date" name="start_date" value="{{ $choice === 'dates' ? $from : '' }}" x-bind:disabled="choice !== 'dates'" class="px-3 py-2 border border-gray-300 rounded-lg text-sm"></div>
    <div x-show="choice === 'dates' || choice === 'all'"><label class="block text-xs text-gray-500 mb-1">{{ __('To') }}</label><input type="date" name="end_date" value="{{ $to }}" x-bind:disabled="choice !== 'dates' && choice !== 'all'" class="px-3 py-2 border border-gray-300 rounded-lg text-sm"></div>
    <button type="submit" class="bg-slate-800 hover:bg-slate-900 text-white px-4 py-2 rounded-lg text-sm font-medium">{{ __('View') }}</button>
    <p class="w-full text-xs text-gray-500">{{ $from ? __(':from to :to', ['from' => format_date($from), 'to' => format_date($to)]) : __('Up to :date', ['date' => format_date($to)]) }}</p>
</form>
