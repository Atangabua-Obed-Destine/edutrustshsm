/*
 * The activity bubble (resources/views/components/activity-bubble.blade.php, styles:
 * public/activity/activity-bubble.css). Ported from paxhitestbed.
 * Config in window.EDUTRUST_ACT: {portal, me, list, ask, data, left, L}.
 *
 * Inside a tab of the desktop workspace (an iframe) it does not run: the window shows it.
 * window.edutrustActivity.{open, toggle, refresh, ask}. On each render it sends
 * `edutrust:activity` {needs, total}; #sb-activity in the status bar shows the same count.
 *
 * A plain file, not part of the Vite bundle: the parent and applicant portals load no bundle.
 */
(function () {
    'use strict';
    var C = window.EDUTRUST_ACT;
    var root = document.getElementById('edt_act');
    if (!C || !root) { return; }
    var panel = document.getElementById('edt_act_panel'), back = document.getElementById('edt_act_back');
    try { if (window.self !== window.top) { root.remove(); panel.remove(); back.remove(); return; } } catch (e) { root.remove(); return; }

    var L = C.L, PORTAL = C.portal;
    var REMIND_MS = 180000, BOX = 68, PEEK_MS = 6000;
    var $ = function (id) { return document.getElementById(id); };
    var btn = $('edt_act_btn'), badge = $('edt_act_badge'), list = $('edt_act_list'), peek = $('edt_act_peek');
    var esc = function (s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; };
    var fill = function (t, o) { return String(t).replace(/:(\w+)/g, function (m, k) { return o[k] !== undefined ? o[k] : m; }); };
    var ls = { get: function (k) { try { return localStorage.getItem(k); } catch (e) { return null; } }, set: function (k, v) { try { localStorage.setItem(k, v); } catch (e) { /* private mode */ } } };
    var ss = { get: function (k, d) { try { var v = sessionStorage.getItem(k); return v === null ? d : JSON.parse(v); } catch (e) { return d; } },
               set: function (k, v) { try { sessionStorage.setItem(k, JSON.stringify(v)); } catch (e) { /* private mode */ } } };
    // Kept by person: at a shared computer, what one asked or put off is not the next one's.
    var K = function (k) { return 'edt_act_' + PORTAL + '_' + C.me + '_' + k; };
    var icon = function (n) { return '<svg class="edt-i" aria-hidden="true"><use href="#edt-i-' + n + '"/></svg>'; };

    /* ---------------------------------------------------------- sound */
    var muted = function () { return ls.get('edt_act_mute') === '1'; };
    var audio = null, lastChime = ss.get(K('chime'), 0);
    function chime() {
        lastChime = Date.now(); ss.set(K('chime'), lastChime);
        if (muted()) { return; }
        try {
            audio = audio || new (window.AudioContext || window.webkitAudioContext)();
            if (audio.state === 'suspended') { audio.resume(); }
            [0, 0.35].forEach(function (at, i) {
                var o = audio.createOscillator(), g = audio.createGain(), t = audio.currentTime + at;
                o.type = 'sine'; o.frequency.value = i % 2 ? 660 : 880;
                g.gain.setValueAtTime(0.0001, t); g.gain.exponentialRampToValueAtTime(0.5, t + 0.02); g.gain.exponentialRampToValueAtTime(0.0001, t + 0.3);
                o.connect(g); g.connect(audio.destination); o.start(t); o.stop(t + 0.32);
            });
        } catch (e) { /* no sound on this browser */ }
        try { if (navigator.vibrate && (!navigator.userActivation || navigator.userActivation.hasBeenActive)) { navigator.vibrate([200, 100, 200]); } } catch (e) { /* ignore */ }
    }
    ['click', 'keydown', 'touchstart'].forEach(function (ev) {
        document.addEventListener(ev, function () {
            try { audio = audio || new (window.AudioContext || window.webkitAudioContext)(); if (audio.state === 'suspended') { audio.resume(); } } catch (e) { /* ignore */ }
        }, { once: true, passive: true });
    });
    function muteLabel() { $('edt_act_mute').textContent = muted() ? L.sound_off : L.sound_on; }
    $('edt_act_mute').addEventListener('click', function () { ls.set('edt_act_mute', muted() ? '0' : '1'); muteLabel(); if (!muted()) { chime(); } });

    var baseTitle = document.title, said = '', flash = null, flashN = 0;
    function titleFlash(n) {
        if (n === flashN) { return; }
        flashN = n; clearInterval(flash); flash = null;
        if (said && document.title === said) { document.title = baseTitle; }
        said = '';
        if (!n) { return; }
        var on = false, t = fill(L.flash, { n: n });
        said = t;
        flash = setInterval(function () {
            if (document.title !== t) { baseTitle = document.title; }   // the workspace names the window after the tab on screen
            on = !on; document.title = on ? t : baseTitle;
        }, 1000);
    }

    /* ---------------------------------------------------------- where it sits (drag, snap, remembered) */
    var pos = { right: ls.get(K('right')) !== '0', y: parseFloat(ls.get(K('y'))) };
    if (!(pos.y >= 0 && pos.y <= 0.95)) { pos.y = 0.72; }
    // offsetParent is null for fixed elements (the tab bar is one), so ask the layout instead
    var visible = function (el) {
        if (!el || getComputedStyle(el).display === 'none' || getComputedStyle(el).visibility === 'hidden') { return 0; }
        var r = el.getBoundingClientRect();
        return r.height && r.top < window.innerHeight ? Math.max(0, window.innerHeight - r.top) : 0;
    };
    function bounds() {
        // clear of the page's own bar at the top, and of the status bar
        return { top: 66, bottom: Math.max(8, window.innerHeight - BOX - 8 - below()) };
    }
    var clamp = function (v, a, b) { return Math.min(Math.max(v, a), b); };
    function place() {
        var b = bounds();
        root.style.top = clamp(pos.y * window.innerHeight, b.top, b.bottom) + 'px';
        var edge = window.innerWidth < 768 ? 4 : 18;
        root.style.left = (pos.right ? window.innerWidth - BOX - edge : edge) + 'px';
        root.style.right = 'auto';
        root.classList.toggle('edt-act-left', !pos.right);
        if (!panel.hidden) { placePanel(); }
    }
    window.addEventListener('resize', place);

    var drag = null, dragged = false;
    btn.addEventListener('pointerdown', function (e) {
        if (e.button) { return; }
        drag = { x: e.clientX, y: e.clientY, l: root.offsetLeft, t: root.offsetTop, moved: false };
        try { btn.setPointerCapture(e.pointerId); } catch (er) { /* ignore */ }
    });
    btn.addEventListener('pointermove', function (e) {
        if (!drag) { return; }
        var dx = e.clientX - drag.x, dy = e.clientY - drag.y;
        if (!drag.moved && Math.sqrt(dx * dx + dy * dy) < 6) { return; }
        drag.moved = true; root.classList.add('edt-act-drag'); hidePeek();
        var b = bounds();
        root.style.left = clamp(drag.l + dx, 0, window.innerWidth - BOX) + 'px';
        root.style.top = clamp(drag.t + dy, b.top, b.bottom) + 'px';
    });
    function endDrag() {
        if (!drag) { return; }
        if (drag.moved) {
            pos.right = root.offsetLeft + BOX / 2 > window.innerWidth / 2;
            pos.y = clamp(root.offsetTop / window.innerHeight, 0, 0.95);
            ls.set(K('right'), pos.right ? '1' : '0'); ls.set(K('y'), pos.y.toFixed(4));
            dragged = true; root.classList.remove('edt-act-drag'); place();
        }
        drag = null;
    }
    btn.addEventListener('pointerup', endDrag);
    btn.addEventListener('pointercancel', endDrag);
    btn.addEventListener('click', function () {
        if (dragged) { dragged = false; return; }
        if (panel.hidden) { openPanel(); } else { closePanel(); }
    });

    /* ---------------------------------------------------------- the panel */
    var phone = function () { return window.innerWidth < 768; };
    // what sits along the bottom of the screen: the staff status bar, while it is stuck there
    var below = function () { var b = $('status-bar'); return b && b.getBoundingClientRect().bottom <= window.innerHeight + 1 ? visible(b) : 0; };
    function placePanel() {
        if (phone()) {   // a sheet from the bottom, standing on the status bar
            panel.style.left = panel.style.right = panel.style.top = panel.style.bottom = '';
            panel.style.setProperty('--edt-act-below', below() + 'px');
            return;
        }
        var w = Math.min(panel.offsetWidth || 380, window.innerWidth - 24), h = panel.offsetHeight || 420, floor = window.innerHeight - below();
        var anchor = root.hidden ? null : root.getBoundingClientRect();
        var left, top;
        if (anchor && anchor.width) {
            left = pos.right ? anchor.left - w - 6 : anchor.right + 6;
            top = anchor.top + anchor.height / 2 - h / 2;
        } else {   // opened from the status bar with no bubble showing
            left = window.innerWidth - w - 18; top = floor - h - 12;
        }
        panel.style.left = clamp(left, 12, window.innerWidth - w - 12) + 'px';
        panel.style.top = clamp(top, 12, floor - h - 12) + 'px';
        panel.style.right = 'auto'; panel.style.bottom = 'auto';
    }
    function openPanel() {
        hidePeek();
        panel.hidden = false; back.hidden = !phone();
        btn.setAttribute('aria-expanded', 'true');
        muteLabel(); placePanel();
        setTimeout(function () { var f = panel.querySelector('.edt-act-go') || $('edt_act_close'); if (f) { f.focus(); } }, 30);
        poll(true);
    }
    function closePanel(focusBack) {
        if (panel.hidden) { return; }
        panel.hidden = true; back.hidden = true;
        btn.setAttribute('aria-expanded', 'false');
        if (focusBack !== false && !root.hidden) { btn.focus(); }
    }
    $('edt_act_close').addEventListener('click', function () { closePanel(); });
    back.addEventListener('click', function () { closePanel(false); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !panel.hidden) { closePanel(); } });
    document.addEventListener('pointerdown', function (e) {
        if (panel.hidden || panel.contains(e.target) || root.contains(e.target)) { return; }
        if (e.target.closest && e.target.closest('[data-edt-act-toggle]')) { return; }
        closePanel(false);
    }, true);
    // A click in the screen of a workspace tab never reaches this window; it only takes the focus there.
    window.addEventListener('blur', function () {
        if (!panel.hidden && document.activeElement && document.activeElement.tagName === 'IFRAME') { closePanel(false); }
    });
    document.addEventListener('click', function (e) {
        var t = e.target.closest && e.target.closest('[data-edt-act-toggle]');
        if (t) { e.preventDefault(); window.edutrustActivity.toggle(); }
    });
    // A link in the bubble. In the workspace it opens in a tab of its own, as one from the menu does,
    // whatever is on screen (shell.js goes by where a link stands); the page stays, so the panel closes.
    panel.addEventListener('click', function (e) {
        var a = e.target.closest && e.target.closest('a[href]');
        if (!a || e.defaultPrevented || a.target || a.hasAttribute('data-edt-task') || e.button || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) { return; }
        var bar = $('status-bar');
        if (window.EDUTRUST_DESK && bar) {
            e.preventDefault(); e.stopPropagation();
            closePanel(false);
            var go = document.createElement('a');
            go.href = a.href; go.hidden = true;
            bar.appendChild(go); go.click(); go.remove();
        }
    });

    /* ---------------------------------------------------------- the list */
    var GROUPS = ['now', 'unfinished', 'progress', 'remind'];
    var items = [], lastData = null;
    var today = function () { var d = new Date(); return d.getFullYear() + '-' + (d.getMonth() + 1) + '-' + d.getDate(); };
    var snoozed = function () { try { var m = JSON.parse(ls.get(K('later')) || '{}'); return m && typeof m === 'object' ? m : {}; } catch (e) { return {}; } };

    function rowHtml(it) {
        var act = it.url ? '<a class="edt-act-go" href="' + esc(it.url) + '">' + esc(it.label || '›') + '</a>' : '';
        // a line with a quick task on this page opens it in the bubble (activity-tasks.js); the link stays the way there otherwise
        if (it.task && C.tasks && C.tasks[it.task]) {
            act = '<a class="edt-act-go" href="' + esc(it.url || '#') + '" data-edt-task="' + esc(it.task) + '">' + esc(it.label || '›') + '</a>';
        }
        if (it.snooze) {
            act = '<span class="edt-act-acts">' + act + '<button type="button" class="edt-act-later" data-later="' + esc(it.key) + '" title="' + esc(L.later_title) + '">' + esc(L.later) + '</button></span>';
        }
        return '<div class="edt-act-row edt-g-' + esc(it.group) + '" data-key="' + esc(it.key) + '">'
            + '<span class="edt-act-ic" style="background:' + esc(it.color) + '22;color:' + esc(it.color) + '">' + icon(esc(it.icon)) + '</span>'
            + '<span class="edt-act-tx"><b>' + esc(it.title) + '</b><small>' + esc(it.sub) + '</small></span>'
            + act + '</div>';
    }
    list.addEventListener('click', function (e) {
        var l = e.target.closest('button.edt-act-later');
        if (!l) { return; }
        var m = snoozed(), t = today();
        Object.keys(m).forEach(function (k) { if (m[k] !== t) { delete m[k]; } });
        m[l.getAttribute('data-later')] = t;
        ls.set(K('later'), JSON.stringify(m));
        render(lastData);
    });

    // what needs the person was seen at which count: something new, or a count that grew, chimes
    var seen = ss.get(K('seen'), null), peekTimer = null;
    function hidePeek() { clearTimeout(peekTimer); peek.hidden = true; }
    function showPeek(it) {
        if (!panel.hidden || root.hidden) { return; }
        peek.querySelector('b').textContent = it.peek || L.peek;
        peek.querySelector('span').textContent = it.title;
        peek.hidden = false;
        clearTimeout(peekTimer); peekTimer = setTimeout(hidePeek, PEEK_MS);
    }
    peek.addEventListener('click', function () { hidePeek(); openPanel(); });

    function render(d) {
        if (!d || d.on === false) { return; }
        if (d.pending) { root.hidden = false; return; }   // the list is on its way: nothing to say yet, and nothing counts as seen
        lastData = d;
        var later = snoozed(), t = today();
        items = (d.items || []).filter(function (it) { return !(it.snooze && later[it.key] === t); });
        var now = items.filter(function (it) { return it.group === 'now'; });
        var n = now.length, total = items.length;
        root.hidden = false;
        root.classList.toggle('edt-act-hot', n > 0);
        badge.hidden = total === 0;
        badge.textContent = n > 0 ? n : total;
        badge.classList.toggle('hot', n > 0);
        root.setAttribute('data-needs', String(n)); root.setAttribute('data-total', String(total));
        btn.setAttribute('aria-label', L.btn + (n > 0 ? ' · ' + fill(L.btn_needs, { n: n }) : (total ? ' · ' + fill(L.btn_total, { n: total }) : '')));

        if (!total) {
            list.innerHTML = '<div class="edt-act-empty">' + icon('check') + esc(L.empty) + '</div>';
        } else {
            var html = '';
            GROUPS.forEach(function (g) {
                var rows = '';
                items.forEach(function (it) { if (it.group === g) { rows += rowHtml(it); } });
                if (rows) { html += '<div class="edt-act-g edt-g-' + g + '">' + esc(L['g_' + g]) + '</div>' + rows; }
            });
            list.innerHTML = html;
        }
        if (!panel.hidden) { placePanel(); }

        var marks = {};
        now.forEach(function (it) { marks[it.key] = it.n || 1; });
        if (seen !== null) {   // the first look of this tab only notes what is there
            var fresh = now.filter(function (it) { return seen[it.key] === undefined || (it.n || 1) > seen[it.key]; });
            if (fresh.length) { chime(); showPeek(fresh[0]); }
            else if (n && Date.now() - lastChime > REMIND_MS) { chime(); }
        }
        seen = marks; ss.set(K('seen'), marks);
        titleFlash(n);
        var sb = $('sb-activity');
        if (sb) { sb.hidden = false; sb.textContent = L.btn + (n > 0 ? ' · ' + fill(L.btn_needs, { n: n }) : (total ? ' · ' + total : '')); sb.classList.toggle('edt-sb-hot', n > 0); }
        try { document.dispatchEvent(new CustomEvent('edutrust:activity', { detail: { needs: n, total: total } })); } catch (e) { /* old browser */ }
    }

    // the server says how often; a failed or stalled request waits longer each time (up to two minutes)
    var inflight = false, lastPoll = Date.now(), every = Math.max(10000, ((C.data && C.data.poll) || 30) * 1000), fails = 0;
    function gap() { return fails ? Math.min(every * Math.pow(2, fails), 120000) : every; }
    var again = false;
    function poll(force, fresh) {
        if (inflight) { again = again || !!fresh; return; }   // one is on its way: the fresh one follows it
        if (document.hidden && !fresh) { return; }
        if (!force && Date.now() - lastPoll < gap()) { return; }
        inflight = true; lastPoll = Date.now();
        var x = new XMLHttpRequest();
        x.open('GET', C.list + (fresh ? '?fresh=1' : ''));
        x.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
        x.setRequestHeader('Accept', 'application/json');
        x.timeout = 20000;
        x.onload = function () {
            inflight = false;
            if (again) { again = false; poll(true, true); return; }
            if (x.status !== 200) { fails++; return; }
            try {
                var data = JSON.parse(x.responseText);
                fails = 0;
                if (data && data.poll) { every = Math.max(10000, data.poll * 1000); }
                render(data);
            } catch (e) { fails++; /* not JSON: signed out */ }
        };
        x.onerror = x.ontimeout = function () { inflight = false; fails++; };
        x.send();
    }

    window.edutrustActivity = {
        open: function () { if (panel.hidden) { openPanel(); } },
        toggle: function () { if (panel.hidden) { openPanel(); } else { closePanel(false); } },
        refresh: function () { poll(true, true); },   // after something was done: not the answer kept for the open tabs
        ask: function (q) { if (window.edutrustAsk) { window.edutrustAsk(q); } },
        // for the quick tasks (activity-tasks.js): the panel, its placing and its title (null puts it back)
        panel: {
            el: panel,
            place: function () { if (!panel.hidden) { placePanel(); } },
            title: function (t) { $('edt_act_title').textContent = t || L.title; }
        }
    };

    place();
    render(C.data);
    if (C.data && C.data.pending) { setTimeout(function () { poll(true); }, 50); }   // not in the cache: fetch it now
    setInterval(function () { poll(); }, 1000);   // checks every second; asks only when gap() has passed
    document.addEventListener('visibilitychange', function () { if (!document.hidden) { poll(true); } });

    /* ---------------------------------------------------------- Ask */
    if (!C.ask || !$('edt_ask_view')) { return; }
    var view = $('edt_ask_view'), msgs = $('edt_ask_msgs'), form = $('edt_ask_form'), q = $('edt_ask_q'), send = $('edt_ask_send');
    var title = $('edt_act_title'), title0 = title.textContent;
    var CHAT = K('ask'), busy = false, chat = ss.get(CHAT, []) || [];
    var save = function () { ss.set(CHAT, chat.slice(-20)); };
    var scroll = function () { msgs.scrollTop = msgs.scrollHeight; };
    function setLeft(n) { if (typeof n === 'number') { $('edt_ask_left').textContent = fill(L.left, { n: n }); } }
    setLeft(C.left);
    function bubble(m) {
        var el = document.createElement('div');
        el.className = 'edt-ask-m ' + m.role + (m.err ? ' err' : '');
        if (m.role === 'me' || m.err) { el.textContent = m.text; } else { el.innerHTML = m.html; }   // html: escaped on the server
        if (m.links && m.links.length) {
            var ln = document.createElement('div'); ln.className = 'edt-ask-links';
            m.links.forEach(function (l) { var a = document.createElement('a'); a.href = l[1]; a.textContent = l[0] + ' →'; ln.appendChild(a); });
            el.appendChild(ln);
        }
        msgs.appendChild(el);
        if (m.follow && m.follow.length) {
            var f = document.createElement('div'); f.className = 'edt-ask-sugg edt-ask-follow';
            m.follow.forEach(function (t) { var b = document.createElement('button'); b.type = 'button'; b.className = 'edt-ask-chip'; b.textContent = t; f.appendChild(b); });
            msgs.appendChild(f);
        }
    }
    function draw() {
        [].slice.call(msgs.querySelectorAll('.edt-ask-m, .edt-ask-follow')).forEach(function (x) { x.remove(); });
        $('edt_ask_sugg').hidden = chat.length > 0;
        msgs.querySelector('.edt-ask-intro').hidden = chat.length > 0;
        chat.forEach(bubble);
        scroll();
    }
    function show() { panel.classList.add('edt-ask-on'); view.hidden = false; title.textContent = L.ask_title; draw(); placePanel(); setTimeout(function () { q.focus(); }, 30); }
    function hide() { panel.classList.remove('edt-ask-on'); view.hidden = true; title.textContent = title0; placePanel(); }
    function ask(text) {
        text = (text || '').trim();
        if (!text || busy) { return; }
        busy = true; send.disabled = true;
        chat.push({ role: 'me', text: text }); save(); draw();
        var wait = document.createElement('div'); wait.className = 'edt-ask-m ai';
        wait.innerHTML = '<span class="edt-ask-dots"><i></i><i></i><i></i></span> ' + esc(L.thinking);
        msgs.appendChild(wait); scroll();
        var history = [];
        for (var k = 0; k < chat.length - 1; k++) {
            if (chat[k].role === 'me' && chat[k + 1] && chat[k + 1].role === 'ai' && !chat[k + 1].err) { history.push({ q: chat[k].text, a: chat[k + 1].text }); }
        }
        var x = new XMLHttpRequest();
        x.open('POST', C.ask);
        x.setRequestHeader('Content-Type', 'application/json');
        x.setRequestHeader('Accept', 'application/json');
        x.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
        var tok = document.querySelector('meta[name="csrf-token"]');
        if (tok) { x.setRequestHeader('X-CSRF-TOKEN', tok.getAttribute('content')); }
        x.timeout = 60000;
        var done = function (r) {
            busy = false; send.disabled = false;
            if (wait.parentNode) { wait.remove(); }
            if (r && r.ok) { chat.push({ role: 'ai', html: r.html, text: r.text, links: r.links || [], follow: r.follow_up || [] }); }
            else { chat.push({ role: 'ai', err: true, text: (r && r.message) || L.network }); }
            if (r) { setLeft(r.left); }
            save(); draw();
        };
        x.onload = function () { var r = null; try { r = JSON.parse(x.responseText); } catch (e) { /* not JSON */ } done(r); };
        x.onerror = x.ontimeout = function () { done(null); };
        x.send(JSON.stringify({ question: text, page: document.title, history: history.slice(-3) }));
    }
    $('edt_ask_open').addEventListener('click', show);
    $('edt_ask_back').addEventListener('click', hide);
    $('edt_ask_new').addEventListener('click', function () { chat = []; save(); draw(); q.focus(); });
    form.addEventListener('submit', function (e) { e.preventDefault(); var t = q.value; q.value = ''; ask(t); });
    q.addEventListener('keydown', function (e) { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); form.dispatchEvent(new Event('submit', { cancelable: true })); } });
    msgs.addEventListener('click', function (e) { var c = e.target.closest && e.target.closest('.edt-ask-chip'); if (c) { ask(c.textContent); } });
    window.edutrustAsk = function (text) { if (panel.hidden) { openPanel(); } if (window.edutrustTasks) { window.edutrustTasks.close(); } show(); if (text) { ask(text); } };
    window.edutrustActivity.hideAsk = function () { if (!view.hidden) { hide(); } };
})();
