{{-- "Something is happening", as in innovakickstarter: the moment a link, a button or a form is pressed, a bar runs at the top,
     what was pressed gets a turning ring, and the loading screen comes over the page until the next one is there. It says more
     when it takes long, and a second press does nothing. A save is never given up on by a clock: it waits for its answer, or for
     the person to stop waiting, who is then told that it may already have been saved (as in paxhitestbed). First thing in <body> and written here in full, so it works before
     every other file has arrived.
     In the desktop workspace (shell.js) each tab covers its own screen; the window covers a tab that has nothing to show yet.
     A file leaves the page where it is: App\Http\Middleware\TellsFileIsReady says when it has come.
     @param bool $mark the school's badge inside the ring (not where the database may be out of reach) --}}
<div id="going" popover="manual" class="is-here"><i></i>
    <div class="going__over"><div class="going__box" role="status"><span class="going__o">@if($mark ?? true)<img src="{{ route('app.icon', 192) }}" alt="" width="34" height="34">@endif</span><p><b>{{ __('One moment') }}</b><span></span></p><button type="button" hidden></button></div></div></div>
<div id="going-note" role="alert" hidden></div>
<style>
    #going { position: fixed; inset: 0 0 auto 0; width: 100%; height: 0; max-width: none; margin: 0; padding: 0; border: 0; overflow: visible; background: none; color: inherit; z-index: 10090; pointer-events: none; display: block; }
    #going > i { position: absolute; z-index: 1; left: 0; top: env(safe-area-inset-top, 0px); width: 100%; height: 4px; transform: scaleX(0); transform-origin: 0 50%; opacity: 0; background: linear-gradient(90deg, #0f766e, #14b8a6 60%, #fbbf24); }
    #going.is-here > i { animation: going-on 12s .2s cubic-bezier(.1, .7, .3, 1) both; }
    #going.is-go > i { animation: going-go 20s cubic-bezier(.08, .7, .25, 1) both; }
    #going.is-end > i { animation: none; opacity: 0; transform: scaleX(1); transition: transform .18s ease-out, opacity .25s .16s; }
    @keyframes going-go { 0% { transform: scaleX(.02); opacity: 1; } 100% { transform: scaleX(.93); opacity: 1; } }
    @keyframes going-on { 0% { transform: scaleX(.6); opacity: 1; } 100% { transform: scaleX(.96); opacity: 1; } }
    /* This bar takes the place of the shell's; inside a tab the window shows it. */
    #busy-bar, html.framed #going > i { display: none !important; }
    /* The loading screen. Its start is written in CSS, so it comes even while the browser is busy. A page that is there within a blink never shows it. */
    .going__over { position: fixed; inset: 0; display: none; place-items: center; padding: 24px; box-sizing: border-box; background: rgba(238, 240, 243, .82); pointer-events: auto; cursor: progress; }
    /* Over a tab it lies on the page itself, above the tabs' screens (15) and below the menus (45), which stay in use. */
    .going__over.is-tab { z-index: 16; }
    .going__over.is-up { display: grid; animation: going-in .12s .04s ease-out both; }
    .going__box { display: grid; justify-items: center; gap: 12px; box-sizing: border-box; width: 250px; max-width: 100%; padding: 22px 20px 20px; border-radius: 14px; background: #fff; color: #0f172a; border: 1px solid #d6dbe1; box-shadow: 0 24px 70px rgba(15, 23, 42, .25); font: 14.5px/1.45 "Segoe UI", system-ui, -apple-system, Roboto, Arial, sans-serif; text-align: center; }
    .going__box p { margin: 0; }
    .going__box b { display: block; font-size: 16px; font-weight: 600; }
    .going__box b::after { content: ''; display: inline-block; width: 1.2em; margin-right: -1.2em; text-align: left; animation: going-dots 1.2s steps(1) infinite; }
    .going__box p > span:not(:empty) { display: block; margin-top: 4px; color: #475569; }
    .going__o { position: relative; display: grid; place-items: center; width: 60px; height: 60px; }
    .going__o::before { content: ''; position: absolute; inset: 0; box-sizing: border-box; border: 4px solid #d6dbe1; border-top-color: #14b8a6; border-radius: 50%; animation: going-turn .8s linear infinite; }
    .going__o img { display: block; width: 34px; height: 34px; border-radius: 6px; object-fit: contain; }
    .going__box button { min-height: 40px; padding: 0 18px; border: 0; border-radius: 8px; background: #1e293b; color: #fff; font: inherit; font-weight: 600; cursor: pointer; }
    .going__box button[hidden] { display: none; }
    #going-note { position: fixed; left: 50%; bottom: 48px; z-index: 10085; box-sizing: border-box; width: max-content; max-width: min(520px, calc(100vw - 32px)); padding: 12px 18px; transform: translateX(-50%); border-radius: 8px; background: #1e293b; color: #fff; font: 14px/1.5 "Segoe UI", system-ui, -apple-system, Roboto, Arial, sans-serif; box-shadow: 0 8px 24px rgba(15, 23, 42, .3); cursor: pointer; }
    #going-note[hidden] { display: none; }
    .is-still .going__box b::after { display: none; }
    .is-still .going__o::before { animation: none; border-top-color: #d6dbe1; }
    @keyframes going-in { from { opacity: 0; } }
    @keyframes going-turn { to { transform: rotate(1turn); } }
    @keyframes going-dots { 0% { content: ''; } 25% { content: '.'; } 50% { content: '..'; } 75% { content: '...'; } }
    [data-going] { cursor: progress; opacity: .7; transition: opacity .2s; }
    [data-going=ring]::after { content: ''; display: inline-block; box-sizing: border-box; width: 13px; height: 13px; margin-left: 7px; flex: none; vertical-align: -2px; border: 2px solid currentColor; border-right-color: transparent; border-radius: 50%; animation: going-turn .7s linear infinite; }
    @media (prefers-reduced-motion: reduce) { #going > i { animation-duration: .01s !important; animation-iteration-count: 1 !important; } .going__o::before, [data-going=ring]::after { animation-duration: 2.4s !important; } }
    @media print { #going, .going__over, #going-note { display: none !important; } }
</style>
<script>
    (function (w, d) {
        var T = {{ Js::from([
            'moment' => __('One moment'),
            'files' => __('Sending your files'), 'files_more' => __('Big files take a while. Keep this page open.'),
            'file' => __('Preparing your file'), 'file_more' => __('It opens or downloads by itself when it is ready.'),
            'off' => __('You are offline'), 'off_more' => __('Check your internet, then try again.'),
            'still' => __('Still working on it'), 'still_more' => __('Keep this page open.'),
            'near' => __('Nearly there'), 'near_more' => __('The connection is slow right now. The page is on its way.'),
            'none' => __('Still no answer'), 'none_more' => __('It may already have been saved: check before you send it again.'),
            'stopped' => __('You stopped waiting. What you sent may already have been saved: check before you send it again.'),
            'failed' => __('No answer came back. What you typed is still here, but it may already have been saved: check before you send it again.'),
            'again' => __('Try again'), 'stop' => __('Stop waiting'),
            'long' => __('This takes long'), 'long_more' => __('Wait a little more, or try again.'),
        ]) }};
        var box = d.getElementById('going'), over = box.querySelector('.going__over'), again = over.querySelector('button'), badge = over.querySelector('img'), noteEl = d.getElementById('going-note');
        var FILE = /(export|download|template|bank-file|\bcsv\b|\bexcel\b|\bpdf\b|\.(pdf|zip|csv|xlsx?|docx?|png|jpe?g))/i; // only chooses the words
        var CAME = 'edutrust_file';
        var timers = [], what = null, form = null, mode = '', since = 0, pressed = 0, asking = 0, watch = null, skip = false, hold = null, saving = false, noteTimer = null, lastBeside = null, besideAt = 0, led = '';

        if (badge) { badge.addEventListener('error', function () { badge.remove(); }); }
        function top() { try { if (box.matches(':popover-open')) { box.hidePopover(); } box.showPopover(); } catch (e) { /* an older browser shows it all the same */ } }
        function later(f, ms) { timers.push(setTimeout(f, ms)); }
        function ring(el) {
            var plain = el.tagName !== 'BUTTON' && /^(rgba\(0, 0, 0, 0\)|transparent)$/.test(getComputedStyle(el).backgroundColor);
            el.setAttribute('data-going', plain ? '' : 'ring');
        }
        function quiet() {
            timers.forEach(clearTimeout); timers = []; clearInterval(watch); watch = null;
            mode = ''; form = null; saving = false; again.hidden = true; say(T.moment, '');
            if (what) { what.removeAttribute('data-going'); what = null; }
        }
        /** @param press what the button does: "Try again", or "Stop waiting" for a save; @param still nothing is on its way */
        function say(a, b, press, still) {
            over.querySelector('b').textContent = a; over.querySelector('p > span').textContent = b;
            again.hidden = !press; again.onclick = press || null; again.textContent = saving ? T.stop : T.again; over.classList.toggle('is-still', !!still);
        }
        function put(name) {
            var on = / is-over$/.test(name), home = on && mode === 'tab' ? d.body : box;
            if (over.parentNode !== home) { home.appendChild(over); }
            over.classList.toggle('is-tab', home !== box); over.classList.toggle('is-up', on); box.className = name;
        }
        function end() { if (box.className === '') { return; } quiet(); put('is-end'); later(function () { put(''); }, 500); }

        // A file has come: the server leaves a cookie with it, since the page itself never hears of it.
        function forget() { d.cookie = CAME + '=; Max-Age=0; path=/'; }
        function came() { return d.cookie.indexOf(CAME + '=') >= 0; }

        /** The loading screen. @param kind 'page' (this page is leaving) or 'tab' (a tab of the workspace); @param sends 'words', 'files' or nothing */
        function cover(kind, sends, file, retry) {
            mode = kind; since = Date.now(); forget(); noteEl.hidden = true; saving = !!sends; if (saving) { retry = stopWaiting; }
            place(); put(''); box.getBoundingClientRect(); top(); put('is-go is-over');
            if (sends === 'files') { say(T.files, T.files_more); } else if (file) { say(T.file, T.file_more); }
            function off() { if (navigator.onLine !== false || /^(localhost|127\.|10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.)|\.local$/.test(location.hostname)) { return false; } say(T.off, T.off_more, retry, true); return true; }
            later(off, 300);
            later(function () { if (off() || file || sends === 'files') { return; } sends ? say(T.still, T.still_more) : say(T.near, T.near_more); }, 3500);
            later(function () {
                if (off()) { return; }
                if (saving) { say(sends === 'files' ? T.files : T.still, sends === 'files' ? T.files_more : T.still_more, retry); } else { say(T.long, file ? T.file_more : retry ? T.long_more : T.near_more, file ? null : retry); }
            }, 12000);
            if (!saving) { later(done, file ? 120000 : 45000); } else { later(function () { if (!off()) { say(T.none, T.none_more, retry); } }, sends === 'files' ? 180000 : 60000); }
            watch = setInterval(function () { if (came()) { forget(); done(); if (w.shellBusy) { w.shellBusy.stop(); } } else if (mode === 'tab') { tabs(); } }, 150);
        }
        function done() { if (mode === 'tab') { skip = true; hold = null; } end(); }
        /** The person gives up on it. What was sent cannot be called back, and its answer is still let in. */
        function stopWaiting() {
            var sent = saving; done(); if (sent) { note(T.stopped); }
        }
        function note(words) {
            noteEl.textContent = words; noteEl.hidden = false; clearTimeout(noteTimer); noteTimer = setTimeout(function () { noteEl.hidden = true; }, 20000);
        }
        noteEl.addEventListener('click', function () { noteEl.hidden = true; });

        function isFile(link) { return !!link && FILE.test(link.slice(location.origin.length)); }
        /** This page is leaving. @param el what was pressed; @param link where it leads */
        function go(el, link, sends, sender) {
            // Another site may open beside this one: nothing here can tell when it is there.
            if (link && new URL(link, location.href).origin !== location.origin) { return; }
            quiet(); what = el || null; form = sender || null; if (what) { ring(what); }
            cover('page', sends, isFile(link), link ? function () { quiet(); location.href = link; } : null);
        }
        /** Opens in a window of its own: a ring for a moment, so that one press opens one window. */
        function beside(el, key) {
            lastBeside = key; besideAt = Date.now(); if (!el || el.hasAttribute('data-going')) { return; }
            ring(el); setTimeout(function () { if (what !== el) { el.removeAttribute('data-going'); } }, 2500);
        }
        /** Where a search or a filter leads, for "Try again". */
        function asked(f, by) {
            var u = new URL(f.getAttribute('action') || location.href, location.href), v = new FormData(f), q = new URLSearchParams();
            v.forEach(function (x, k) { if (typeof x === 'string') { q.append(k, x); } }); if (by && by.name) { q.append(by.name, by.value); }
            u.search = q; return u.href;
        }
        /** Signing in and out saves nothing, so nothing is said about it. */
        function kindOf(url, files) { return /\/(login|logout)$/.test(url.pathname) ? null : files ? 'files' : 'words'; }
        function away(target) { return !!target && target !== '_self'; }
        function leaves(url) { return /^https?:$/.test(url.protocol) && !(url.hash && url.href.split('#')[0] === location.href.split('#')[0]); }
        function stop(e) { e.preventDefault(); e.stopImmediatePropagation(); }
        function plainClick(e) { return !e.button && !e.metaKey && !e.ctrlKey && !e.shiftKey && !e.altKey; }

        // Before the page's own scripts hear it: when it was pressed, and whether it was pressed already.
        ['click', 'submit', 'change', 'keydown'].forEach(function (n) { d.addEventListener(n, function () { box.pressed = pressed = Date.now(); }, true); });
        d.addEventListener('click', function (e) {
            var a = e.target.closest ? e.target.closest('a[href]') : null;
            if (!a || !plainClick(e)) { return; }
            led = a.href;
            if ((mode === 'page' && a === what) || (a === lastBeside && Date.now() - besideAt < 2500)) { stop(e); }
        }, true);
        d.addEventListener('submit', function (e) {
            if ((mode === 'page' && e.target === form) || (e.target === lastBeside && Date.now() - besideAt < 2500)) { stop(e); }
        }, true);

        d.addEventListener('click', function (e) {
            var a = e.target.closest ? e.target.closest('a[href]') : null;
            if (!a || !plainClick(e) || a.hasAttribute('download') || !leaves(new URL(a.href, location.href))) { return; }
            setTimeout(function () { if (!e.defaultPrevented) { away(a.target) ? beside(a, a) : go(a, a.href); } }, 0); // a script may have taken the press
        });
        d.addEventListener('submit', function (e) {
            var f = e.target, by = e.submitter || null, post = (f.getAttribute('method') || '').toLowerCase() === 'post';
            setTimeout(function () {
                if (e.defaultPrevented) { return; }
                var big = [].some.call(f.querySelectorAll('input[type=file]'), function (x) { return x.files && x.files.length; }), sends = post ? kindOf(new URL(f.getAttribute('action') || location.href, location.href), big) : null;
                // The window's own first screen is sent into its tab (shell.js): the tab is covered below.
                if (f.getAttribute('target') === 'edutrust-native') { hold = { id: onScreen(), sends: sends }; skip = false; watchAnswer(sends); if (by) { beside(by, null); } if (mode === 'tab') { quiet(); } tabs(); return; } // covered already, not yet knowing it is a save
                if (away(f.getAttribute('target'))) { beside(by, f); return; }
                go(by, post ? null : asked(f, by), sends, f);
            }, 0);
        });
        // Back, forward and refresh are pressed in the window around this tab.
        function outside() { try { return (w.parent !== w && w.parent.document.getElementById('going').pressed) || 0; } catch (e) { return 0; } }
        // Pages opened by a script. Browsers without this simply don't show it there.
        if (w.navigation && navigation.addEventListener) {
            navigation.addEventListener('navigate', function (e) {
                if (e.hashChange || (e.downloadRequest !== null && e.downloadRequest !== undefined) || e.destination.sameDocument || mode === 'page') { return; }
                var u = new URL(e.destination.url);
                // A page that renews itself with nobody there is not covered.
                if ((leaves(u) || e.navigationType === 'reload') && Date.now() - Math.max(pressed, outside()) < 10000) { go(null, e.formData ? null : u.href, e.formData ? kindOf(u) : null); }
            });
            // "Stay on this page", or the way was stopped.
            navigation.addEventListener('navigateerror', function () { if (mode === 'page') { end(); } });
        }

        // Never a prison: after a few seconds a press beside the box, or Escape at any time, gives the page back.
        // A save takes Escape or its button only: a stray press must not open the way to a second one.
        over.addEventListener('click', function (e) { e.stopPropagation(); if (e.target === over && !saving && Date.now() - since > 3500) { done(); } });
        function esc(e) { if (e.key === 'Escape' && (mode === 'page' || mode === 'tab')) { stopWaiting(); } }
        d.addEventListener('keydown', esc);

        // Answers fetched without leaving the page: only after a press, never for what the page does by itself. The bar alone.
        function line() { if (box.className === '' || box.className === 'is-end') { quiet(); top(); mode = 'line'; put('is-go'); } }
        function unline() { if (mode === 'line' && !asking && !(shell && shell.className === 'busy-on')) { end(); } }
        var real = w.fetch, shell = null;
        if (real) {
            w.fetch = function () {
                var asked = Date.now() - pressed < 400, t, p = real.apply(w, arguments);
                if (!asked) { return p; }
                asking++; t = setTimeout(line, 120);
                var answered = function () { clearTimeout(t); asking--; unline(); };
                p.then(answered, answered);
                return p;
            };
        }

        // The desktop workspace. Its bar and its tabs say what is loading; a tab with a page in it covers itself.
        function frames() { var h = d.getElementById('app-frames'); return h && h.offsetWidth ? h : null; }
        function place() {
            var h = mode === 'tab' ? frames() : null, r = h && h.getBoundingClientRect();
            over.style.cssText = r ? 'inset:auto;left:' + r.left + 'px;top:' + r.top + 'px;width:' + r.width + 'px;height:' + r.height + 'px' : '';
        }
        /** Nothing to show yet. The browser's own "no connection" page is something, though this page may not look into it. */
        function empty(f) { try { var c = f.contentDocument; return !!c && (c.URL === 'about:blank' || !c.body); } catch (e) { return false; } }
        /** The connection broke while a form of the window's first screen was on its way: that screen is still here, with what was typed. */
        function watchAnswer(sends) {
            var f = d.querySelector('iframe[name="edutrust-native"]'); if (!f) { return; }
            f.addEventListener('load', function () {
                var lost = false; try { lost = !f.contentDocument; } catch (e) { lost = true; }
                if (lost && !f.classList.contains('on')) { if (mode === 'tab') { done(); } hold = null; skip = true; if (sends) { note(T.failed); } }
            }, { once: true });
        }
        function onScreen() { var t = d.querySelector('#app-tabs .app-tab.active'); return t ? t.dataset.id : null; }
        function tabs() {
            var h = frames(); if (!h || mode === 'page') { return; }
            var id = onScreen(), loading = !!d.querySelector('#app-tabs .app-tab.active.loading'), f = h.classList.contains('on') ? h.querySelector('iframe.on') : null, bare = !f || empty(f);
            // shell.js stops waiting for a tab after 20 seconds; a tab still bare is held here until its screen is there.
            if (hold && hold.id === id && f && !bare) { hold = null; }
            var held = !!hold && hold.id === id;
            if (!loading && !held) { skip = false; }
            var need = (loading || held) && !skip && bare;
            if (need && mode !== 'tab') {
                if (!held) { hold = { id: id, sends: null }; }
                quiet();
                if (f) { try { f.contentWindow.addEventListener('keydown', esc); } catch (e) { /* it is there after all */ } } // the keys go to the empty tab
                cover('tab', hold.sends, !hold.sends && Date.now() - pressed < 1000 && isFile(led), f ? function () { var to = f.src; quiet(); skip = false; f.src = to; tabs(); } : null);
            } else if (!need && mode === 'tab') { quiet(); put('is-go'); if (loading) { mode = 'line'; } else { end(); } }
        }
        w.addEventListener('resize', place);
        d.addEventListener('DOMContentLoaded', function () {
            shell = d.getElementById('busy-bar');
            if (shell) { new MutationObserver(function () { shell.className === 'busy-on' ? line() : unline(); }).observe(shell, { attributes: true, attributeFilter: ['class'] }); }
            var strip = d.getElementById('app-tabs');
            if (strip && !d.documentElement.classList.contains('framed')) { new MutationObserver(tabs).observe(strip, { childList: true }); }
            setTimeout(function () { if (box.className === 'is-here') { end(); } if (shell && shell.className === 'busy-on') { line(); } tabs(); }, 0);
        });

        w.addEventListener('pageshow', function (e) { if (e.persisted) { put('is-go'); end(); } }); // back again with the back button
        top();
    })(window, document);
</script>
