@extends('layouts.admin')
@section('title', __('Performance'))
@section('breadcrumb', __('Academics > Analytics > Performance'))

@section('content')
<?php
    $tones = ['bad' => ['#e11d48', 'bg-rose-50', 'text-rose-700'], 'warn' => ['#d97706', 'bg-amber-50', 'text-amber-800'], 'good' => ['#059669', 'bg-emerald-50', 'text-emerald-700']];
    $fmt = fn ($v, $d = 2) => $v === null ? '—' : number_format((float) $v, $d);
    $rate = fn ($v) => $v === null ? '—' : $v.'%';
    $rateClass = fn ($v) => $v === null ? 'text-gray-400' : ($v >= 50 ? 'text-emerald-600' : 'text-rose-600');
    $signed = fn ($v) => $v === null ? '—' : ($v > 0 ? '+' : '').number_format((float) $v, 2);
    $query = array_filter(['term_id' => $of?->term->id, 'sequence_id' => $of?->sequence?->id, 'form_id' => $formId, 'class_section_id' => $classSectionId]);
    $statusWords = ['none' => __('Not started'), 'draft' => __('Draft'), 'submitted' => __('Submitted'), 'returned' => __('Returned'), 'approved' => __('Approved'), 'published' => __('Published')];
?>
<?php $startTab = in_array(request('tab'), ['findings', 'subjects', 'classes', 'teachers', 'students', 'follow'], true) ? request('tab') : 'findings'; ?>
<div class="space-y-5" x-data="{ tab: '{{ $startTab }}', list: 'help', fu: null,
        open(target, reason) { this.fu = Object.assign({ reason: reason }, target); } }">

    {{-- Filters --}}
    <form method="GET" class="bg-white rounded-xl shadow-sm border border-gray-200 p-4 flex flex-wrap gap-3 items-end">
        <div>
            <label class="block text-xs font-medium text-gray-600 mb-1">{{ __('Term') }}</label>
            <select name="term_id" style="appearance:auto;" class="text-sm border border-gray-300 rounded-lg px-3 py-2">
                @foreach($terms as $t)
                    <option value="{{ $t->id }}" @selected($of?->term->id === $t->id)>{{ $t->name }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label class="block text-xs font-medium text-gray-600 mb-1">{{ __('Sequence') }}</label>
            <select name="sequence_id" style="appearance:auto;" class="text-sm border border-gray-300 rounded-lg px-3 py-2">
                <option value="">{{ __('The whole term') }}</option>
                @foreach($sequences as $q)
                    <option value="{{ $q->id }}" @selected($of?->sequence?->id === $q->id)>{{ $q->name }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label class="block text-xs font-medium text-gray-600 mb-1">{{ __('Class') }}</label>
            <select name="form_id" style="appearance:auto;" class="text-sm border border-gray-300 rounded-lg px-3 py-2">
                <option value="">{{ __('All forms') }}</option>
                @foreach($forms as $f)
                    <option value="{{ $f->id }}" @selected($formId === $f->id)>{{ $f->name }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label class="block text-xs font-medium text-gray-600 mb-1">{{ __('Class Section') }}</label>
            <select name="class_section_id" style="appearance:auto;" class="text-sm border border-gray-300 rounded-lg px-3 py-2">
                <option value="">{{ __('All classes') }}</option>
                @foreach($sections as $s)
                    <option value="{{ $s->id }}" @selected($classSectionId === $s->id)>{{ $s->name }}</option>
                @endforeach
            </select>
        </div>
        <button type="submit" class="bg-[#1e293b] hover:bg-[#334155] text-white px-4 py-2 rounded-lg text-sm font-medium">{{ __('Show') }}</button>
        <div class="ml-auto flex flex-wrap gap-3 items-center">
            <a href="{{ route('admin.analytics.index', array_filter(['term_id' => $of?->term->id, 'form_id' => $formId, 'class_section_id' => $classSectionId])) }}" class="text-sm text-teal-600 hover:underline">{{ __('Academic Analytics') }}</a>
            @if($of)
                @can('academic-analytics.export')
                    <a href="{{ route('admin.analytics.performance.pdf', $query) }}" class="text-sm text-teal-600 hover:underline">{{ __('PDF') }}</a>
                    <a href="{{ route('admin.analytics.performance.csv', $query + ['part' => 'students']) }}" class="text-sm text-teal-600 hover:underline">{{ __('Students (CSV)') }}</a>
                    <a href="{{ route('admin.analytics.performance.csv', $query + ['part' => 'subjects']) }}" class="text-sm text-teal-600 hover:underline">{{ __('Subjects (CSV)') }}</a>
                    <a href="{{ route('admin.analytics.performance.csv', $query + ['part' => 'findings']) }}" class="text-sm text-teal-600 hover:underline">{{ __('Findings (CSV)') }}</a>
                @endcan
            @endif
        </div>
    </form>

    @if($errors->has('follow_up'))
        <div class="bg-rose-50 border border-rose-200 rounded-xl px-4 py-3 text-sm text-rose-700">{{ $errors->first('follow_up') }}</div>
    @endif

    @if(! $of)
        <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-10 text-center">
            <p class="text-sm text-gray-500">{{ __('No terms have been set up, so there is nothing to analyse yet.') }}</p>
        </div>
    @else
        <?php $h = $of->headline(); ?>
        <p class="text-xs text-gray-500">
            {{ $of->scopeLine() }} ·
            {{ __('Read from the marks at every stage, published or not, so what is wrong can be put right before the report cards. Pass mark :mark.', ['mark' => $fmt($of->passMark, 1)]) }}
            @if($of->mine) {{ __('You see the subjects you teach.') }} @endif
        </p>
        @if($of->nurserySections()->isNotEmpty())
            <div class="bg-sky-50 rounded-xl px-4 py-3 text-sm text-sky-700">
                {{ __('Nursery classes are rated by competence, not marked, so they are not in these figures: :classes.', ['classes' => $of->nurserySections()->pluck('name')->implode(', ')]) }}
            </div>
        @endif

        {{-- Headline --}}
        <div class="grid grid-cols-2 lg:grid-cols-6 gap-4">
            <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-4">
                <p class="text-xs text-gray-500">{{ __('Students') }}</p>
                <p class="text-2xl font-bold text-gray-800 mt-1">{{ $h['students'] }}<span class="text-sm text-gray-400"> / {{ $h['enrolled'] }}</span></p>
            </div>
            <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-4">
                <p class="text-xs text-gray-500">{{ __('Average') }}</p>
                <p class="text-2xl font-bold text-gray-800 mt-1">{{ $fmt($h['avg']) }}</p>
            </div>
            <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-4">
                <p class="text-xs text-gray-500">{{ __('Pass rate') }}</p>
                <p class="text-2xl font-bold mt-1 {{ $rateClass($h['rate']) }}">{{ $rate($h['rate']) }}</p>
            </div>
            <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-4">
                <p class="text-xs text-gray-500">{{ __('Marks entered') }}</p>
                <p class="text-2xl font-bold text-gray-800 mt-1">{{ $h['marks'] }}<span class="text-sm text-gray-400"> / {{ $h['expected'] }}</span></p>
            </div>
            <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-4">
                <p class="text-xs text-gray-500">{{ __('Boys') }} · {{ __('Girls') }}</p>
                <p class="text-lg font-bold text-gray-800 mt-1">{{ $fmt($h['m']['avg']) }} · {{ $fmt($h['f']['avg']) }}</p>
                <p class="text-[0.65rem] text-gray-400">{{ __('pass :m and :f', ['m' => $rate($h['m']['rate']), 'f' => $rate($h['f']['rate'])]) }}</p>
            </div>
            <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-4">
                <p class="text-xs text-gray-500">{{ __('To look at') }}</p>
                <p class="text-2xl font-bold mt-1"><span class="text-rose-600">{{ \App\Services\Academic\PerformanceFindings::count($findings, 'bad') }}</span> · <span class="text-amber-700">{{ \App\Services\Academic\PerformanceFindings::count($findings, 'warn') }}</span></p>
            </div>
        </div>

        {{-- Tabs --}}
        <div class="flex flex-wrap gap-1 border-b border-gray-200">
            @foreach(['findings' => __('Findings'), 'subjects' => __('Subjects'), 'classes' => __('Classes'), 'teachers' => __('Teachers'), 'students' => __('Students'), 'follow' => __('Follow-ups')] as $key => $label)
                <button type="button" @click="tab = '{{ $key }}'" class="px-4 py-2 text-sm font-medium"
                        :style="tab === '{{ $key }}' ? 'border-bottom:2px solid #0d9488;color:#0f766e' : 'border-bottom:2px solid transparent;color:#6b7280'">
                    {{ $label }}@if($key === 'follow' && count($inHand)) ({{ count($inHand) }})@endif
                </button>
            @endforeach
        </div>

        {{-- Findings --}}
        <div x-show="tab === 'findings'" class="space-y-4">
            @if($findings->isEmpty())
                <div class="bg-emerald-50 border border-emerald-200 rounded-xl p-6 text-sm text-emerald-700">{{ __('Nothing stands out in these marks.') }}</div>
            @endif
            @foreach(\App\Services\Academic\PerformanceFindings::GROUPS as $group => $groupTitle)
                <?php $inGroup = $findings->where('group', $group); ?>
                @if($inGroup->isNotEmpty())
                    <h3 class="text-sm font-semibold text-gray-700 uppercase tracking-wide">{{ __($groupTitle) }}</h3>
                    @foreach($inGroup as $finding)
                        <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-4" style="border-left:4px solid {{ $tones[$finding['tone']][0] }}">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <h4 class="text-sm font-semibold text-gray-800">{{ $finding['title'] }} <span class="text-gray-400">({{ $finding['lines']->count() }})</span></h4>
                            </div>
                            <p class="text-xs text-gray-500 mt-1">{{ $finding['about'] }}</p>
                            <ul class="mt-2 divide-y divide-gray-100">
                                @foreach($finding['lines'] as $line)
                                    <li class="py-1.5 flex flex-wrap items-center justify-between gap-2 text-sm">
                                        <span class="min-w-0">
                                            @if($line['link'])<a href="{{ $line['link'] }}" class="text-gray-800 hover:underline">{{ $line['text'] }}</a>@else{{ $line['text'] }}@endif
                                        </span>
                                        <span class="flex items-center gap-2">
                                            @if(isset($inHand[\App\Services\Academic\FollowUps::key($line['target'])]))
                                                <span class="rounded-full bg-emerald-100 text-emerald-800 px-2 py-0.5 text-[11px]">{{ __('Followed up') }}</span>
                                            @endif
                                            @if($mayFollow)
                                                <button type="button" class="text-xs text-teal-600 hover:underline" @click="open(@js($line['target']), @js($line['text']))">{{ __('Follow up') }}</button>
                                            @endif
                                        </span>
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endforeach
                @endif
            @endforeach
        </div>

        {{-- Subjects --}}
        <div x-show="tab === 'subjects'" class="space-y-4" style="display:none">
            <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-5">
                <h4 class="text-sm font-semibold text-gray-700 mb-1">{{ __('Each subject over the classes shown') }}</h4>
                <p class="text-xs text-gray-500 mb-3">{{ __('Weakest first. "Against" is how far the subject sits from what the same students get in their other subjects.') }}</p>
                <canvas id="subjectChart" height="90"></canvas>
                <div class="overflow-x-auto mt-3">
                    <table class="w-full text-sm">
                        <thead><tr class="text-left text-xs text-gray-500 border-b border-gray-200">
                            <th class="py-2 pr-3">{{ __('Subject') }}</th><th class="py-2 px-3 text-right">{{ __('Classes') }}</th><th class="py-2 px-3 text-right">{{ __('Marks') }}</th>
                            <th class="py-2 px-3 text-right">{{ __('Average') }}</th><th class="py-2 px-3 text-right">{{ __('Pass rate') }}</th><th class="py-2 pl-3 text-right">{{ __('Against') }}</th>
                        </tr></thead>
                        <tbody>
                            @foreach($of->subjectTotals() as $s)
                                <tr class="border-b border-gray-50">
                                    <td class="py-2 pr-3 font-medium text-gray-800">{{ $s->subject_name }}</td>
                                    <td class="py-2 px-3 text-right text-gray-500">{{ $s->classes }}</td>
                                    <td class="py-2 px-3 text-right text-gray-500">{{ $s->n }} / {{ $s->expected }}</td>
                                    <td class="py-2 px-3 text-right">{{ $fmt($s->avg) }}</td>
                                    <td class="py-2 px-3 text-right {{ $rateClass($s->rate) }}">{{ $rate($s->rate) }}</td>
                                    <td class="py-2 pl-3 text-right {{ ($s->against ?? 0) < 0 ? 'text-rose-600' : 'text-emerald-600' }}">{{ $signed($s->against) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-5">
                <h4 class="text-sm font-semibold text-gray-700 mb-3">{{ __('Each subject in each class') }}</h4>
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead><tr class="text-left text-xs text-gray-500 border-b border-gray-200">
                            <th class="py-2 pr-3">{{ __('Class') }}</th><th class="py-2 px-3">{{ __('Subject') }}</th><th class="py-2 px-3">{{ __('Teacher') }}</th>
                            <th class="py-2 px-3 text-right">{{ __('Marks') }}</th><th class="py-2 px-3 text-right">{{ __('Average') }}</th><th class="py-2 px-3 text-right">{{ __('Pass rate') }}</th>
                            <th class="py-2 px-3 text-right">{{ __('Against') }}</th><th class="py-2 px-3 text-right">{{ __('Boys') }}</th><th class="py-2 px-3 text-right">{{ __('Girls') }}</th>
                            @if(! $of->sequence)
                                @foreach($of->termSequences() as $q)<th class="py-2 px-3 text-right">{{ $q->name }}</th>@endforeach
                            @endif
                            <th class="py-2 pl-3">{{ __('Sheet') }}</th>
                        </tr></thead>
                        <tbody>
                            @foreach($of->subjects() as $c)
                                <tr class="border-b border-gray-50">
                                    <td class="py-2 pr-3 text-gray-600 whitespace-nowrap">{{ $c->section_name }}</td>
                                    <td class="py-2 px-3 font-medium text-gray-800">{{ $c->subject_name }}</td>
                                    <td class="py-2 px-3 text-gray-600">{{ $c->teacher['name'] ?? '—' }}</td>
                                    <td class="py-2 px-3 text-right text-gray-500 whitespace-nowrap">{{ $c->n }} / {{ $c->expected }}</td>
                                    <td class="py-2 px-3 text-right">{{ $fmt($c->avg) }}</td>
                                    <td class="py-2 px-3 text-right {{ $rateClass($c->rate) }}">{{ $rate($c->rate) }}</td>
                                    <td class="py-2 px-3 text-right {{ ($c->against ?? 0) < 0 ? 'text-rose-600' : 'text-emerald-600' }}">{{ $signed($c->against) }}</td>
                                    <td class="py-2 px-3 text-right text-gray-500">{{ $fmt($c->m['avg']) }}</td>
                                    <td class="py-2 px-3 text-right text-gray-500">{{ $fmt($c->f['avg']) }}</td>
                                    @if(! $of->sequence)
                                        @foreach($of->termSequences() as $q)<td class="py-2 px-3 text-right text-gray-500">{{ $fmt($c->sequence_avgs[$q->id] ?? null) }}</td>@endforeach
                                    @endif
                                    <td class="py-2 pl-3 text-xs text-gray-500 whitespace-nowrap">{{ collect($c->statuses)->map(fn ($s) => $statusWords[$s] ?? $s)->unique()->implode(', ') }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        {{-- Classes --}}
        <div x-show="tab === 'classes'" class="space-y-4" style="display:none">
            <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-5">
                <h4 class="text-sm font-semibold text-gray-700 mb-3">{{ __('Each class, best average first') }}</h4>
                <canvas id="classChart" height="80"></canvas>
                <div class="overflow-x-auto mt-3">
                    <table class="w-full text-sm">
                        <thead><tr class="text-left text-xs text-gray-500 border-b border-gray-200">
                            <th class="py-2 pr-3">{{ __('Class') }}</th><th class="py-2 px-3 text-right">{{ __('Students') }}</th><th class="py-2 px-3 text-right">{{ __('Average') }}</th>
                            <th class="py-2 px-3 text-right">{{ __('Pass rate') }}</th><th class="py-2 px-3 text-right">{{ __('Highest') }}</th><th class="py-2 px-3 text-right">{{ __('Lowest') }}</th>
                            <th class="py-2 px-3 text-right">{{ __('Boys') }}</th><th class="py-2 px-3 text-right">{{ __('Girls') }}</th><th class="py-2 pl-3">{{ __('Best') }}</th>
                        </tr></thead>
                        <tbody>
                            @foreach($of->classes() as $c)
                                <tr class="border-b border-gray-50">
                                    <td class="py-2 pr-3 font-medium"><a class="text-gray-800 hover:underline" href="{{ route('admin.analytics.performance', ['term_id' => $of->term->id, 'sequence_id' => $of->sequence?->id, 'class_section_id' => $c->id]) }}">{{ $c->name }}</a></td>
                                    <td class="py-2 px-3 text-right text-gray-500">{{ $c->students }}</td>
                                    <td class="py-2 px-3 text-right">{{ $fmt($c->avg) }}</td>
                                    <td class="py-2 px-3 text-right {{ $rateClass($c->rate) }}">{{ $rate($c->rate) }}</td>
                                    <td class="py-2 px-3 text-right text-gray-500">{{ $fmt($c->high) }}</td>
                                    <td class="py-2 px-3 text-right text-gray-500">{{ $fmt($c->low) }}</td>
                                    <td class="py-2 px-3 text-right text-gray-500">{{ $fmt($c->m['avg']) }} <span class="text-[11px]">({{ $rate($c->m['rate']) }})</span></td>
                                    <td class="py-2 px-3 text-right text-gray-500">{{ $fmt($c->f['avg']) }} <span class="text-[11px]">({{ $rate($c->f['rate']) }})</span></td>
                                    <td class="py-2 pl-3 text-gray-600">{{ $c->best }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        {{-- Teachers --}}
        <div x-show="tab === 'teachers'" class="space-y-4" style="display:none">
            <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-5">
                <h4 class="text-sm font-semibold text-gray-700 mb-1">{{ __('Each teacher') }}</h4>
                <p class="text-xs text-gray-500 mb-3">{{ __('From Who Teaches What. A low average is not a judgement: read it with "Against", which compares the same students\' other subjects.') }}</p>
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead><tr class="text-left text-xs text-gray-500 border-b border-gray-200">
                            <th class="py-2 pr-3">{{ __('Teacher') }}</th><th class="py-2 px-3 text-right">{{ __('Marks') }}</th><th class="py-2 px-3 text-right">{{ __('Average') }}</th>
                            <th class="py-2 px-3 text-right">{{ __('Pass rate') }}</th><th class="py-2 px-3 text-right">{{ __('Against') }}</th><th class="py-2 pl-3">{{ __('Still to come') }}</th>
                        </tr></thead>
                        <tbody>
                            @forelse($of->teachers() as $t)
                                <tr class="border-b border-gray-50">
                                    <td class="py-2 pr-3"><div class="font-medium text-gray-800">{{ $t->name }}</div><div class="text-xs text-gray-400">{{ implode(', ', $t->taught) }}</div></td>
                                    <td class="py-2 px-3 text-right text-gray-500">{{ $t->n }}</td>
                                    <td class="py-2 px-3 text-right">{{ $fmt($t->avg) }}</td>
                                    <td class="py-2 px-3 text-right {{ $rateClass($t->rate) }}">{{ $rate($t->rate) }}</td>
                                    <td class="py-2 px-3 text-right {{ ($t->against ?? 0) < 0 ? 'text-rose-600' : 'text-emerald-600' }}">{{ $signed($t->against) }}</td>
                                    <td class="py-2 pl-3 text-xs text-amber-700">{{ $t->waiting->map(fn ($c) => $c->subject_name.' ('.$c->section_name.')')->implode(', ') }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="6" class="py-4 text-sm text-gray-500">{{ __('Nobody is assigned to these subjects in Who Teaches What.') }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        {{-- Students --}}
        <div x-show="tab === 'students'" class="space-y-3" style="display:none">
            <div class="flex flex-wrap gap-2">
                @foreach($lists as $key => [$label, $rows])
                    <button type="button" @click="list = '{{ $key }}'" class="rounded-full px-3 py-1 text-xs border border-gray-200"
                            :style="list === '{{ $key }}' ? 'background:#1e293b;color:#fff' : ''">{{ $label }} ({{ $rows->count() }})</button>
                @endforeach
            </div>
            @foreach($lists as $key => [$label, $rows])
                <div x-show="list === '{{ $key }}'" class="bg-white rounded-xl shadow-sm border border-gray-200 p-5" @if($key !== 'help') style="display:none" @endif>
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead><tr class="text-left text-xs text-gray-500 border-b border-gray-200">
                                <th class="py-2 pr-3">{{ __('Student') }}</th><th class="py-2 px-3">{{ __('Class') }}</th><th class="py-2 px-3 text-right">{{ __('Rank') }}</th>
                                <th class="py-2 px-3 text-right">{{ __('Average') }}</th><th class="py-2 px-3 text-right">{{ __('Failed') }}</th>
                                <th class="py-2 px-3 text-right">{{ $of->beforeLabel() ?? __('Before') }}</th><th class="py-2 px-3 text-right">{{ __('Change') }}</th>
                                <th class="py-2 pl-3">{{ $key === 'help' ? __('Why') : __('Subjects failed') }}</th>
                            </tr></thead>
                            <tbody>
                                @forelse($rows as $s)
                                    <tr class="border-b border-gray-50">
                                        <td class="py-2 pr-3"><a href="{{ route('admin.students.show', $s->id) }}" class="font-medium text-gray-800 hover:underline">{{ $s->name }}</a><div class="text-xs text-gray-400">{{ $s->matricule }}</div></td>
                                        <td class="py-2 px-3 text-gray-600 whitespace-nowrap">{{ $s->section_name }}</td>
                                        <td class="py-2 px-3 text-right text-gray-500">{{ $s->rank ? $s->rank.' / '.$s->of : '—' }}</td>
                                        <td class="py-2 px-3 text-right {{ $s->avg !== null && $s->avg < $of->passMark ? 'text-rose-600' : '' }}">{{ $fmt($s->avg) }}</td>
                                        <td class="py-2 px-3 text-right text-gray-500">{{ $s->failed }} / {{ $s->in }}</td>
                                        <td class="py-2 px-3 text-right text-gray-500">{{ $fmt($s->before) }}</td>
                                        <td class="py-2 px-3 text-right {{ ($s->change ?? 0) < 0 ? 'text-rose-600' : 'text-emerald-600' }}">{{ $signed($s->change) }}</td>
                                        <td class="py-2 pl-3 text-xs text-gray-600">
                                            {{ $key === 'help' ? implode(', ', $s->reasons) : implode(', ', $s->failed_names) }}
                                            @if($mayFollow)
                                                <button type="button" class="ml-2 text-teal-600 hover:underline" @click="open(@js(['about' => 'student', 'student_id' => $s->id, 'class_section_id' => $s->section, 'kind' => $key]), @js($s->name.', '.$s->section_name))">{{ __('Follow up') }}</button>
                                            @endif
                                        </td>
                                    </tr>
                                @empty
                                    <tr><td colspan="8" class="py-4 text-sm text-gray-500">{{ __('Nobody in this list.') }}</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            @endforeach
        </div>

        {{-- Follow-ups --}}
        <div x-show="tab === 'follow'" class="space-y-3" style="display:none">
            <div class="flex flex-wrap gap-3 text-sm">
                @foreach(['open' => __('Open'), 'closed' => __('Closed'), 'all' => __('All')] as $key => $label)
                    <a href="{{ route('admin.analytics.performance', $query + ['show' => $key, 'tab' => 'follow']) }}" class="{{ $show === $key ? 'font-semibold text-gray-800' : 'text-teal-600 hover:underline' }}">{{ $label }}</a>
                @endforeach
            </div>
            <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-5">
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead><tr class="text-left text-xs text-gray-500 border-b border-gray-200">
                            <th class="py-2 pr-3">{{ __('About') }}</th><th class="py-2 px-3">{{ __('Action') }}</th><th class="py-2 px-3">{{ __('Who') }}</th>
                            <th class="py-2 px-3">{{ __('By') }}</th><th class="py-2 px-3">{{ __('Status') }}</th><th class="py-2 pl-3"></th>
                        </tr></thead>
                        <tbody>
                            @forelse($followUps as $f)
                                <tr class="border-b border-gray-50 align-top">
                                    <td class="py-2 pr-3">
                                        <div class="font-medium text-gray-800">{{ $f->aboutLabel() }}</div>
                                        <div class="text-xs text-gray-500">{{ $f->reason }}</div>
                                        @if($f->note)<div class="text-xs text-gray-600 italic">{{ $f->note }}</div>@endif
                                    </td>
                                    <td class="py-2 px-3 text-gray-700">{{ $f->actionLabel() }}</td>
                                    <td class="py-2 px-3 text-gray-600">{{ $f->assignee?->full_name ?? '—' }}<div class="text-[11px] text-gray-400">{{ __('from :name', ['name' => $f->creator?->full_name ?? '—']) }}</div></td>
                                    <td class="py-2 px-3 whitespace-nowrap {{ $f->isLate() ? 'text-rose-600' : 'text-gray-600' }}">{{ $f->due_on?->format('d/m/Y') ?? '—' }}</td>
                                    <td class="py-2 px-3">
                                        @if($f->status === 'open')
                                            <span class="rounded-full bg-amber-100 text-amber-800 px-2 py-0.5 text-[11px]">{{ $f->isLate() ? __('Late') : __('Open') }}</span>
                                        @else
                                            <span class="rounded-full {{ $f->status === 'done' ? 'bg-emerald-100 text-emerald-800' : 'bg-gray-100 text-gray-600' }} px-2 py-0.5 text-[11px]">{{ $f->status === 'done' ? __('Done') : __('Dropped') }}</span>
                                            <div class="text-xs text-gray-600 mt-1">{{ $f->outcome }}</div>
                                        @endif
                                    </td>
                                    <td class="py-2 pl-3">
                                        @if($f->status === 'open' && \App\Services\Academic\FollowUps::mayClose($f, auth()->user()))
                                            <form method="POST" action="{{ route('admin.analytics.performance.follow-ups.close', $f) }}" class="flex flex-wrap gap-1 items-end">
                                                @csrf
                                                <input type="text" name="outcome" required maxlength="2000" placeholder="{{ __('What came of it') }}" class="text-xs border border-gray-300 rounded-lg px-2 py-1 w-40">
                                                <button name="done" value="1" class="text-xs bg-teal-600 hover:bg-teal-700 text-white rounded-lg px-2 py-1">{{ __('Done') }}</button>
                                                <button name="done" value="0" class="text-xs border border-gray-300 rounded-lg px-2 py-1 text-gray-600">{{ __('Drop') }}</button>
                                            </form>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="6" class="py-4 text-sm text-gray-500">{{ __('No follow-up here yet. Use "Follow up" on a finding or a student.') }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        {{-- Recording a follow-up --}}
        @if($mayFollow)
            <div x-show="fu" style="display:none" class="fixed inset-0 z-50 bg-black/40 flex items-center justify-center p-4" @keydown.escape.window="fu = null">
                <form method="POST" action="{{ route('admin.analytics.performance.follow-ups.store') }}" class="bg-white rounded-xl shadow-sm p-5 w-full max-w-lg space-y-3" @click.outside="fu = null">
                    @csrf
                    @foreach(['term_id' => $of->term->id, 'sequence_id' => $of->sequence?->id, 'form_id' => $formId] as $k => $v)
                        @if($v)<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endif
                    @endforeach
                    <template x-if="fu">
                        <div>
                            <input type="hidden" name="about" :value="fu.about">
                            <input type="hidden" name="kind" :value="fu.kind || ''">
                            <input type="hidden" name="student_id" :value="fu.student_id || ''">
                            <input type="hidden" name="class_section_id" :value="fu.class_section_id || ''">
                            <input type="hidden" name="subject_id" :value="fu.subject_id || ''">
                            <input type="hidden" name="target_sequence_id" :value="fu.sequence_id || ''">
                            <input type="hidden" name="reason" :value="fu.reason">
                            <h4 class="text-sm font-semibold text-gray-800">{{ __('Follow up') }}</h4>
                            <p class="text-xs text-gray-500 mt-1" x-text="fu.reason"></p>
                        </div>
                    </template>
                    <div>
                        <label class="block text-xs font-medium text-gray-600 mb-1">{{ __('What will be done') }}</label>
                        <select name="action" required style="appearance:auto;" class="w-full text-sm border border-gray-300 rounded-lg px-3 py-2">
                            @foreach(\App\Models\PerformanceFollowUp::ACTIONS as $key => $label)
                                <option value="{{ $key }}" @if($key === 'send_back') x-bind:disabled="!fu || fu.about !== 'sheet'" @endif>{{ __($label) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="block text-xs font-medium text-gray-600 mb-1">{{ __('Who does it') }}</label>
                            <select name="assigned_to" style="appearance:auto;" class="w-full text-sm border border-gray-300 rounded-lg px-3 py-2">
                                <option value="">{{ __('Me') }}</option>
                                @foreach($staff as $u)
                                    <option value="{{ $u->id }}">{{ $u->full_name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-gray-600 mb-1">{{ __('By when') }}</label>
                            <input type="date" name="due_on" class="w-full text-sm border border-gray-300 rounded-lg px-3 py-2">
                        </div>
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-600 mb-1">{{ __('Note (for marks sent back, what the teacher must correct)') }}</label>
                        <textarea name="note" rows="3" maxlength="2000" class="w-full text-sm border border-gray-300 rounded-lg px-3 py-2"></textarea>
                    </div>
                    <div class="flex justify-between gap-2">
                        <button type="button" @click="fu = null" class="text-sm text-gray-600 px-3 py-2">{{ __('Cancel') }}</button>
                        <button type="submit" class="bg-teal-600 hover:bg-teal-700 text-white px-4 py-2 rounded-lg text-sm font-medium">{{ __('Record') }}</button>
                    </div>
                </form>
            </div>
        @endif
    @endif
</div>
@endsection

@if($of && $of->students()->isNotEmpty())
@push('scripts')
<?php
    $subjectBars = $of->subjectTotals()->map(fn ($s) => ['label' => $s->subject_name, 'avg' => $s->avg])->values();
    $classBars = $of->classes()->map(fn ($c) => ['label' => $c->name, 'avg' => $c->avg, 'm' => $c->m['avg'], 'f' => $c->f['avg']])->values();
?>
{{-- Served from the app: a school server may have no internet. --}}
<script src="{{ asset('vendor/chartjs/chart.umd.min.js') }}"></script>
<script>
(function () {
    const subjects = @json($subjectBars);
    const classes = @json($classBars);
    const pass = {{ (float) $of->passMark }};
    const max = {{ (float) $of->max }};
    function bars(id, rows, sets) {
        const el = document.getElementById(id);
        if (!el || !rows.length || typeof Chart === 'undefined') return;
        new Chart(el, {
            type: 'bar',
            data: { labels: rows.map(r => r.label), datasets: sets },
            options: { plugins: { legend: { display: sets.length > 1 } }, scales: { y: { beginAtZero: true, suggestedMax: max } } },
        });
    }
    bars('subjectChart', subjects, [{ data: subjects.map(s => s.avg), backgroundColor: subjects.map(s => s.avg !== null && s.avg < pass ? '#f43f5e' : '#14b8a6') }]);
    bars('classChart', classes, [
        { label: @json(__('Average')), data: classes.map(c => c.avg), backgroundColor: '#6366f1' },
        { label: @json(__('Boys')), data: classes.map(c => c.m), backgroundColor: '#38bdf8' },
        { label: @json(__('Girls')), data: classes.map(c => c.f), backgroundColor: '#f472b6' },
    ]);
})();
</script>
@endpush
@endif
