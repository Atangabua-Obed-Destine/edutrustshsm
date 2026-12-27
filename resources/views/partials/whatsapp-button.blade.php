{{--
    "Send on WhatsApp": opens the window in partials/whatsapp-send with the
    message ready to read (App\Services\WhatsApp\MessageWriter).

    Expects: kind (receipt | reminder | answer | invite), id
    Takes:   waLabel, waClass, waIcon (true: the picture alone, for a table row),
             waAllowed (when the page already asked, as a long list should).
             Named so that a $label or $class of the page around it is not taken.
--}}
@if($waAllowed ?? \App\Services\WhatsApp\MessageWriter::allowed(auth('web')->user(), $kind))
<button type="button" class="{{ $waClass ?? 'inline-flex items-center gap-2 bg-green-600 text-white px-4 py-2 rounded-lg text-sm font-semibold hover:bg-green-700' }}" data-wa="{{ $kind }}" data-wa-id="{{ $id }}"
        @if(! empty($waIcon)) title="{{ $waLabel ?? __('Send on WhatsApp') }}" aria-label="{{ $waLabel ?? __('Send on WhatsApp') }}" @endif>@include('partials.whatsapp-symbol')@include('partials.whatsapp-icon')@if(empty($waIcon)) {{ $waLabel ?? __('Send on WhatsApp') }}@endif</button>
@endif
