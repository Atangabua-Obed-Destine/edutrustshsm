{{-- Why a form was not saved, on every screen. Many forms went back to the
     page without a word when a box was refused; those that name the fault
     beside the box themselves are not repeated here. Read from the session: a
     page may use the name $errors for a list of its own. --}}
<?php $unsaid = collect(session('errors')?->all() ?? [])->unique()->reject(fn ($m) => str_contains($page, e($m)) || str_contains($page, $m))->values(); ?>
@if($unsaid->isNotEmpty())
<div class="mb-4 bg-red-50 border border-red-200 text-red-800 rounded-lg px-4 py-3 text-sm" role="alert" data-not-saved>
    <p class="font-semibold">{{ __('Not saved') }}</p>
    <ul class="mt-1 space-y-0.5">
        @foreach($unsaid as $message)
        <li>{{ $message }}</li>
        @endforeach
    </ul>
</div>
@endif
