{{-- A portal as an app: its manifest, its worker, and what makes the "Install
     the app" offers work (App\Http\Controllers\PortalAppController).
     $portal: 'staff' or 'parent'.

     Any [data-app-install] element, kept hidden, is shown when this device can
     install the app: the browser has offered it (Chrome, Edge, Android), or it
     is an iPhone or iPad, where Apple gives no button, so a [data-app-install-btn]
     there shows the [data-app-install-steps] beside it instead. Nothing inside a
     tab of the desktop workspace, and nothing once the app runs in its own
     window. Browsers that offer neither (Firefox, Safari on a computer) are shown
     nothing rather than steps that lead nowhere.

     A worker needs https (or localhost): on the school network over plain http
     the app is not offered, and every page works as before. --}}
@php
    $__app = $portal === 'parent'
        ? ['manifest' => route('parent.app.manifest'), 'sw' => route('parent.app.sw'), 'scope' => rtrim(url('parent'), '/'), 'theme' => config('pwa.parent_theme_color')]
        : ['manifest' => route('app.manifest'), 'sw' => route('app.sw'), 'scope' => url('/').'/', 'theme' => config('pwa.staff_theme_color')];
    $__appSchool = \App\Models\SchoolSetting::current();
    $__appShort = $__appSchool?->school_short_name ?: 'EduTrust';
@endphp
<link rel="manifest" href="{{ $__app['manifest'] }}">
<meta name="theme-color" content="{{ $__app['theme'] }}">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="{{ $portal === 'parent' ? __(':school Parents', ['school' => $__appShort]) : __(':school Staff', ['school' => $__appShort]) }}">
<link rel="apple-touch-icon" href="{{ route('app.icon', 180) }}">
<script>
(function () {
    if (window.top !== window) { return; }
    var cfg = @json(['sw' => $__app['sw'], 'scope' => $__app['scope'], 'on' => (bool) config('pwa.enabled')]);

    // The worker goes on the phone even when switched off: that one removes itself.
    if ('serviceWorker' in navigator) {
        window.addEventListener('load', function () {
            navigator.serviceWorker.register(cfg.sw, { scope: cfg.scope }).catch(function () { /* never block a page over this */ });
        });
    }
    if (!cfg.on) { return; }
    if ((window.matchMedia && window.matchMedia('(display-mode: standalone)').matches) || window.navigator.standalone === true) { return; }

    var offer = null, can = false;
    var isIos = /iphone|ipad|ipod/i.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    function draw() {
        [].forEach.call(document.querySelectorAll('[data-app-install]'), function (e) {
            if (!e.hasAttribute('data-app-install-snoozed')) { e.hidden = !can; }
        });
    }
    function set(on) { can = on; draw(); }

    // The browser may make its offer before the buttons are on the page.
    document.addEventListener('DOMContentLoaded', draw);
    window.addEventListener('beforeinstallprompt', function (e) { e.preventDefault(); offer = e; set(true); });
    window.addEventListener('appinstalled', function () { offer = null; set(false); });
    if (isIos) { set(true); }

    document.addEventListener('click', function (e) {
        var button = e.target.closest ? e.target.closest('[data-app-install-btn]') : null;
        if (!button) { return; }
        e.preventDefault();
        if (offer) {
            // An offer is good once; the browser makes another if this one is declined.
            var asked = offer;
            offer = null;
            asked.prompt();
            asked.userChoice.then(function () { if (!offer) { set(false); } }, function () {});
        } else if (isIos) {
            var box = button.closest('[data-app-install]');
            var steps = box && box.querySelector('[data-app-install-steps]');
            if (steps) { steps.hidden = !steps.hidden; }
        }
    });
})();
</script>
