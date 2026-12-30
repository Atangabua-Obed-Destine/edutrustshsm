/*
 * Quick tasks in the activity bubble (App\Services\Activity\Tasks): a few guided steps inside the
 * panel, each ending on a check screen that is ticked before anything is saved; each saves through
 * the system's own code on the server. Ported from paxhitestbed.
 *
 * Config in window.EDUTRUST_ACT: tasks {key: {title, icon, url}}, TL (words), currency.
 * Needs activity-bubble.js first (window.edutrustActivity.panel). window.edutrustTasks.open(key)
 * opens one; any element with data-edt-task="key" in the panel does too.
 */
(function () {
    'use strict';
    var C = window.EDUTRUST_ACT, A = window.edutrustActivity;
    if (!C || !C.tasks || !A || !A.panel || !document.getElementById('edt_task_view')) { return; }

    var $ = function (id) { return document.getElementById(id); };
    var T = C.TL || {}, P = A.panel, panel = P.el;
    var view = $('edt_task_view'), body = $('edt_task_body'), stepEl = $('edt_task_step'), prog = $('edt_task_prog');
    var nav = $('edt_task_nav'), prevB = $('edt_task_prev'), nextB = $('edt_task_next');
    var esc = function (s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); };
    var icon = function (n) { return '<svg class="edt-i" aria-hidden="true"><use href="#edt-i-' + n + '"/></svg>'; };
    var fill = function (t, o) { return String(t || '').replace(/:(\w+)/g, function (m, k) { return o[k] !== undefined ? o[k] : m; }); };
    // 25 000, 25,000 and 25.000 are all twenty-five thousand: nobody types a thousandth of a franc.
    var num = function (v) {
        var s = String(v == null ? '' : v).replace(/[\s\u00a0\u202f]/g, '');
        s = /^\d{1,3}([.,]\d{3})+$/.test(s) ? s.replace(/[.,]/g, '') : s.replace(',', '.');
        return /^\d+(\.\d+)?$/.test(s) ? parseFloat(s) : 0;
    };
    // As the rest of the system writes money: 125 000 FCFA.
    var money = function (n) {
        n = Math.round((Number(n) || 0) * 100) / 100;
        var p = String(Math.abs(n)).split('.');
        return (n < 0 ? '-' : '') + p[0].replace(/\B(?=(\d{3})+$)/g, '\u00a0') + (p[1] ? '.' + p[1] : '') + '\u00a0' + (C.currency || '');
    };
    var day = function (iso) { var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(iso || ''); return m ? m[3] + '/' + m[2] + '/' + m[1] : iso; };
    var K = function (k) { return 'edt_task_' + C.portal + '_' + C.me + '_' + k; };
    var ls = { get: function (k) { try { return localStorage.getItem(K(k)); } catch (e) { return null; } }, set: function (k, v) { try { localStorage.setItem(K(k), v); } catch (e) { /* private mode */ } } };
    var by = function (list, key, value) { return list.filter(function (o) { return String(o[key]) === String(value); })[0]; };

    /* ---------------------------------------------------------- server */
    function http(method, url, data, done) {
        var x = new XMLHttpRequest();
        x.open(method, url);
        x.setRequestHeader('Accept', 'application/json');
        x.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
        var tok = document.querySelector('meta[name="csrf-token"]');
        if (tok) { x.setRequestHeader('X-CSRF-TOKEN', tok.getAttribute('content')); }
        var isForm = data instanceof FormData;
        if (data && !isForm) { x.setRequestHeader('Content-Type', 'application/json'); }
        x.timeout = 60000;
        x.onload = function () {
            var r = null;
            try { r = JSON.parse(x.responseText); } catch (e) { /* not JSON: signed out, or a page */ }
            if (x.status >= 200 && x.status < 300 && r) { return done(null, r, x.status); }
            var errs = r && r.errors ? Object.keys(r.errors).map(function (k) { return r.errors[k]; }) : [];
            done(x.status === 401 ? T.signed_out : (errs[0] && errs[0][0]) || (r && r.message) || T.network, r || {}, x.status);
        };
        x.onerror = x.ontimeout = function () { done(T.network, {}, 0); };
        x.send(data ? (isForm ? data : JSON.stringify(data)) : null);
    }
    var get = function (url, done) { http('GET', url, null, done); };
    var withQuery = function (url, q) {
        return url + '?' + Object.keys(q).map(function (k) { return encodeURIComponent(k) + '=' + encodeURIComponent(q[k]); }).join('&');
    };

    /* ---------------------------------------------------------- the frame */
    var cur = null;
    function screen(o) {
        if (!cur) { return; }
        stepEl.textContent = o.name || '';
        prog.innerHTML = '';
        if (o.of) {
            for (var i = 1; i <= o.of; i++) { var d = document.createElement('i'); if (i <= o.n) { d.className = 'on'; } prog.appendChild(d); }
            prog.setAttribute('role', 'img');
            prog.setAttribute('aria-label', fill(T.step, { n: o.n, t: o.of }));
        }
        prog.hidden = !o.of;
        body.innerHTML = o.html || '';
        body.scrollTop = 0;
        body.onclick = o.click || null; body.oninput = o.input || null; body.onchange = o.change || null;
        prevB.hidden = !o.back; nextB.hidden = !o.next;
        prevB.textContent = (o.back && o.back.label) || T.back;
        prevB.className = 'edt-task-btn' + (o.back && o.back.danger ? ' danger' : '');
        nextB.textContent = (o.next && o.next.label) || T.next;
        nextB.className = 'edt-task-btn go' + (o.next && o.next.danger ? ' danger' : '');
        nextB.disabled = !!(o.next && o.next.disabled);
        prevB.disabled = false;
        prevB.onclick = o.back ? function () { o.back.fn(); } : null;
        nextB.onclick = o.next ? function () { if (!nextB.disabled) { o.next.fn(); } } : null;
        nav.hidden = !o.back && !o.next;
        P.place();
        if (o.focus) { var f = body.querySelector(o.focus); if (f) { setTimeout(function () { f.focus(); }, 30); } }
    }
    function busy() { screen({ name: stepEl.textContent, html: '<div class="edt-task-wait"><span class="edt-ask-dots"><i></i><i></i><i></i></span> ' + esc(T.loading) + '</div>' }); }
    function saving() { nextB.disabled = prevB.disabled = true; nextB.textContent = T.saving; }
    function failed(msg, retry) {
        screen({ name: '', html: note(msg || T.network), next: retry ? { label: T.again, fn: retry } : null });
    }
    var note = function (msg, kind) { return msg ? '<div class="edt-task-msg ' + (kind || 'err') + '" role="' + (kind ? 'status' : 'alert') + '">' + esc(msg) + '</div>' : ''; };
    function setError(msg) {
        var box = body.querySelector('.edt-task-err');
        if (box) { box.innerHTML = note(msg); if (msg) { box.scrollIntoView({ block: 'nearest' }); } }
    }
    // An answer that comes back after the person has gone elsewhere in the bubble is dropped.
    var still = function (t, fn) { return function () { if (cur === t) { fn.apply(null, arguments); } }; };

    function open(key) {
        var def = DEFS[key], cfg = C.tasks[key];
        if (!def || !cfg) { return false; }
        if (A.hideAsk) { A.hideAsk(); }
        A.open();
        panel.classList.add('edt-task-on');
        view.hidden = false;
        P.title(cfg.title);
        cur = { key: key, cfg: cfg, s: {} };
        def(cur);
        return true;
    }
    function close() {
        if (!cur) { return; }
        panel.classList.remove('edt-task-on');
        view.hidden = true; cur = null; body.innerHTML = '';
        P.title(null); A.refresh(); P.place();
    }
    $('edt_task_back0').addEventListener('click', close);
    panel.addEventListener('click', function (e) {
        var t = e.target.closest && e.target.closest('[data-edt-task]');
        if (t && C.tasks[t.getAttribute('data-edt-task')]) { e.preventDefault(); open(t.getAttribute('data-edt-task')); }
    });
    window.edutrustTasks = { open: open, close: close };

    // a field group: label, the control, optional help
    var field = function (label, control, help, opt) {
        return '<label class="edt-f"><span>' + esc(label) + (opt ? ' <em>(' + esc(T.optional) + ')</em>' : '') + '</span>' + control + (help ? '<small>' + esc(help) + '</small>' : '') + '</label>';
    };
    var options = function (list, value, labelKey, valueKey, empty) {
        var h = '<option value="">' + esc(empty) + '</option>';
        list.forEach(function (o) { var v = String(o[valueKey]); h += '<option value="' + esc(v) + '"' + (String(value) === v ? ' selected' : '') + '>' + esc(o[labelKey]) + '</option>'; });
        return h;
    };
    var tick = function (attrs, text, on) {
        return '<label class="edt-task-tick"><input type="checkbox" ' + attrs + (on ? ' checked' : '') + '><span>' + esc(text) + '</span></label>';
    };
    var sub = function (list) { return list.filter(Boolean).join(' · '); };
    var facts = function (lines) {
        return '<dl class="edt-dl">' + lines.filter(function (l) { return l[1]; }).map(function (l) { return '<dt>' + esc(l[0]) + '</dt><dd>' + esc(l[1]) + '</dd>'; }).join('') + '</dl>';
    };
    var reading = function (ids) { ids.forEach(function (p) { var el = body.querySelector('#' + p[0]); if (el) { p[1][p[2]] = el.value; } }); };

    /*
     * What only a person can say yes to: this reference was used before, this is more than is owed,
     * this is cash and that is a bank. Asked by the server when the save would need it; answered by
     * a tick on the check screen, and sent again with it.
     */
    var QUESTIONS = ['reference_checked', 'place_checked', 'accept_credit'];
    function asked(r, into) {
        var found = false;
        QUESTIONS.forEach(function (k) { if (r && r.errors && r.errors[k]) { into[k] = r.errors[k][0]; found = true; } });
        return found;
    }
    var questions = function (list, yes, words) {
        return QUESTIONS.filter(function (k) { return list[k]; }).map(function (k) {
            return '<div class="edt-ask-q">' + esc(list[k]) + tick('data-yes="' + k + '"', words[k] || T['q_' + k], yes[k]) + '</div>';
        }).join('');
    };
    var allTicked = function () { return [].slice.call(body.querySelectorAll('.edt-task-tick input')).every(function (i) { return i.checked; }); };
    var ticked = function (yes) {
        [].slice.call(body.querySelectorAll('[data-yes]')).forEach(function (i) { yes[i.getAttribute('data-yes')] = i.checked; });
        nextB.disabled = !allTicked();
    };
    var answers = function (yes, into) { QUESTIONS.forEach(function (k) { into[k] = yes[k] ? 1 : 0; }); return into; };

    var DEFS = {};

    /* ======================================================== Receive a fee payment */
    DEFS.payment = function (t) {
        var s = t.s, U = t.cfg.url, OF = 3, timer = null, spreadTimer = null, seq = 0, find = 0;
        s.account = ls.get('account') || '';
        s.method = ls.get('method') || '';

        function who(q) {
            s.q = q || '';
            busy();
            get(withQuery(U.students, { q: s.q }), still(t, function (err, r) {
                if (err) { return failed(err, function () { who(s.q); }); }
                s.choices = r;
                drawWho(r.students);
            }));
        }
        function drawWho(list) {
            screen({
                name: T.p_who, n: 1, of: OF,
                html: '<div class="edt-search">' + icon('search') + '<input type="search" id="edt_p_q" placeholder="' + esc(T.p_search) + '" aria-label="' + esc(T.p_search) + '" value="' + esc(s.q) + '" autocomplete="off"></div><div id="edt_p_list"></div>',
                focus: '#edt_p_q',
                input: function (e) {
                    if (e.target.id !== 'edt_p_q') { return; }
                    clearTimeout(timer);
                    var v = e.target.value, my = ++find;
                    timer = setTimeout(function () {
                        get(withQuery(U.students, { q: v }), still(t, function (err, r) {
                            if (my !== find || !body.querySelector('#edt_p_list')) { return; }   // typed on since, or picked
                            if (err) { body.querySelector('#edt_p_list').innerHTML = note(err); return; }
                            s.q = v; found(r.students);
                        }));
                    }, 300);
                },
                click: function (e) { var b = e.target.closest('.edt-pick'); if (b) { find++; student(b.getAttribute('data-id')); } }
            });
            found(list);
        }
        function found(list) {
            body.querySelector('#edt_p_list').innerHTML = '<div class="edt-task-h">' + esc(s.q ? T.p_found : T.p_most) + '</div>' + (list.map(function (st) {
                return '<button type="button" class="edt-pick" data-id="' + st.id + '"><b>' + esc(st.name) + '</b><span class="edt-pick-r' + (st.owed > 0 ? ' due' : '') + '">'
                    + esc(st.owed > 0 ? money(st.owed) : T.p_nothing) + '</span><small>' + esc(sub([st.matricule, st.class])) + '</small></button>';
            }).join('') || '<div class="edt-task-msg">' + esc(T.p_none) + '</div>');
            P.place();
        }

        function student(id) {
            busy();
            get(U.student.replace('__ID__', id), still(t, function (err, r) {
                if (err) { return failed(err, function () { student(id); }); }
                s.data = r; s.feeId = r.suggest; s.amount = ''; s.spread = null; s.spreadErr = null; s.credit = false;
                s.ask = {}; s.yes = {}; s.ref = ''; s.payer = ''; s.note = ''; s.date = s.choices.today;
                // One key for this payment, however often its button is pressed: the server answers
                // the second press with the receipt the first one made.
                s.key = 'bubble-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 12);
                if (!by(s.choices.methods, 'value', s.method)) { s.method = ''; }
                if (!by(s.choices.accounts, 'id', s.account)) { s.account = ''; }
                pay();
            }));
        }

        function pay(msg) {
            var d = s.data, st = d.student, fee = by(d.fees, 'id', s.feeId);
            var head = '<div class="edt-card"><b>' + esc(st.name) + '</b><small>' + esc(sub([st.matricule, st.class])) + '</small>'
                + (d.owed > 0 ? '<span class="edt-card-r">' + esc(fill(T.p_owed_total, { amount: money(d.owed) })) + '</span>' : '') + '</div>' + note(d.waiting, 'warn');
            var back = { fn: function () { who(s.q); } };
            if (!d.fees.length) {
                return screen({ name: T.p_pay, n: 2, of: OF, html: head + '<div class="edt-task-msg">' + esc(T.p_nothing_owed) + '</div>', back: back });
            }
            var fees = d.fees.map(function (f) {
                var on = String(f.id) === String(s.feeId);
                return '<label class="edt-opt' + (on ? ' on' : '') + (f.overdue ? ' late' : '') + '"><input type="radio" name="edt_p_fee" value="' + f.id + '"' + (on ? ' checked' : '') + '>'
                    + '<span><b>' + esc(f.title) + '</b><small>' + esc(sub([f.year, f.overdue ? T.overdue : (f.due ? fill(T.due, { date: f.due }) : '')])) + '</small></span><span class="edt-opt-r">' + esc(money(f.outstanding)) + '</span></label>';
            }).join('');
            var chips = '<button type="button" class="edt-chip" data-amount="' + (fee ? fee.outstanding : 0) + '">' + esc(T.p_all) + ': ' + esc(money(fee ? fee.outstanding : 0)) + '</button>'
                + (d.fees.length > 1 ? '<button type="button" class="edt-chip" data-amount="' + d.owed + '">' + esc(T.p_everything) + ': ' + esc(money(d.owed)) + '</button>' : '');
            screen({
                name: T.p_pay, n: 2, of: OF,
                html: head + '<div class="edt-task-h">' + esc(T.p_for) + '</div>' + fees
                    + '<div class="edt-row2">'
                    + field(T.p_amount, '<input type="text" inputmode="numeric" id="edt_p_amount" value="' + esc(s.amount) + '" autocomplete="off">')
                    + field(T.p_date, '<input type="date" id="edt_p_date" value="' + esc(s.date) + '" max="' + esc(s.choices.today) + '">')
                    + '</div><div class="edt-chips">' + chips + '</div>'
                    + '<div id="edt_p_spread"></div>'
                    + '<div class="edt-row2">'
                    + field(T.p_method, '<select id="edt_p_method">' + options(s.choices.methods, s.method, 'label', 'value', '—') + '</select>')
                    + (s.choices.accounts.length ? field(T.p_account, '<select id="edt_p_account">' + options(s.choices.accounts, s.account, 'title', 'id', T.p_account_pick) + '</select>') : '')
                    + '</div>'
                    + '<div id="edt_p_refbox"' + (s.method && s.method !== 'cash' ? '' : ' hidden') + '>' + field(T.p_ref, '<input type="text" id="edt_p_ref" maxlength="100" value="' + esc(s.ref) + '" autocomplete="off">', T.p_ref_help) + '</div>'
                    + '<div class="edt-row2">'
                    + field(T.p_payer, '<input type="text" id="edt_p_payer" maxlength="150" value="' + esc(s.payer) + '">', null, true)
                    + field(T.p_note, '<input type="text" id="edt_p_note" maxlength="500" value="' + esc(s.note) + '">', null, true)
                    + '</div>'
                    + '<div class="edt-task-err">' + note(msg) + '</div>',
                focus: s.amount ? null : '#edt_p_amount',
                back: back,
                next: { fn: toCheck },
                change: function (e) {
                    if (e.target.id === 'edt_p_lo') { s.credit = e.target.checked; return; }
                    keep();
                    if (e.target.name === 'edt_p_fee') { s.feeId = e.target.value; s.spread = null; s.credit = false; pay(); }
                    if (e.target.id === 'edt_p_method') { body.querySelector('#edt_p_refbox').hidden = !s.method || s.method === 'cash'; }
                },
                input: function (e) {
                    keep();
                    if (e.target.id === 'edt_p_amount') { s.credit = false; askSpread(); }
                },
                click: function (e) {
                    var c = e.target.closest('[data-amount]');
                    if (c) { body.querySelector('#edt_p_amount').value = c.getAttribute('data-amount'); keep(); s.credit = false; askSpread(); }
                }
            });
            drawSpread();
            if (num(s.amount) > 0 && !s.spread) { askSpread(); }
        }
        function keep() { reading([['edt_p_amount', s, 'amount'], ['edt_p_date', s, 'date'], ['edt_p_method', s, 'method'], ['edt_p_account', s, 'account'], ['edt_p_ref', s, 'ref'], ['edt_p_payer', s, 'payer'], ['edt_p_note', s, 'note']]); }
        function askSpread(then) {
            clearTimeout(spreadTimer);
            var amount = num(s.amount), my = ++seq;
            s.spread = null; s.spreadErr = null;
            if (amount <= 0 || !s.feeId) { drawSpread(); return; }
            spreadTimer = setTimeout(function () {
                get(withQuery(U.spread, { fee_id: s.feeId, amount: amount }), still(t, function (err, r) {
                    if (my !== seq) { return; }
                    s.spread = err ? null : r; s.spreadErr = err;
                    drawSpread();
                    if (then) { if (err) { setError(err); } else { then(); } }
                }));
            }, then ? 0 : 300);
        }
        function legsHtml(sp) {
            return sp.legs.length ? '<div class="edt-legs">' + sp.legs.map(function (l) {
                return '<div class="edt-leg"><span><b>' + esc(l.title) + '</b><small>' + esc(sub([l.year, l.after > 0.005 ? money(l.after) + ' ' + T.p_after : T.p_settled])) + '</small></span><span class="edt-leg-r">' + esc(money(l.applied)) + '</span></div>';
            }).join('') + '</div>' : '';
        }
        function drawSpread() {
            var box = body.querySelector('#edt_p_spread'), sp = s.spread;
            if (!box) { return; }
            box.innerHTML = !sp ? note(s.spreadErr) : '<div class="edt-task-h">' + esc(T.p_spread) + '</div>' + legsHtml(sp)
                + (sp.leftover > 0.005 ? '<div class="edt-ask-q">' + esc(fill(T.p_leftover, { amount: money(sp.leftover) })) + tick('id="edt_p_lo"', T.p_leftover_tick, s.credit) + '</div>' : '');
            P.place();
        }
        function toCheck() {
            keep();
            if (!s.feeId) { return setError(T.p_need_fee); }
            if (num(s.amount) <= 0) { return setError(T.need_amount); }
            if (!s.method) { return setError(T.need_method); }
            if (s.choices.accounts.length && !s.account) { return setError(T.p_need_account); }
            if (s.method !== 'cash' && !s.ref.trim()) { return setError(T.p_need_ref); }
            if (!s.spread || num(s.spread.amount) !== num(s.amount) || String(s.spread.fee_id) !== String(s.feeId)) { setError(''); return askSpread(toCheck); }
            if (s.spread.leftover > 0.005 && !s.credit) { return setError(T.p_need_credit); }
            ls.set('account', s.account || ''); ls.set('method', s.method);
            s.ask = {}; s.yes = {};
            check();
        }

        function check(msg) {
            var sp = s.spread, st = s.data.student;
            screen({
                name: T.p_check, n: 3, of: OF,
                html: '<div class="edt-sum"><small>' + esc(sub([st.name, st.matricule])) + '</small><b>' + esc(money(sp.amount)) + '</b></div>'
                    + legsHtml(sp)
                    + (sp.leftover > 0.005 ? note(fill(T.p_credit, { amount: money(sp.leftover) }), 'warn') : '')
                    + facts([[T.p_method, (by(s.choices.methods, 'value', s.method) || {}).label], [T.p_account, (by(s.choices.accounts, 'id', s.account) || {}).title],
                        [T.p_ref, s.method === 'cash' ? '' : s.ref], [T.p_date, day(s.date)], [T.p_payer, s.payer], [T.p_note, s.note]])
                    + questions(s.ask, s.yes, {})
                    + tick('id="edt_p_ok"', fill(T.p_check_tick, { amount: money(sp.amount), name: st.name }), false)
                    + '<div class="edt-task-err">' + note(msg) + '</div>',
                back: { fn: function () { pay(); } },
                next: { label: T.p_save, disabled: true, fn: save },
                change: function () { ticked(s.yes); }
            });
        }
        function save() {
            saving();
            var yes = { reference_checked: s.yes.reference_checked, place_checked: s.yes.place_checked, accept_credit: s.credit || s.yes.accept_credit };
            http('POST', U.save, answers(yes, {
                student_fee_id: s.feeId, amount: num(s.amount), payment_date: s.date, payment_method: s.method, transaction_ref: s.method === 'cash' ? null : s.ref.trim(),
                payment_account_id: s.account || null, payer_name: s.payer || null, notes: s.note || null, request_key: s.key,
                legs: s.spread.legs.map(function (l) { return { fee_id: l.fee_id, applied: l.applied }; }), checked: 1
            }), still(t, function (err, r) {
                if (!err) { return done(r); }
                if (r.changed && r.spread) { s.spread = r.spread; s.credit = false; return pay(err); }
                check(asked(r, s.ask) ? null : err);
            }));
        }
        function done(r) {
            A.refresh();
            screen({
                name: T.p_done,
                html: '<div class="edt-done">' + icon('check') + '<b>' + esc(r.message) + '</b><small>' + esc(r.receipt) + '</small>'
                    + (r.credit > 0.005 ? '<small>' + esc(fill(T.p_credit, { amount: money(r.credit) })) + '</small>' : '')
                    + '<small>' + esc(r.owed_now > 0.005 ? fill(T.p_owes_now, { amount: money(r.owed_now) }) : T.p_owes_none) + '</small></div>'
                    + (r.receipt_url ? '<a class="edt-task-big" href="' + esc(r.receipt_url) + '" target="_blank" rel="noopener">' + icon('print') + ' ' + esc(T.p_receipt) + '</a>' : ''),
                back: { label: T.close, fn: close },
                next: { label: T.p_another, fn: function () { who(''); } }
            });
        }

        who('');
    };

    /* ======================================================== Check parents' receipts */
    DEFS.receipts = function (t) {
        var s = t.s, U = t.cfg.url;
        s.account = ls.get('receipts_account') || '';
        var url = function (k, id) { return U[k].replace('__ID__', id); };

        function list() {
            busy();
            get(U.list, still(t, function (err, r) {
                if (err) { return failed(err, list); }
                s.queue = r.queue; s.accounts = r.accounts;
                if (!by(s.accounts, 'id', s.account)) { s.account = ''; }
                if (!s.queue.length) { return allDone(T.r_none); }
                one(0);
            }));
        }
        function allDone(text) {
            screen({ name: '', html: '<div class="edt-done">' + icon('check') + '<b>' + esc(text) + '</b></div>', next: { label: T.close, fn: close } });
        }
        function one(i, msg, kind) {
            s.i = i;
            var q = s.queue[i];
            if (!q) { return allDone(msg && kind ? msg + ' ' + T.r_done_all : T.r_done_all); }
            busy();
            get(url('one', q.id), still(t, function (err, r) {
                if (err) { return failed(err, function () { one(i); }); }
                if (!r.pending) { s.queue.splice(i, 1); return one(i, msg, kind); }
                s.r = r; s.ask = {}; s.yes = {};
                drawOne(msg, kind);
            }));
        }
        function fileHtml(f) {
            if (!f) { return '<div class="edt-task-msg">' + esc(T.r_nofile) + '</div>'; }
            if (!f.url) { return note(T.r_missing); }
            if (f.pdf) { return '<a class="edt-task-big" href="' + esc(f.url) + '" target="_blank" rel="noopener">' + icon('file') + ' ' + esc(T.r_open) + '</a>'; }
            return '<a class="edt-receipt-img" href="' + esc(f.url) + '" target="_blank" rel="noopener" title="' + esc(T.r_open) + '"><img src="' + esc(f.url) + '" alt="' + esc(T.r_file) + '"></a>';
        }
        function drawOne(msg, kind) {
            var r = s.r;
            screen({
                name: fill(T.r_of, { n: s.i + 1, t: s.queue.length }),
                html: (kind ? note(msg, kind) : '') + '<div class="edt-card"><b>' + esc(r.who) + '</b><small>' + esc(sub([r.ident, r.class])) + '</small></div>'
                    + '<div class="edt-sum"><small>' + esc(T.r_amount) + '</small><b>' + esc(money(r.amount)) + '</b></div>'
                    + r.warnings.map(function (w) { return note(w, 'warn'); }).join('')
                    + facts([[T.r_paid_on, r.paid_on], [T.r_method, r.method], [T.r_bank, r.bank], [T.r_ref, r.reference], [T.r_parent, r.parent], [T.r_sent, r.sent]])
                    + (r.note ? '<div class="edt-quote"><small>' + esc(T.r_note) + '</small>' + esc(r.note) + '</div>' : '')
                    + (r.lines.length ? '<div class="edt-task-h">' + esc(T.r_effect) + '</div><div class="edt-legs">' + r.lines.map(function (l) {
                        return '<div class="edt-leg"><span><b>' + esc(l.title) + '</b><small>' + esc(sub([l.year, fill(T.r_owes, { amount: money(l.owed) })])) + '</small></span><span class="edt-leg-r">' + esc(fill(T.r_then, { amount: money(l.after) })) + '</span></div>';
                    }).join('') + '</div>' : '')
                    + '<div class="edt-task-h">' + esc(T.r_file) + '</div>' + fileHtml(r.file)
                    + '<div class="edt-task-links"><button type="button" class="edt-task-link" id="edt_r_skip">' + esc(T.r_skip) + ' →</button><a class="edt-task-link" href="' + esc(r.screen) + '">' + esc(T.r_screen) + '</a></div>'
                    + '<div class="edt-task-err">' + (kind ? '' : note(msg)) + '</div>',
                back: r.may_refuse ? { label: T.r_refuse, danger: true, fn: refuse } : null,
                next: { label: T.r_approve, fn: function () { approve(); } },
                click: function (e) { if (e.target.id === 'edt_r_skip') { one(s.i + 1); } }
            });
            if (msg && !kind) { setError(msg); }
        }
        function approve(msg) {
            var r = s.r, later = {};
            // Known before the save: the line itself is what is ticked. The rest is asked as the server asks it.
            var known = QUESTIONS.filter(function (k) { return r.ask[k]; });
            QUESTIONS.forEach(function (k) { if (s.ask[k] && !r.ask[k]) { later[k] = s.ask[k]; } });
            var acc = by(s.accounts, 'id', s.account);
            screen({
                name: T.r_confirm,
                html: '<div class="edt-sum"><small>' + esc(r.who) + '</small><b>' + esc(money(r.amount)) + '</b></div>'
                    + (s.accounts.length ? field(T.r_account, '<select id="edt_r_account">' + options(s.accounts, s.account, 'title', 'id', T.p_account_pick) + '</select>') : '')
                    + known.map(function (k) { return tick('data-yes="' + k + '"', r.ask[k], s.yes[k]); }).join('')
                    + questions(later, s.yes, { reference_checked: T.r_ref_yes })
                    + (acc || !s.accounts.length ? tick('id="edt_r_ok"', acc ? fill(T.r_tick, { amount: money(r.amount), account: acc.title }) : fill(T.r_tick_noacc, { amount: money(r.amount) }), false) : '')
                    + '<div class="edt-task-err">' + note(msg) + '</div>',
                back: { fn: function () { drawOne(); } },
                next: { label: T.r_confirm, disabled: true, fn: function () {
                    saving();
                    ls.set('receipts_account', s.account || '');
                    http('POST', url('approve', r.id), answers(s.yes, { payment_account_id: s.account || null, checked: 1 }), still(t, function (err, res) {
                        if (err && asked(res, s.ask)) { return approve(); }
                        decided(err, res, approve);
                    }));
                } },
                change: function (e) {
                    // Another account: whether the money belongs there is asked anew, and so is the tick that names it.
                    if (e.target.id === 'edt_r_account') { s.account = e.target.value; delete s.ask.place_checked; delete s.yes.place_checked; return approve(); }
                    ticked(s.yes);
                    if (!body.querySelector('#edt_r_ok')) { nextB.disabled = true; }
                }
            });
        }
        function refuse(msg) {
            var r = s.r;
            screen({
                name: T.r_refuse,
                html: '<div class="edt-sum"><small>' + esc(r.who) + '</small><b>' + esc(money(r.amount)) + '</b></div>'
                    + '<div class="edt-task-h">' + esc(T.r_why) + '</div>'
                    + '<div class="edt-chips">' + T.r_reasons.map(function (x) { return '<button type="button" class="edt-chip" data-reason="' + esc(x) + '">' + esc(x) + '</button>'; }).join('') + '</div>'
                    + '<textarea id="edt_r_why" rows="3" maxlength="500" aria-label="' + esc(T.r_why) + '">' + esc(s.why || '') + '</textarea>'
                    + '<div class="edt-task-err">' + note(msg) + '</div>',
                focus: '#edt_r_why',
                back: { fn: function () { drawOne(); } },
                next: { label: T.r_refuse_go, danger: true, disabled: !s.why, fn: function () {
                    s.why = body.querySelector('#edt_r_why').value.trim();
                    if (!s.why) { return; }
                    saving();
                    http('POST', url('reject', r.id), { review_notes: s.why }, still(t, function (err, res) { decided(err, res, refuse); }));
                } },
                click: function (e) {
                    var c = e.target.closest('[data-reason]');
                    if (c) { var w = body.querySelector('#edt_r_why'); w.value = c.getAttribute('data-reason'); nextB.disabled = false; w.focus(); }
                },
                input: function (e) { nextB.disabled = !e.target.value.trim(); }
            });
        }
        function decided(err, res, again) {
            if (err) { return again(err); }
            s.why = '';
            s.queue.splice(s.i, 1);
            A.refresh();
            one(s.i < s.queue.length ? s.i : Math.max(0, s.queue.length - 1), res.message, 'ok');
        }

        list();
    };

    /* ======================================================== Parents: send a payment receipt */
    DEFS.receipt = function (t) {
        var s = t.s, U = t.cfg.url, OF = 3, MAX = 5 * 1024 * 1024;

        function which(msg) {
            busy();
            get(U.setup, still(t, function (err, r) {
                if (err) { return failed(err, which); }
                s.setup = r;
                var several = r.fees.some(function (f) { return f.child_id !== r.fees[0].child_id; }), child = null;
                var fees = r.fees.map(function (f) {
                    var h = several && f.child_id !== child ? '<div class="edt-task-h">' + esc(f.child) + '</div>' : '';
                    child = f.child_id;
                    if (f.pending_url) {
                        return h + '<div class="edt-opt off"><span><b>' + esc(f.title) + '</b><small>' + esc(T.s_pending) + '</small></span><a class="edt-task-link" href="' + esc(f.pending_url) + '">' + esc(T.s_see) + '</a></div>';
                    }
                    return h + '<button type="button" class="edt-opt' + (f.overdue ? ' late' : '') + '" data-fee="' + f.id + '"><span><b>' + esc(f.title) + '</b><small>' + esc(sub([f.year, f.overdue ? T.overdue : (f.due ? fill(T.due, { date: f.due }) : '')]))
                        + '</small></span><span class="edt-opt-r">' + esc(fill(T.s_balance, { amount: money(f.balance) })) + '</span></button>';
                }).join('');
                var recent = r.recent.map(function (x) {
                    return '<a class="edt-leg" href="' + esc(x.url) + '"><span><b>' + esc(x.what) + '</b><small>' + esc((T.s_state[x.state] || x.state) + (x.note ? ': ' + x.note : '')) + '</small></span><span class="edt-leg-r">' + esc(money(x.amount)) + '</span></a>';
                }).join('');
                screen({
                    name: T.s_which, n: 1, of: OF,
                    html: note(msg) + (fees || '<div class="edt-task-msg">' + esc(T.s_none) + '</div>') + (recent ? '<div class="edt-task-h">' + esc(T.s_recent) + '</div><div class="edt-legs">' + recent + '</div>' : ''),
                    click: function (e) {
                        var b = e.target.closest('[data-fee]');
                        if (!b) { return; }
                        s.fee = by(r.fees, 'id', b.getAttribute('data-fee'));
                        s.amount = String(s.fee.balance); s.method = s.method || ''; s.date = r.today; s.ref = ''; s.bank = ''; s.note = ''; s.file = null;
                        how();
                    }
                });
            }));
        }
        function keep() { reading([['edt_s_amount', s, 'amount'], ['edt_s_method', s, 'method'], ['edt_s_date', s, 'date'], ['edt_s_ref', s, 'ref'], ['edt_s_bank', s, 'bank'], ['edt_s_note', s, 'note']]); }
        function how(msg) {
            var f = s.fee;
            screen({
                name: T.s_how, n: 2, of: OF,
                html: '<div class="edt-card"><b>' + esc(f.title) + '</b><small>' + esc(sub([f.child, f.year])) + '</small><span class="edt-card-r">' + esc(fill(T.s_balance, { amount: money(f.balance) })) + '</span></div>'
                    + '<div class="edt-row2">'
                    + field(T.s_amount, '<input type="text" inputmode="numeric" id="edt_s_amount" value="' + esc(s.amount) + '">', fill(T.s_max, { amount: money(f.most) }))
                    + field(T.s_date, '<input type="date" id="edt_s_date" value="' + esc(s.date) + '" max="' + esc(s.setup.today) + '">')
                    + '</div>'
                    + field(T.s_method, '<select id="edt_s_method">' + options(s.setup.methods, s.method, 'label', 'value', '—') + '</select>')
                    + '<div id="edt_s_bankbox"' + (s.method === 'bank_transfer' ? '' : ' hidden') + '>' + field(T.s_bank, '<input type="text" id="edt_s_bank" maxlength="120" value="' + esc(s.bank) + '">', null, true) + '</div>'
                    + field(T.s_ref, '<input type="text" id="edt_s_ref" maxlength="120" value="' + esc(s.ref) + '" autocomplete="off">', T.s_ref_help, true)
                    + field(T.s_photo, '<input type="file" id="edt_s_file" accept="image/*,application/pdf">', T.s_photo_help)
                    + '<div id="edt_s_thumb">' + thumb() + '</div>'
                    + field(T.s_note, '<input type="text" id="edt_s_note" maxlength="500" value="' + esc(s.note) + '">', null, true)
                    + '<div class="edt-task-err">' + note(msg) + '</div>',
                back: { fn: function () { which(); } },
                next: { fn: toCheck },
                input: keep,
                change: function (e) {
                    keep();
                    if (e.target.id === 'edt_s_method') { body.querySelector('#edt_s_bankbox').hidden = s.method !== 'bank_transfer'; }
                    if (e.target.id === 'edt_s_file' && e.target.files && e.target.files[0]) {
                        setError('');
                        shrink(e.target.files[0], still(t, function (file) {
                            s.file = file;
                            var b = body.querySelector('#edt_s_thumb'); if (b) { b.innerHTML = thumb(); }
                            if (file.size > MAX) { setError(T.s_too_big); }
                        }));
                    }
                }
            });
        }
        function thumb() {
            if (!s.file) { return ''; }
            if (/^image\//.test(s.file.type)) {
                try { if (s.thumbUrl) { URL.revokeObjectURL(s.thumbUrl); } s.thumbUrl = URL.createObjectURL(s.file); } catch (e) { return ''; }
                return '<img class="edt-thumb" src="' + esc(s.thumbUrl) + '" alt="">';
            }
            return '<div class="edt-task-msg">' + icon('file') + ' ' + esc(s.file.name) + '</div>';
        }
        // A phone photo is often several MB: sent as a JPEG of at most 1600 px, it stays clear and well under the limit.
        // A kind the school's computer does not take (webp, heic) becomes a JPEG too, where the phone can read it.
        function shrink(file, done) {
            var taken = /^image\/(jpe?g|png)$/i.test(file.type);
            if (!/^image\//i.test(file.type) || (taken && file.size < 1200000)) { return done(file); }
            var img = new Image(), u;
            try { u = URL.createObjectURL(file); } catch (e) { return done(file); }
            img.onload = function () {
                var k = Math.min(1, 1600 / Math.max(img.width, img.height)), c = document.createElement('canvas');
                c.width = Math.round(img.width * k); c.height = Math.round(img.height * k);
                var ctx = c.getContext('2d'); ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, c.width, c.height); ctx.drawImage(img, 0, 0, c.width, c.height);
                URL.revokeObjectURL(u);
                if (!c.toBlob) { return done(file); }
                c.toBlob(function (b) {
                    if (!b || (taken && b.size >= file.size)) { return done(file); }
                    var name = file.name.replace(/\.[^.]+$/, '') + '.jpg';
                    try { done(new File([b], name, { type: 'image/jpeg' })); } catch (e) { b.name = name; done(b); }
                }, 'image/jpeg', 0.85);
            };
            img.onerror = function () { URL.revokeObjectURL(u); done(file); };
            img.src = u;
        }
        function toCheck() {
            keep();
            var a = num(s.amount);
            if (a <= 0) { return setError(T.need_amount); }
            if (a - s.fee.most > 0.005) { return setError(fill(T.s_max, { amount: money(s.fee.most) })); }
            if (!s.method) { return setError(T.need_method); }
            if (!s.file) { return setError(T.s_need_file); }
            if (s.file.size > MAX) { return setError(T.s_too_big); }
            check();
        }
        function check(msg) {
            var name = s.fee.title + ' · ' + s.fee.child;
            screen({
                name: T.s_check, n: 3, of: OF,
                html: '<div class="edt-sum"><small>' + esc(name) + '</small><b>' + esc(money(num(s.amount))) + '</b></div>'
                    + facts([[T.s_method, (by(s.setup.methods, 'value', s.method) || {}).label], [T.s_bank, s.method === 'bank_transfer' ? s.bank : ''], [T.s_date, day(s.date)], [T.s_ref, s.ref], [T.s_note, s.note]])
                    + thumb()
                    + tick('id="edt_s_ok"', fill(T.s_tick, { amount: money(num(s.amount)), fee: name }), false)
                    + '<div class="edt-task-err">' + note(msg) + '</div>',
                back: { fn: function () { how(); } },
                next: { label: T.s_send, disabled: true, fn: send },
                change: function () { nextB.disabled = !allTicked(); }
            });
        }
        function send() {
            saving();
            var fd = new FormData();
            var put = { student_id: s.fee.child_id, fee_id: s.fee.id, amount: num(s.amount), payment_method: s.method, payment_date: s.date, transaction_ref: s.ref, bank_name: s.method === 'bank_transfer' ? s.bank : '', notes: s.note, checked: 1 };
            Object.keys(put).forEach(function (k) { fd.append(k, put[k]); });
            fd.append('receipt', s.file, s.file.name || 'receipt.jpg');
            http('POST', U.send, fd, still(t, function (err, r) {
                if (err) { return r.errors && r.errors.fee_id ? which(err) : check(err); }   // paid or sent since: the list as it is now
                A.refresh();
                screen({
                    name: T.s_sent,
                    html: '<div class="edt-done">' + icon('check') + '<b>' + esc(T.s_sent) + '</b><small>' + esc(T.s_sent_sub) + '</small></div><a class="edt-task-big" href="' + esc(r.url) + '">' + esc(T.s_view) + '</a>',
                    next: { label: T.close, fn: close }
                });
            }));
        }

        which();
    };
})();
