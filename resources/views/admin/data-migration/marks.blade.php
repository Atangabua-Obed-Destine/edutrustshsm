@extends('layouts.admin')
@section('title', __('Marks of earlier terms'))
@section('breadcrumb', __('Academic > Data Migration > Marks of earlier terms'))

@section('content')
<?php $input = 'text-xs w-44 file:mr-3 file:py-1 file:px-3 file:rounded file:border-0 file:bg-slate-100 file:text-slate-700'; ?>
<div class="max-w-5xl mx-auto space-y-6">
    <div>
        <a href="{{ route('admin.data-migration.index') }}" class="text-sm text-teal-700 hover:underline">← {{ __('Data Migration') }}</a>
        <h2 class="text-lg font-semibold text-gray-800 mt-1">{{ __('Marks of earlier terms') }}</h2>
        <p class="text-sm text-gray-500 mt-1">{{ __('The terms of this year that ended before the school joined. Each class\'s marks come in sequence by sequence, from the template printed here with the class\'s pupils and subjects. Imported sheets go for approval like a teacher\'s; once every sheet of a term is approved, work out its results.') }}</p>
    </div>

    @include('admin.data-migration._errors')

    @if($earlier->isEmpty())
        <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6 text-sm text-gray-600">{{ __('The school joins in the first term: there is no earlier term to bring in. The teachers enter this term\'s marks as usual.') }}</div>
    @else
    <div id="places" class="bg-white rounded-xl shadow-sm border border-gray-200 p-6 space-y-3">
        <h3 class="font-semibold text-gray-800">{{ __('First: pupils who changed class or have left this year') }}</h3>
        <ul class="list-disc list-inside text-sm text-gray-600 space-y-1">
            <li>{{ __('Today\'s pupils are taken to have been in the same class all year. List only the exceptions.') }}</li>
            <li>{{ __('A pupil who changed class: the matricule, the class they were in, and the terms (for example "1" or "1 2").') }}</li>
            <li>{{ __('A pupil who has left: also the name, sex, date of birth, the day they left and how (withdrawn, transferred or expelled). They are registered as gone and appear on the old mark sheets only.') }}</li>
            <li>{{ __('A pupil who joined during the year needs nothing here: leave their marks empty in the terms before they came.') }}</li>
        </ul>
        <div class="flex flex-wrap items-center gap-3">
            <a href="{{ route('admin.data-migration.places.template') }}" class="px-3 py-1.5 rounded-lg border border-gray-300 text-sm text-gray-700 hover:bg-gray-50">{{ __('Template') }}</a>
            @can('data-migration.import')
            <form method="POST" action="{{ route('admin.data-migration.places.upload') }}" enctype="multipart/form-data" class="flex items-center gap-2">
                @csrf
                <input type="file" name="csv_file" accept=".csv,.txt,.xlsx" required class="{{ $input }}">
                <button class="px-3 py-1.5 rounded-lg bg-teal-600 text-white text-sm hover:bg-teal-700">{{ __('Import') }}</button>
            </form>
            @endcan
        </div>
    </div>

    @foreach($earlier as $term)
    <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6 space-y-3" data-term="{{ $term->id }}">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h3 class="font-semibold text-gray-800">{{ $term->name }}</h3>
            <div class="flex gap-2">
                <a href="{{ route('admin.exam-publishing.index') }}" class="px-3 py-1.5 rounded-lg border border-gray-300 text-sm text-gray-700 hover:bg-gray-50">{{ __('Check and approve the sheets') }}</a>
                @can('data-migration.import')
                <form method="POST" action="{{ route('admin.data-migration.results', $term) }}">
                    @csrf
                    <button class="px-3 py-1.5 rounded-lg bg-teal-600 text-white text-sm hover:bg-teal-700">{{ __('Work out the results of :term', ['term' => $term->name]) }}</button>
                </form>
                @endcan
            </div>
        </div>
        <table class="w-full text-sm">
            <thead><tr class="text-left text-xs text-gray-500 uppercase">
                <th class="py-1">{{ __('Class') }}</th><th class="py-1 text-right">{{ __('Pupils') }}</th><th class="py-1 text-right">{{ __('Sheets in') }}</th><th class="py-1 text-right">{{ __('Approved') }}</th><th class="py-1 text-right">{{ __('Results') }}</th><th class="py-1 pl-6">{{ __('Files') }}</th>
            </tr></thead>
            <tbody class="divide-y divide-gray-100">
            @foreach($classes as $class)
                <?php $w = $work->get($term->id.'-'.$class->id); $seqs = $sequences[$class->id][$term->id] ?? collect(); $nursery = $w['nursery'] ?? \App\Services\NurseryAssessmentService::isNursery($class->form); ?>
                <tr class="align-top">
                    <td class="py-2 font-medium text-gray-700">{{ $class->name }}</td>
                    <td class="py-2 text-right tabular-nums">{{ $w['pupils'] ?? 0 }}</td>
                    <td class="py-2 text-right tabular-nums">{{ $w ? $w['here'].' / '.$w['expected'] : '—' }}</td>
                    <td class="py-2 text-right tabular-nums">{{ $w['approved'] ?? 0 }}</td>
                    <td class="py-2 text-right tabular-nums">{{ $w['results'] ?? 0 }}</td>
                    <td class="py-2 pl-6 space-y-1">
                        @if($w && ! $nursery && $w['expected'] === 0 && $seqs->isNotEmpty())
                            <p class="text-xs text-red-600">{{ __('This class has no subjects yet: give its form its subjects first.') }}</p>
                        @endif
                        @if($nursery)
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="text-xs text-gray-500 w-24">{{ __('Ratings') }}</span>
                                <a href="{{ route('admin.data-migration.ratings.template', [$class, $term]) }}" class="text-xs text-teal-700 hover:underline">{{ __('Template') }}</a>
                                @can('data-migration.import')
                                <form method="POST" action="{{ route('admin.data-migration.ratings.upload', [$class, $term]) }}" enctype="multipart/form-data" class="flex items-center gap-1">
                                    @csrf
                                    <input type="file" name="csv_file" accept=".csv,.txt,.xlsx" required class="{{ $input }}">
                                    <button class="px-2 py-1 rounded bg-teal-600 text-white text-xs hover:bg-teal-700">{{ __('Import') }}</button>
                                </form>
                                @endcan
                            </div>
                        @else
                            @forelse($seqs as $seq)
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="text-xs text-gray-500 w-24">{{ $seq->name }}</span>
                                <a href="{{ route('admin.data-migration.marks.template', [$class, $seq]) }}" class="text-xs text-teal-700 hover:underline">{{ __('Template') }}</a>
                                @can('data-migration.import')
                                <form method="POST" action="{{ route('admin.data-migration.marks.upload', [$class, $seq]) }}" enctype="multipart/form-data" class="flex items-center gap-1">
                                    @csrf
                                    <input type="file" name="csv_file" accept=".csv,.txt,.xlsx" required class="{{ $input }}">
                                    <button class="px-2 py-1 rounded bg-teal-600 text-white text-xs hover:bg-teal-700">{{ __('Import') }}</button>
                                </form>
                                @endcan
                            </div>
                            @empty
                            <span class="text-xs text-red-600">{{ __('No sequences are mapped to this form and term.') }}</span>
                            @endforelse
                        @endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
    @endforeach
    @endif
</div>
@endsection
