{{--
    Heading, then category: the Income & Expenditure sheet's own order, as on
    paxhitestbed. A plain list of categories said nothing about the line a
    figure would land on, and offered some that land on none.

    $choices from BudgetLineChoices::formData(), $kind income|expense, $selected.
--}}
<?php
    $kept = $choices['kept'];
    $chosen = $choices['categories']->firstWhere('id', (int) $selected);
    $under = $chosen['heading_id'] ?? ($kept && $kept['id'] === (int) $selected ? 'kept' : null);
?>
@if($choices['in_use'])
<div>
    <label for="budget_heading" class="block text-sm font-medium text-gray-700 mb-1">{{ __('Budget Heading') }} <span class="text-red-500">*</span></label>
    {{-- No name: it only narrows the list beside it. The line comes from the category. --}}
    <select id="budget_heading" data-budget-heading style="appearance:auto;-webkit-appearance:menulist;" class="{{ $field }}">
        <option value="">{{ __('Select') }}</option>
        @foreach($choices['headings'] as $heading)
            <option value="{{ $heading['id'] }}" @selected((string) $under === (string) $heading['id'])>{{ $heading['label'] }} ({{ trans_choice('{1} :count category|[2,*] :count categories', $heading['count'], ['count' => $heading['count']]) }})</option>
        @endforeach
        @if($kept)
            <option value="kept" @selected($under === 'kept')>{{ __('— Not filed under a budget line —') }}</option>
        @endif
    </select>
    <p class="text-xs text-gray-500 mt-1">{{ __('Choose the heading first; the categories filed under it appear beside.') }}</p>
</div>
@endif
<div>
    <label for="category_id" class="block text-sm font-medium text-gray-700 mb-1">{{ __('Category') }} <span class="text-red-500">*</span></label>
    <select name="category_id" id="category_id" required style="appearance:auto;-webkit-appearance:menulist;" class="{{ $field }}"
            data-choose="{{ __('Select') }}" data-first="{{ __('Choose a heading first') }}" data-posts="{{ __('Posts to') }}" data-nowhere="{{ __('This category reaches no line of the sheet.') }}">
        <option value="">{{ __('Select') }}</option>
        @foreach($choices['categories'] as $c)
            <option value="{{ $c['id'] }}" data-heading="{{ $c['heading_id'] }}" data-line="{{ $c['line'] }}" @selected((int) $selected === $c['id'])>{{ $c['title'] }}@if($c['line']) — {{ $c['line'] }}@endif</option>
        @endforeach
        @if($kept)
            <option value="{{ $kept['id'] }}" data-heading="kept" @selected((int) $selected === $kept['id'])>{{ $kept['title'] }}</option>
        @endif
    </select>
    <p class="text-xs text-gray-500 mt-1" data-category-line></p>
    @error('category_id') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
</div>

@if($kept && $choices['in_use'])
    <div class="md:col-span-3 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
        <strong>{{ $kept['title'] }}</strong>: {{ __('it is not filed under a budget line, so money recorded against it appears on no line of the Income & Expenditure sheet.') }} {{ $kept['reason'] }}
        {{ __('This record keeps it so it can still be corrected, but any other category you choose must be filed under a heading.') }}
        @can('budget-line.view') <a href="{{ route('admin.budget-line.index') }}" target="_blank" class="font-medium underline">{{ __('Fix it in Budget Lines') }}</a> @endcan
    </div>
@endif

@if($choices['unlinked']->isNotEmpty())
    <div class="md:col-span-3 rounded-lg border border-blue-200 bg-blue-50 px-4 py-3 text-sm text-blue-800" data-unfiled>
        {{ trans_choice('{1} :count active category is not filed under any budget line and cannot be chosen here:|[2,*] :count active categories are not filed under any budget line and cannot be chosen here:', $choices['unlinked']->count(), ['count' => $choices['unlinked']->count()]) }}
        <strong>{{ $choices['unlinked']->pluck('title')->take(6)->implode(', ') }}</strong>@if($choices['unlinked']->count() > 6) {{ __('and :more more', ['more' => $choices['unlinked']->count() - 6]) }}@endif.
        @can('budget-line.view')
            <a href="{{ route('admin.budget-line.index') }}" target="_blank" class="font-medium underline">{{ __('File them under a line') }}</a> {{ __('to make them available.') }}
        @else
            {{ __('Ask the accountant to file them under a line.') }}
        @endcan
    </div>
@elseif($choices['categories']->isEmpty() && ! $kept)
    <div class="md:col-span-3 rounded-lg border border-blue-200 bg-blue-50 px-4 py-3 text-sm text-blue-800">
        {{ $kind === 'income' ? __('The school has no kinds of income yet, so there is nothing to choose.') : __('The school has no kinds of expense yet, so there is nothing to choose.') }}
        @can('school-settings.edit')
            <a href="{{ route('admin.school-standard.index') }}" target="_blank" class="font-medium underline">{{ __('Add the usual ones, already filed under their lines') }}</a>
        @elsecan($kind.'-category.view')
            <a href="{{ route('admin.account.'.$kind.'-category.index') }}" target="_blank" class="font-medium underline">{{ __('Add them') }}</a>
        @endcan
    </div>
@elseif(! $choices['in_use'])
    @can('budget-line.edit')
    <div class="md:col-span-3 rounded-lg border border-blue-200 bg-blue-50 px-4 py-3 text-sm text-blue-800">
        {{ __('The school has no Income & Expenditure sheet yet, so what is recorded here shows on no line of one.') }}
        <a href="{{ route('admin.budget-line.index') }}" target="_blank" class="font-medium underline">{{ __('Load the standard sheet') }}</a>
    </div>
    @endcan
@endif

@once
@push('scripts')
<script>
(() => {
    const category = document.getElementById('category_id');
    if (!category) return;
    const heading = document.querySelector('[data-budget-heading]');
    const note = document.querySelector('[data-category-line]');
    const blank = category.options[0];
    const all = [...category.options].slice(1);

    const say = () => {
        const on = category.selectedOptions[0];
        note.textContent = !on || !on.value || !heading ? '' : (on.dataset.line ? category.dataset.posts + ' ' + on.dataset.line : category.dataset.nowhere);
    };
    const narrow = () => {
        const was = category.value;
        blank.textContent = heading.value ? category.dataset.choose : category.dataset.first;
        category.replaceChildren(blank, ...all.filter((o) => o.dataset.heading === heading.value));
        category.value = [...category.options].some((o) => o.value === was) ? was : '';
        say();
    };
    if (heading) {
        // Under a heading with one category there is nothing left to choose.
        heading.addEventListener('change', () => {
            narrow();
            if (!category.value && category.options.length === 2) { category.selectedIndex = 1; say(); }
        });
        narrow();
    }
    category.addEventListener('change', say);
})();
</script>
@endpush
@endonce
