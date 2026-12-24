{{-- Sheets of an earlier term still open (App\Services\TeacherSubjects::leftOpen). --}}
@if($leftOpen->isNotEmpty())
<div class="rounded-xl border border-amber-200 bg-amber-50 p-4" data-left-open>
    <h3 class="font-semibold text-amber-900">{{ trans_choice('{1} :count sheet of an earlier term is not finished|[2,*] :count sheets of an earlier term are not finished', $leftOpen->count(), ['count' => $leftOpen->count()]) }}</h3>
    <div class="mt-2 flex flex-wrap gap-1.5">
        @foreach($leftOpen as $sheet)
            <a href="{{ $sheet['url'] }}" class="text-xs px-2 py-1 rounded-md {{ $sheet['tone'] }} hover:ring-2 hover:ring-offset-1 hover:ring-gray-300">
                <span class="font-semibold">{{ $sheet['class'] }} · {{ $sheet['subject'] }}</span> · {{ $sheet['term']->name }}, {{ $sheet['sequence'] }} · {{ $sheet['label'] }}
            </a>
        @endforeach
    </div>
</div>
@endif
