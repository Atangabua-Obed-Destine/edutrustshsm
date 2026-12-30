{{--
    The "Send on WhatsApp" window: one for the page, opened by any button with
    data-wa (partials/whatsapp-button).

    It shows who the message is for, their numbers, and every word of it. The
    person reading may change the words, then opens WhatsApp with the message
    ready and presses Send there: nothing leaves from here by itself.

    It leans on nothing but itself, because the printed fee receipt, which has
    neither the layout nor its styles, carries it too.
--}}
@once
@auth('web')
<style>
.wa-ico{display:inline-block;vertical-align:-.125em}
.wa-back{position:fixed;inset:0;z-index:10050;background:rgba(15,23,42,.5);display:flex;align-items:center;justify-content:center;padding:16px}
.wa-back[hidden]{display:none}
.wa-win{background:#fff;color:#1f2a44;width:100%;max-width:500px;max-height:calc(100vh - 32px);max-height:calc(100dvh - 32px);border-radius:12px;display:flex;flex-direction:column;box-shadow:0 18px 50px rgba(15,23,42,.3);font:14px/1.5 'Segoe UI',Roboto,Arial,sans-serif;text-align:left;white-space:normal}
.wa-win *{box-sizing:border-box}
.wa-head{display:flex;align-items:center;gap:10px;padding:14px 16px;border-bottom:1px solid #e5eaf1}
.wa-head .wa-ico{color:#128c4b;font-size:22px;flex:none}
.wa-head h2{font-size:16px;font-weight:600;margin:0;flex:1;color:inherit}
.wa-x{border:0;background:none;font-size:24px;line-height:1;width:44px;height:44px;margin:-10px -10px -10px 0;color:#5b6780;cursor:pointer;border-radius:8px}
.wa-body{padding:14px 16px;overflow:auto}
.wa-body>*+*{margin-top:12px}
.wa-to{display:flex;flex-wrap:wrap;gap:8px 12px;align-items:flex-end}
.wa-to label{display:block;font-weight:600;flex:1 1 220px;min-width:0}
.wa-to label.small{flex:0 1 130px}
.wa-to select{display:block;width:100%;margin-top:4px;font:inherit;font-weight:400;min-height:42px;padding:8px 10px;border:1px solid #c5cedb;border-radius:8px;background:#fff;color:inherit;appearance:auto;-webkit-appearance:menulist}
.wa-lab{display:block;font-weight:600;margin-bottom:4px}
.wa-text{display:block;width:100%;min-height:200px;font:inherit;padding:10px 12px;border:1px solid #c5cedb;border-radius:8px;background:#f3faf5;color:inherit;resize:vertical}
.wa-hint{color:#5b6780;font-size:13px;margin-top:4px}
.wa-note{padding:9px 12px;border-radius:8px;background:#eef2f8}
.wa-note.warn{background:#fff4dc;color:#6b4700}
.wa-note.bad{background:#fdeaea;color:#8f1d1d}
.wa-note.ok{background:#e5f6ec;color:#0c5b32}
.wa-note a{color:inherit;text-decoration:underline;font-weight:600}
.wa-foot{display:flex;flex-wrap:wrap;gap:8px;justify-content:flex-end;padding:12px 16px;border-top:1px solid #e5eaf1}
.wa-foot:empty{display:none}
.wa-b{display:inline-flex;align-items:center;justify-content:center;gap:7px;min-height:44px;padding:8px 16px;border-radius:8px;border:1px solid #c5cedb;background:#fff;color:#1f2a44;font:inherit;font-weight:600;text-decoration:none;cursor:pointer}
.wa-b:hover{color:#1f2a44;background:#f3f6fa}
.wa-b.go,.wa-b.go:hover{background:#0f7a41;border-color:#0f7a41;color:#fff}
.wa-win :focus-visible{outline:3px solid #7db7ff;outline-offset:1px}
@media (max-width:575px){.wa-back{align-items:flex-end;padding:0}.wa-win{max-width:none;border-radius:14px 14px 0 0;max-height:92vh;max-height:92dvh}.wa-foot .wa-b{flex:1}.wa-text,.wa-to select{font-size:16px}}
@media print{.wa-back,[data-wa]{display:none!important}}
</style>
@include('partials.whatsapp-symbol')
<div class="wa-back" id="waBack" hidden>
    <div class="wa-win" role="dialog" aria-modal="true" aria-labelledby="waTitle">
        <div class="wa-head">@include('partials.whatsapp-icon')<h2 id="waTitle">{{ __('Send on WhatsApp') }}</h2><button type="button" class="wa-x" aria-label="{{ __('Close') }}">&times;</button></div>
        <div class="wa-body" aria-live="polite"></div>
        <div class="wa-foot"></div>
    </div>
</div>
<script>
(function () {
    var BASE = @js(url('admin/whatsapp/send')), TOKEN = @js(csrf_token());
    var T = {
        loading: @js(__('Writing the message…')),
        to: @js(__('To')),
        language: @js(__('Language')),
        message: @js(__('Message')),
        hint: @js(__('Read it before you send it. You can change the words here.')),
        open: @js(__('Open WhatsApp')),
        copy: @js(__('Copy the message')),
        copied: @js(__('Copied')),
        close: @js(__('Close')),
        again: @js(__('Try again')),
        nonumber: @js(__('There is no mobile number on this record that WhatsApp can use.')),
        correct: @js(__('Correct the number')),
        done: @js(__('WhatsApp has opened with the message ready. Press Send there: it is not sent until you do.')),
        practice: @js(__('Practice system: the numbers here are made up. WhatsApp opens without a number, so you can send the message to yourself.')),
        network: @js(__('The message could not be loaded. Check your connection and try again.')),
        signedout: @js(__('You have been signed out. Sign in again, then press the button once more.')),
        denied: @js(__('You do not have the right to send this message.')),
        empty: @js(__('The message is empty.'))
    };
    var back = document.getElementById('waBack'), win = back.querySelector('.wa-win'), body = back.querySelector('.wa-body'), foot = back.querySelector('.wa-foot');
    var from = null, turn = 0;

    function el(tag, cls, text) { var e = document.createElement(tag); if (cls) { e.className = cls; } if (text != null) { e.textContent = text; } return e; }
    function clear() { body.textContent = ''; foot.textContent = ''; }
    function note(text, kind) { var n = el('div', 'wa-note' + (kind ? ' ' + kind : ''), text); body.appendChild(n); return n; }
    function button(text, fn, go) { var b = el('button', 'wa-b' + (go ? ' go' : ''), text); b.type = 'button'; b.onclick = fn; foot.appendChild(b); return b; }
    function choice(text, small, options, value) {
        var lab = el('label', small ? 'small' : '', text), pick = el('select');
        options.forEach(function (o) { var e = el('option', '', o[1]); e.value = o[0]; pick.appendChild(e); });
        if (value != null) { pick.value = value; }
        lab.appendChild(pick);

        return [lab, pick];
    }

    function close() {
        turn++;
        back.hidden = true;
        clear();
        if (from && document.contains(from)) { from.focus(); }
        from = null;
    }

    function open(kind, id, language, keep) {
        var mine = ++turn;
        back.hidden = false;
        clear();
        note(T.loading);
        back.querySelector('.wa-x').focus();
        fetch(BASE + '/' + kind + '/' + id + (language ? '?language=' + language : ''), { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' })
            .then(function (r) {
                if (r.ok && !r.redirected) { return r.json(); }
                throw r.status === 401 || r.status === 419 || r.redirected ? T.signedout : (r.status === 403 ? T.denied : T.network);
            })
            .then(function (d) { if (mine === turn) { draw(kind, id, d, keep); } })
            .catch(function (e) {
                if (mine !== turn) { return; }
                clear();
                note(typeof e === 'string' ? e : T.network, 'bad');
                button(T.close, close);
                button(T.again, function () { open(kind, id, language, keep); }, true);
            });
    }

    function draw(kind, id, d, keep) {
        clear();
        var to = el('div', 'wa-to'), pick = null, lang = null, made;
        if (d.numbers.length) {
            made = choice(T.to, false, d.numbers.map(function (n) { return [n.value, n.label]; }), keep && d.numbers.some(function (n) { return n.value === keep; }) ? keep : null);
            pick = made[1];
            to.appendChild(made[0]);
        } else {
            to.appendChild(el('b', '', d.name || '—'));
        }
        if (d.rest) {
            made = choice(T.language, true, [['en', 'English'], ['fr', 'Français']], d.language);
            lang = made[1];
            to.appendChild(made[0]);
            lang.addEventListener('change', function () { open(kind, id, lang.value, pick && pick.value); });
        }
        body.appendChild(to);
        (d.warnings || []).forEach(function (w) { note(w, 'warn'); });

        if (!d.rest) {
            note(d.why || T.network);
            button(T.close, close, true).focus();
            return;
        }
        if (d.auto) { note(d.auto, 'warn'); }
        if (d.before) { note(d.before); }
        if (d.practice && d.numbers.length) { note(T.practice, 'warn'); }
        if (!d.numbers.length) {
            var n = note(T.nonumber + ' ', 'bad');
            if (d.edit_url) { var a = el('a', '', T.correct); a.href = d.edit_url; n.appendChild(a); }
        }

        // Whoever has the phone chosen is the one greeted.
        var hello = function () { var i = pick ? pick.selectedIndex : -1; return d.head + (i < 0 ? d.hello : d.numbers[i].hello); };
        var said = hello();
        var wrap = el('div'), lab = el('label', 'wa-lab', T.message), text = el('textarea', 'wa-text');
        text.id = 'waText'; lab.htmlFor = 'waText';
        text.value = said + d.rest; text.maxLength = 4000;
        wrap.appendChild(lab); wrap.appendChild(text); wrap.appendChild(el('div', 'wa-hint', T.hint));
        body.appendChild(wrap);
        text.style.height = Math.min(text.scrollHeight + 4, 380) + 'px';

        var copy = button(T.copy, function () {
            var ok = function () { copy.textContent = T.copied; setTimeout(function () { copy.textContent = T.copy; }, 2000); };
            var byHand = function () { text.focus(); text.select(); try { document.execCommand('copy') && ok(); } catch (e) {} };
            if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(text.value).then(ok, byHand); } else { byHand(); }
        });
        if (!pick) { return; }

        // A real link, so no browser takes it for a pop-up.
        var go = el('a', 'wa-b go', T.open);
        var aim = function () { go.href = 'https://wa.me/' + (d.practice ? '' : pick.value) + '?text=' + encodeURIComponent(text.value.trim()); };
        go.target = '_blank'; go.rel = 'noopener noreferrer';
        text.addEventListener('input', aim);
        pick.addEventListener('change', function () {
            if (text.value.indexOf(said) === 0) { text.value = hello() + text.value.slice(said.length); said = hello(); }
            aim();
        });
        aim();
        go.addEventListener('click', function (e) {
            if (!text.value.trim()) { e.preventDefault(); text.focus(); text.placeholder = T.empty; return; }
            aim();
            // Kept for the next person who looks; failing to keep it must not stop the message.
            try {
                fetch(BASE + '/' + kind + '/' + id, {
                    method: 'POST', keepalive: true, credentials: 'same-origin',
                    headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': TOKEN, 'X-Requested-With': 'XMLHttpRequest' },
                    body: JSON.stringify({ number: pick.value, text: text.value.trim(), language: d.language })
                }).catch(function () {});
            } catch (x) {}
            setTimeout(function () {
                if (back.hidden || body.querySelector('.wa-note.ok')) { return; }
                body.insertBefore(el('div', 'wa-note ok', T.done), body.children[1] || null);
                body.scrollTop = 0;
            }, 300);
        });
        foot.appendChild(go);
        go.focus();
    }

    document.addEventListener('click', function (e) {
        var b = e.target.closest ? e.target.closest('[data-wa]') : null;
        if (b) { e.preventDefault(); from = b; open(b.getAttribute('data-wa'), b.getAttribute('data-wa-id')); return; }
        if (e.target === back || (e.target.closest && e.target.closest('.wa-x'))) { close(); }
    });
    document.addEventListener('keydown', function (e) {
        if (back.hidden) { return; }
        if (e.key === 'Escape') { e.stopPropagation(); close(); return; }
        if (e.key === 'Tab') {
            var all = Array.prototype.filter.call(win.querySelectorAll('button,a[href],select,textarea'), function (x) { return x.offsetParent !== null; });
            if (!all.length) { return; }
            var first = all[0], last = all[all.length - 1];
            if (!win.contains(document.activeElement)) { e.preventDefault(); first.focus(); }
            else if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
            else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
        }
    }, true);
})();
</script>
@endauth
@endonce
