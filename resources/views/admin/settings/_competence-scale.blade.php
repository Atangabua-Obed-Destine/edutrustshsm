{{-- The grades of the competency report card, and what stands for each level (App\Support\CompetenceScale). --}}
@php
    use App\Models\SchoolSetting;
    use App\Support\CompetenceScale;

    $cbaOutOf = SchoolSetting::outOf();
    $cbaTyped = is_array(old('cba')) ? array_values(array_filter(old('cba'), 'is_array')) : null;
    $cbaGrades = $cbaTyped ?? array_map(fn ($g) => ['from' => SchoolSetting::writeMark($g['from'] * (float) $cbaOutOf / 20)] + $g, CompetenceScale::grades());
    $cbaWords = ['en' => CompetenceScale::wording('en'), 'fr' => CompetenceScale::wording('fr')];
    $cbaLevels = array_map(fn ($said) => $said[1], $cbaWords[app()->getLocale() === 'fr' ? 'fr' : 'en']);
    $cbaErrors = collect($errors->getMessages())->filter(fn ($m, $field) => str_starts_with($field, 'cba') || str_starts_with($field, 'wording'))->flatten()->unique();
    $cbaBox = 'w-full px-2 py-1 border rounded border-gray-300 text-sm';
@endphp
@if(array_intersect(\App\Support\ReportPaper::levels(), \App\Services\CompetenceCard::LEVELS))
<div id="competence-scale" class="bg-white rounded-xl shadow-sm border border-gray-200">
    <form action="{{ route('admin.settings.competence-scale') }}" method="POST" class="p-6 space-y-4" id="competence-scale-form">
        @csrf
        @method('PUT')
        <div>
            <h3 class="text-sm font-semibold text-gray-600 uppercase tracking-wider mb-1">{{ __('Grades of the competency card (CBA / APC)') }}</h3>
            <p class="text-sm text-gray-500">{{ __('The letter each mark is given on the competency card, and how well the competencies are then acquired. The ordinary card keeps the grading scale at the foot of this page.') }}</p>
            <p class="mt-1 text-sm text-gray-500">{{ __('A card already given out shows the new letters if it is printed again. Change them between two terms, before the first card.') }}</p>
        </div>
        @if($cbaErrors->isNotEmpty())
        <div role="alert" class="text-sm text-red-600">@foreach($cbaErrors as $message)<p>{{ $message }}</p>@endforeach</div>
        @endif

        <div style="overflow-x:auto;">
            <table class="w-full text-sm" style="min-width:460px;">
                <thead>
                    <tr class="text-left text-xs text-gray-500 uppercase tracking-wider">
                        <th class="pb-3" style="width:90px;">{{ __('Letter') }}</th>
                        <th class="pb-3" style="width:150px;">{{ __('From (out of :max)', ['max' => $cbaOutOf]) }}</th>
                        <th class="pb-3">{{ __('How well the competencies are acquired') }}</th>
                        <th class="pb-3" style="width:40px;"></th>
                    </tr>
                </thead>
                <tbody data-cba-rows>
                    @foreach($cbaGrades as $i => $grade)
                    @include('admin.settings._competence-grade', ['i' => $i, 'grade' => $grade])
                    @endforeach
                </tbody>
            </table>
        </div>
        <template data-cba-new>@include('admin.settings._competence-grade', ['i' => '__N__', 'grade' => []])</template>
        <button type="button" data-cba-add class="text-sm text-blue-600 hover:text-blue-800 font-medium">{{ __('+ Add Grade') }}</button>

        <div>
            <h4 class="text-sm font-semibold text-gray-800">{{ __('The codes and their meaning') }}</h4>
            <p class="text-xs text-gray-500">{{ __('The code is printed beside each subject, and its meaning at the foot of the card. French classes have the French ones. A level that no grade leads to is not printed. Empty a box to have our words back.') }}</p>
        </div>
        <div style="overflow-x:auto;">
            <table class="w-full text-sm" style="min-width:640px;">
                <thead>
                    <tr class="text-left text-xs text-gray-500 uppercase tracking-wider">
                        <th class="pb-3" style="width:90px;">{{ __('Code') }}</th>
                        <th class="pb-3">{{ __('Meaning in English') }}</th>
                        <th class="pb-3" style="width:90px;">{{ __('Code') }}</th>
                        <th class="pb-3">{{ __('Meaning in French') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach(CompetenceScale::LEVELS as $level)
                    <tr class="border-t border-gray-100">
                        @foreach(['en' => __('English'), 'fr' => __('French')] as $language => $named)
                        <td class="py-2 pr-2"><input type="text" maxlength="8" name="wording[{{ $language }}][{{ $level }}][0]" value="{{ old("wording.$language.$level.0", $cbaWords[$language][$level][0]) }}" aria-label="{{ __('Code') }}, {{ $named }}: {{ $cbaLevels[$level] }}" class="{{ $cbaBox }}"></td>
                        <td class="py-2 pr-2"><input type="text" maxlength="60" name="wording[{{ $language }}][{{ $level }}][1]" value="{{ old("wording.$language.$level.1", $cbaWords[$language][$level][1]) }}" aria-label="{{ $named }}: {{ $cbaLevels[$level] }}" class="{{ $cbaBox }}"></td>
                        @endforeach
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </form>
    <div class="px-6 pb-6" style="display:flex; flex-wrap:wrap; justify-content:flex-end; align-items:center; gap:12px;">
        @if(CompetenceScale::isOwn())
        <form action="{{ route('admin.settings.competence-scale') }}" method="POST" data-ask="{{ __('Put the grades and codes of the competency card back as they were at the start? Yours are lost.') }}">
            @csrf
            @method('PUT')
            <input type="hidden" name="original" value="1">
            <button type="submit" class="px-4 py-2 rounded-lg text-sm text-gray-700" style="border:1px solid #d1d5db;">{{ __('As at the start') }}</button>
        </form>
        @endif
        <button type="submit" form="competence-scale-form" class="bg-[#1e293b] hover:bg-[#334155] text-white px-5 py-2 rounded-lg text-sm font-medium">{{ __('Save the grades of the competency card') }}</button>
    </div>
</div>
<script>
(function () {
    const box = document.getElementById('competence-scale');
    if (! box) return;
    const rows = box.querySelector('[data-cba-rows]'), blank = box.querySelector('[data-cba-new]');
    let next = {{ count($cbaGrades) }};
    box.querySelector('[data-cba-add]').addEventListener('click', function () {
        rows.insertAdjacentHTML('beforeend', blank.innerHTML.replaceAll('__N__', next++));
        rows.lastElementChild.querySelector('input').focus();
    });
    rows.addEventListener('click', function (e) {
        const drop = e.target.closest('[data-cba-drop]');
        if (drop) drop.closest('tr').remove();
    });
    if (box.querySelector('[role=alert]')) box.scrollIntoView();
})();
</script>
@endif
