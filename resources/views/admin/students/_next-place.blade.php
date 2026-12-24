{{-- Where the pupil goes next year, once the place is made. --}}
@if($student->nextEnrollment)
    <span class="block text-xs text-gray-500" data-next-place>
        @if(($student->currentEnrollment?->status) === 'promoted')
            {{ __('promoted to :class for :year', ['class' => $student->nextEnrollment->classSection?->name, 'year' => $student->nextEnrollment->academicSession?->name]) }}
        @elseif(($student->currentEnrollment?->status) === 'repeated')
            {{ __('repeats in :class for :year', ['class' => $student->nextEnrollment->classSection?->name, 'year' => $student->nextEnrollment->academicSession?->name]) }}
        @else
            {{ __('starts in :class for :year', ['class' => $student->nextEnrollment->classSection?->name, 'year' => $student->nextEnrollment->academicSession?->name]) }}
        @endif
    </span>
@endif
