{{-- "Put this portal on your phone", as on paxhitestbed. Needs pwa.head in the page.
     $variant: 'inline' sits in the page (a sign-in column); 'floating' hovers
     bottom left once signed in, clear of the activity bubble bottom right.
     $portal: 'staff' or 'parent'. Closing it puts it to sleep for a month on
     this device, not for ever: one stray tap must not lose the offer. --}}
@if (config('pwa.enabled'))
@php $__variant = $variant ?? 'floating'; @endphp
<div class="app-card app-card--{{ $__variant }}" data-app-install data-app-card hidden>
    <div class="app-card__head">
        <img src="{{ route('app.icon', 192) }}" alt="" width="28" height="28">
        <strong>{{ $portal === 'parent' ? __('Put the parent portal on your phone') : __('Put EduTrust on this device') }}</strong>
        <button type="button" class="app-card__x" data-app-card-close aria-label="{{ __('Close') }}">&times;</button>
    </div>
    <p class="app-card__text">{{ __('It opens like an app, from its own icon, without the browser.') }}</p>
    <button type="button" class="app-card__btn" data-app-install-btn>{{ __('Install the app') }}</button>
    <ol class="app-card__steps" data-app-install-steps hidden>
        <li>{{ __('Open this page in Safari and tap the Share button.') }}</li>
        <li>{{ __('Choose “Add to Home Screen”.') }}</li>
        <li>{{ __('Tap Add. It appears with your other apps.') }}</li>
    </ol>
</div>
<style>
    .app-card { padding: 14px 16px; border: 1px solid #e2e8f0; border-radius: 12px; background: #fff; text-align: left; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; }
    .app-card[hidden] { display: none; }
    .app-card--inline { margin-top: 18px; background: #f8fafc; }
    .app-card--floating { position: fixed; left: max(16px, env(safe-area-inset-left, 0px)); bottom: max(16px, env(safe-area-inset-bottom, 0px)); width: 320px; max-width: calc(100vw - 32px); z-index: 70; box-shadow: 0 16px 40px rgba(15, 23, 42, .22); }
    .app-card__head { display: flex; align-items: center; gap: 8px; font-size: .92rem; color: #0f172a; margin-bottom: 6px; }
    .app-card__head img { border-radius: 7px; }
    .app-card__x { margin-left: auto; background: none; border: 0; font-size: 1.3rem; line-height: 1; color: #94a3b8; cursor: pointer; width: 32px; height: 32px; }
    .app-card__text { font-size: .85rem; color: #64748b; margin: 0 0 10px; }
    .app-card__btn { width: 100%; padding: 10px; font-size: .92rem; font-weight: 600; color: #fff; background: {{ $portal === 'parent' ? config('pwa.parent_theme_color') : config('pwa.staff_theme_color') }}; border: 0; border-radius: 9px; cursor: pointer; }
    .app-card__steps { margin: 10px 0 0; padding-left: 20px; font-size: .85rem; color: #475569; list-style: decimal; }
    .app-card__steps li { margin-bottom: 4px; }
    @media (max-width: 560px) {
        .app-card--floating { left: 12px; right: 12px; width: auto; bottom: calc(84px + env(safe-area-inset-bottom, 0px)); }
    }
</style>
<script>
(function () {
    var KEY = 'edutrust.app-card-' + @json($portal), DAYS = 30;
    var cards = document.querySelectorAll('[data-app-card]');
    var until = 0;
    try { until = parseInt(localStorage.getItem(KEY) || '0', 10); } catch (e) {}
    [].forEach.call(cards, function (card) {
        if (until && Date.now() < until) { card.setAttribute('data-app-install-snoozed', ''); card.hidden = true; }
        var x = card.querySelector('[data-app-card-close]');
        if (x) {
            x.addEventListener('click', function () {
                card.setAttribute('data-app-install-snoozed', '');
                card.hidden = true;
                try { localStorage.setItem(KEY, String(Date.now() + DAYS * 86400000)); } catch (e) {}
            });
        }
    });
})();
</script>
@endif
