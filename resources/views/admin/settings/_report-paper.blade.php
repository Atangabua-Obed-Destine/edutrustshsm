{{-- Which report card a class has (App\Services\CompetenceCard) and the colour of its paper (App\Support\ReportPaper). --}}
@php
    $papers = collect(\App\Support\ReportPaper::colours())->mapWithKeys(fn ($c) => [$c => \App\Support\ReportPaper::look($c) + ['label' => \App\Support\ReportPaper::label($c)]]);
    $paperLevels = \App\Support\ReportPaper::levels();
    $paperForms = \App\Models\Form::where('is_active', true)->whereIn('level', $paperLevels)->orderBy('display_order')->orderBy('name')->get()->groupBy('level');
    $designs = ['marks' => __('Marks card'), 'competence' => __('Competency card (CBA / APC)')];
    $ownDesign = (array) old('report_card_design_classes', $kv[\App\Services\CompetenceCard::CLASSES] ?? []);
    $ownPaper = (array) old('report_paper_classes', $kv['report_paper.classes'] ?? []);
@endphp
<form id="report-paper" action="{{ route('admin.settings.group.update', 'report-paper') }}" method="POST" class="bg-white rounded-xl shadow-sm border border-gray-200" data-papers="{{ $papers->toJson() }}">
    @csrf
    @method('PUT')
    <div class="p-6 space-y-4">
        <div>
            <h3 class="text-sm font-semibold text-gray-600 uppercase tracking-wider mb-1">{{ __('Report cards') }}</h3>
            <p class="text-sm text-gray-500">{{ __('Choose the card and the paper for each part of the school. A class may have its own.') }}</p>
            @if(array_intersect($paperLevels, \App\Services\CompetenceCard::LEVELS))
            <p class="mt-1 text-sm text-gray-500">{{ __('The competency card says what was assessed in each subject, with letters, discipline and the class profile. Teachers then write the competency on the marks sheet. Use it for all classes, for some, or not at all.') }}</p>
            @endif
            <p class="mt-1 text-sm text-gray-500">{{ __('The colour of the paper you print report cards on. The writing changes to read clearly on it. The colour is shown on the screen, never printed: it comes from the paper you put in the printer.') }}</p>
        </div>
        @foreach($paperLevels as $level)
        @php
            $chosen = old('report_paper_'.$level, $kv[\App\Support\ReportPaper::setting($level)] ?? null) ?: 'white';
            $forms = $paperForms->get($level, collect());
            $covers = \App\Models\Form::classesAt($level);
            $mayChoose = in_array($level, \App\Services\CompetenceCard::LEVELS, true);
            $design = old('report_card_design_'.$level, $kv[\App\Services\CompetenceCard::setting($level)] ?? null) ?: 'marks';
        @endphp
        <div class="border border-gray-200 rounded-xl p-4" data-paper-level>
            <div style="display:flex; flex-wrap:wrap; align-items:center; gap:12px;">
                <label for="report_paper_{{ $level }}" style="flex:1 1 200px;">
                    <span class="block text-sm font-semibold text-gray-800">{{ \App\Support\ReportPaper::levelLabel($level) }}</span>
                    <span class="block text-xs text-gray-500">{{ $covers }}</span>
                </label>
                @if($mayChoose)
                <select name="report_card_design_{{ $level }}" aria-label="{{ __('Report card') }} — {{ \App\Support\ReportPaper::levelLabel($level) }}" class="px-3 py-2 border rounded-lg border-gray-300 text-sm" style="width:230px;">
                    @foreach($designs as $value => $label)
                    <option value="{{ $value }}" @selected($design === $value)>{{ $label }}</option>
                    @endforeach
                </select>
                @endif
                <select id="report_paper_{{ $level }}" name="report_paper_{{ $level }}" data-paper class="px-3 py-2 border rounded-lg border-gray-300 text-sm" style="width:170px;">
                    @foreach($papers as $colour => $look)
                    <option value="{{ $colour }}" @selected($chosen === $colour)>{{ $look['label'] }}</option>
                    @endforeach
                </select>
                <span data-paper-sample aria-hidden="true" style="width:210px; padding:6px 10px; border:1px solid #9ca3af; font-size:11px; display:flex; justify-content:space-between; gap:8px;">
                    <span>{{ __('Mathematics') }}</span><b data-ink="pass">14.50</b><b data-ink="fail" style="text-decoration:underline;">7.25</b>
                </span>
            </div>
            @error('report_paper_'.$level) <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
            @if($forms->count() > 1)
            <details style="margin-top:10px;" @if($forms->contains(fn ($f) => ! empty($ownPaper[$f->id]) || ! empty($ownDesign[$f->id]))) open @endif>
                <summary class="text-sm text-gray-600" style="cursor:pointer;">{{ $mayChoose ? __('A class with its own card or colour') : __('A class with its own colour') }}</summary>
                <div style="display:grid; grid-template-columns:repeat(auto-fill, minmax({{ $mayChoose ? '400px' : '230px' }}, 1fr)); gap:10px; margin-top:10px;">
                    @foreach($forms as $form)
                    <div style="display:flex; align-items:center; gap:8px;">
                        <span data-paper-chip aria-hidden="true" style="width:18px; height:18px; flex-shrink:0; border:1px solid #9ca3af;"></span>
                        <label for="report_paper_class_{{ $form->id }}" class="text-sm text-gray-700" style="flex:1;">{{ $form->name }}</label>
                        @if($mayChoose)
                        <select name="report_card_design_classes[{{ $form->id }}]" aria-label="{{ __('Report card') }} — {{ $form->name }}" class="px-3 py-2 border rounded-lg border-gray-300 text-xs" style="width:170px;">
                            <option value="">{{ __('As above') }}</option>
                            @foreach($designs as $value => $label)
                            <option value="{{ $value }}" @selected(($ownDesign[$form->id] ?? '') === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                        @endif
                        <select id="report_paper_class_{{ $form->id }}" name="report_paper_classes[{{ $form->id }}]" data-paper-own class="px-3 py-2 border rounded-lg border-gray-300 text-xs" style="width:120px;">
                            <option value="">{{ __('As above') }}</option>
                            @foreach($papers as $colour => $look)
                            <option value="{{ $colour }}" @selected(($ownPaper[$form->id] ?? '') === $colour)>{{ $look['label'] }}</option>
                            @endforeach
                        </select>
                    </div>
                    @endforeach
                </div>
            </details>
            @endif
        </div>
        @endforeach
        <div class="border border-gray-200 rounded-xl p-4" style="display:flex; flex-wrap:wrap; align-items:center; gap:12px;">
            <div style="flex:1 1 280px;">
                <span class="block text-sm font-semibold text-gray-800">{{ __('What is on the card, and where') }}</span>
                <span class="block text-xs text-gray-500">{{ __('Move the parts, take some off, add others, and write the headings in your own words, for a part of the school or for one class. A sample beside it shows the card as you change it.') }}</span>
            </div>
            <a href="{{ route('admin.report-card-layout.edit') }}" class="px-4 py-2 rounded-lg text-sm text-gray-700" style="border:1px solid #d1d5db;">{{ __('Arrange the report card') }}</a>
            <a href="{{ route('admin.transcripts.index') }}" class="px-4 py-2 rounded-lg text-sm text-gray-700" style="border:1px solid #d1d5db;">{{ __('Transcripts') }}</a>
        </div>
        <p class="text-xs text-gray-500">{{ __('Paper of one colour differs from one packet to another. Print one card first and look at it before you print a whole class.') }}</p>
        <div class="flex justify-end">
            <button type="submit" class="bg-[#1e293b] hover:bg-[#334155] text-white px-5 py-2 rounded-lg text-sm font-medium">{{ __('Save report cards') }}</button>
        </div>
    </div>
</form>
<script>
(function () {
    const form = document.getElementById('report-paper');
    if (! form) return;
    const papers = JSON.parse(form.dataset.papers);
    function show() {
        form.querySelectorAll('[data-paper-level]').forEach(function (box) {
            const level = box.querySelector('[data-paper]').value, look = papers[level], sample = box.querySelector('[data-paper-sample]');
            sample.style.background = look.sheet;
            sample.style.color = look.ink;
            sample.querySelectorAll('[data-ink]').forEach(function (b) { b.style.color = look[b.dataset.ink]; });
            box.querySelectorAll('[data-paper-own]').forEach(function (own) {
                own.parentNode.querySelector('[data-paper-chip]').style.background = papers[own.value || level].sheet;
            });
        });
    }
    form.addEventListener('change', show);
    show();
})();
</script>
