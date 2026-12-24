{{-- A change of class or residence whose bill nobody has looked at. $place: the enrolment. --}}
@if($place?->bill_review)
    <div class="rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900 flex flex-wrap items-center justify-between gap-3" data-bill-to-review>
        <p>
            <span class="font-semibold">{{ __('Bill to review.') }}</span>
            {{ __('The bill is the one of :was; the pupil is now :is.', ['was' => \App\Services\BillReview::inWords($place->bill_review), 'is' => \App\Services\BillReview::inWords(\App\Services\BillReview::placeOf($place->getAttributes()))]) }}
        </p>
        @if(auth()->user()?->hasPermission('assignment-history.edit'))
            <a href="{{ route('admin.bill-review.edit', $place) }}" class="font-medium underline">{{ __('Decide what the bill becomes') }}</a>
        @endif
    </div>
@endif
