{{-- Why an account that carries money is not an ordinary detail account. --}}
@if($flag ?? null)
    <span class="ml-2 inline-flex px-2 py-0.5 rounded-full text-xs bg-amber-100 text-amber-800" title="{{ __('Money was posted to this account. Only active detail accounts should take postings: move it with a journal entry.') }}">
        {{ match($flag) { 'heading' => __('Heading'), 'inactive' => __('Inactive'), 'deleted' => __('Deleted'), default => $flag } }}
    </span>
@endif
