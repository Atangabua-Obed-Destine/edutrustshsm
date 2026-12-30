{{-- On a parent's page: whether the school may write to them on WhatsApp, and the desk writing down what they said. Expects $guardian. --}}
@php
    $waSays = \App\Models\WhatsAppConsent::with('recorder')->where('person_type', \App\Models\WhatsAppConsent::GUARDIAN)->where('person_id', $guardian->id)->first();
    $waNumbers = \App\Models\WhatsAppConsent::numbers($guardian);
    if ($waSays?->number) {
        $waNumbers[$waSays->number] ??= __('they gave it themselves');
    }
    $waMay = auth()->user()->can('whatsapp.send');
@endphp
@if($waSays || (\App\Models\WhatsAppAccount::asks() && $waMay))
<div class="bg-white rounded-xl shadow-sm border border-gray-100 p-5 mb-6" id="whatsapp">
    <h3 class="text-sm font-semibold text-gray-800 mb-2">{{ __('WhatsApp messages from the school') }}</h3>
    @if($waSays)
        <p class="text-sm text-gray-700">
            <span class="px-2 py-0.5 rounded-full {{ $waSays->agreed ? 'bg-green-100 text-green-700' : 'bg-red-100 text-red-700' }} text-xs font-semibold">{{ $waSays->agreed ? __('Said yes') : __('Said no') }}</span>
            {{ format_date($waSays->answered_at) }}@if($waSays->agreed && $waSays->number), {{ \App\Support\WhatsAppNumber::show($waSays->number) }}@endif
        </p>
        @if($waSays->recorder)<p class="text-xs text-gray-500 mt-1">{{ __('Written down by :name', ['name' => $waSays->recorder->full_name]) }}</p>@endif
    @else
        <p class="text-sm text-gray-500">{{ __('No answer yet, so the system sends them nothing.') }}</p>
    @endif

    @if($waMay && $waNumbers === [] && ! $waSays?->agreed)
        <p class="text-sm text-amber-700 mt-2">{{ __('No mobile number that WhatsApp can use.') }}</p>
    @elseif($waMay)
        <form method="POST" action="{{ route('admin.whatsapp.families.record') }}" class="mt-3 space-y-3">
            @csrf
            <input type="hidden" name="people[]" value="{{ $guardian->id }}">
            @if($waNumbers !== [])
            <div class="flex flex-wrap gap-2">
                <select name="numbers[{{ $guardian->id }}]" aria-label="{{ __('Number') }}" class="text-sm border border-gray-300 rounded-lg px-3 py-2 bg-white max-w-full" style="appearance:auto;">
                    @foreach($waNumbers as $n => $whose)<option value="{{ $n }}" @selected((string) $n === (string) $waSays?->number)>{{ \App\Support\WhatsAppNumber::show((string) $n) }} ({{ $whose }})</option>@endforeach
                </select>
                <select name="languages[{{ $guardian->id }}]" aria-label="{{ __('Language') }}" class="text-sm border border-gray-300 rounded-lg px-3 py-2 bg-white" style="appearance:auto;">
                    <option value="en" @selected(($waSays?->language ?? app()->getLocale()) === 'en')>English</option><option value="fr" @selected(($waSays?->language ?? app()->getLocale()) === 'fr')>Français</option>
                </select>
            </div>
            <label class="flex items-start gap-2 text-sm text-gray-600"><input type="checkbox" name="heard" value="1" required class="mt-0.5"> {{ __('I have their answer: on paper, or I heard it from them.') }}</label>
            <button name="answer" value="yes" class="text-xs bg-green-600 text-white px-3 py-2 rounded-lg hover:bg-green-700">{{ __('They said yes') }}</button>
            @endif
            @if(! $waSays || $waSays->agreed)
            <button name="answer" value="no" formnovalidate class="text-xs bg-gray-100 text-gray-700 px-3 py-2 rounded-lg hover:bg-gray-200">{{ __('They said no') }}</button>
            @endif
        </form>
        @error('heard')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
    @endif
</div>
@endif
