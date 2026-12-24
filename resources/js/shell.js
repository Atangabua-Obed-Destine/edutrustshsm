// The desktop shell around every admin screen: toasts, a yes/no dialog in
// place of the browser's confirm(), a busy bar that also stops double saves,
// the session kept alive while someone is working (and a warning before it
// ends when they are not), the connection state, the status bar clock, row
// density and a sidebar that stays as it was left.
//
// Settings and words come from window.EDUTRUST_SHELL, written by the layout.

const cfg = window.EDUTRUST_SHELL || {};
const T = cfg.text || {};
const store = {
    get: (k) => { try { return localStorage.getItem(k); } catch (e) { return null; } },
    set: (k, v) => { try { localStorage.setItem(k, v); } catch (e) { /* private mode */ } },
};

// A screen shown inside a tab of the desktop workspace (see "Tabs" below)
// leaves the window's own work to the window: the busy bar, the session,
// the menus and the tab keys. html.framed hides its title bar, sidebar,
// toolbar and status bar; the layout's head script sets it before drawing.
const desk = (() => {
    try { return window.parent !== window && window.parent.EDUTRUST_DESK ? window.parent.EDUTRUST_DESK : null; } catch (e) { return null; }
})();
if (desk) document.documentElement.classList.add('framed');

// How this window goes to another screen. The workspace replaces these so
// that a screen opens in a tab instead of reloading the window.
let openScreen = (href) => { busy.start(); location.href = href; };
let goHere = (href) => { location.href = href; };
let onScreenMoved = () => desk?.moved(window);

// ── Toasts ──────────────────────────────────────────────────────────────

const TOAST_STYLE = {
    success: 'border-emerald-200 bg-emerald-50 text-emerald-900',
    error: 'border-red-200 bg-red-50 text-red-900',
    warning: 'border-amber-200 bg-amber-50 text-amber-900',
    info: 'border-slate-200 bg-white text-slate-800',
};
// An error stays until it is read and closed.
const TOAST_LIFE = { success: 6000, warning: 10000, info: 6000, error: 0 };

function stack() {
    let el = document.getElementById('toast-stack');
    if (!el) {
        el = document.createElement('div');
        el.id = 'toast-stack';
        el.className = 'toast-stack';
        el.setAttribute('aria-live', 'polite');
        document.body.appendChild(el);
    }
    return el;
}

function arm(el) {
    const kind = el.dataset.toast || 'info';
    el.querySelector('[data-toast-close]')?.addEventListener('click', () => dismiss(el));
    const life = el.dataset.toastLife !== undefined ? Number(el.dataset.toastLife) : TOAST_LIFE[kind];
    if (life > 0) {
        let timer = setTimeout(() => dismiss(el), life);
        // Hovering keeps it up long enough to read.
        el.addEventListener('mouseenter', () => clearTimeout(timer));
        el.addEventListener('mouseleave', () => { timer = setTimeout(() => dismiss(el), 2500); });
    }
}

function dismiss(el) {
    el.classList.add('toast-leaving');
    setTimeout(() => el.remove(), 180);
}

window.toast = function (message, kind = 'success', options = {}) {
    const el = document.createElement('div');
    el.dataset.toast = kind;
    if (options.life !== undefined) el.dataset.toastLife = options.life;
    el.className = 'toast ' + (TOAST_STYLE[kind] || TOAST_STYLE.info);
    el.setAttribute('role', kind === 'error' ? 'alert' : 'status');
    const text = document.createElement('div');
    text.className = 'flex-1 whitespace-pre-line';
    text.textContent = message;
    const close = document.createElement('button');
    close.type = 'button';
    close.dataset.toastClose = '';
    close.className = 'toast-close';
    close.setAttribute('aria-label', T.close || 'Close');
    close.textContent = '×';
    el.append(text, close);
    stack().appendChild(el);
    arm(el);
    return el;
};

document.querySelectorAll('#toast-stack [data-toast]').forEach(arm);

// ── Yes / no ────────────────────────────────────────────────────────────
// data-ask="Delete this term?" on a form or on its submit button.

let askOpen = null;

window.askAction = function (message, { danger = false, yes } = {}) {
    if (askOpen) askOpen(false);
    return new Promise((resolve) => {
        const back = document.createElement('div');
        back.className = 'fixed inset-0 flex items-center justify-center bg-black/40 p-4';
        back.style.zIndex = '10060';
        back.setAttribute('role', 'alertdialog');
        back.setAttribute('aria-modal', 'true');
        back.innerHTML = `
            <div class="w-full max-w-sm overflow-hidden rounded-xl bg-white shadow-2xl">
                <p class="px-5 pt-5 pb-4 text-sm text-gray-800 whitespace-pre-line" data-ask-text></p>
                <div class="flex justify-end gap-2 border-t border-gray-100 bg-gray-50 px-4 py-3">
                    <button type="button" data-ask-no class="rounded-lg border border-gray-300 bg-white px-4 py-1.5 text-sm text-gray-700 hover:bg-gray-100"></button>
                    <button type="button" data-ask-yes class="rounded-lg px-4 py-1.5 text-sm font-semibold text-white ${danger ? 'bg-red-600 hover:bg-red-700' : 'bg-slate-800 hover:bg-slate-900'}"></button>
                </div>
            </div>`;
        back.querySelector('[data-ask-text]').textContent = message;
        back.querySelector('[data-ask-no]').textContent = T.cancel || 'Cancel';
        back.querySelector('[data-ask-yes]').textContent = yes || (danger ? (T.delete || 'Delete') : (T.yes || 'Yes'));
        back.setAttribute('aria-label', message);

        const finish = (answer) => {
            askOpen = null;
            document.removeEventListener('keydown', onKey, true);
            back.remove();
            resolve(answer);
        };
        const onKey = (e) => {
            if (e.key === 'Escape') { e.preventDefault(); finish(false); }
        };
        askOpen = finish;
        back.addEventListener('click', (e) => { if (e.target === back) finish(false); });
        back.querySelector('[data-ask-no]').addEventListener('click', () => finish(false));
        back.querySelector('[data-ask-yes]').addEventListener('click', () => finish(true));
        document.addEventListener('keydown', onKey, true);
        document.body.appendChild(back);
        // Cancel has the focus: Enter on a delete must not be a reflex.
        setTimeout(() => back.querySelector(danger ? '[data-ask-no]' : '[data-ask-yes]').focus(), 20);
    });
};

function isDelete(form) {
    const spoofed = form.querySelector('input[name="_method"]');
    return !!spoofed && spoofed.value.toUpperCase() === 'DELETE';
}

document.addEventListener('submit', async (e) => {
    const form = e.target;
    if (!(form instanceof HTMLFormElement)) return;
    const submitter = e.submitter;
    const message = submitter?.dataset.ask || form.dataset.ask;
    if (!message) return;
    if (form.dataset.asked === '1') { delete form.dataset.asked; return; }
    e.preventDefault();
    e.stopImmediatePropagation();
    if (await window.askAction(message, { danger: isDelete(form) })) {
        form.dataset.asked = '1';
        submitter ? form.requestSubmit(submitter) : form.requestSubmit();
    }
}, true);

// ── Busy bar and double-save guard ──────────────────────────────────────

const bar = document.createElement('div');
bar.id = 'busy-bar';
bar.setAttribute('aria-hidden', 'true');
document.body.appendChild(bar);
let barTimer = null;

const busy = {
    start() {
        // In a tab, the window shows it: on the tab, and in its own bar.
        desk?.busy(window, true);
        bar.className = 'busy-on';
        clearTimeout(barTimer);
        // A download answers without leaving the page; do not spin forever.
        barTimer = setTimeout(busy.stop, 12000);
    },
    stop() {
        desk?.busy(window, false);
        clearTimeout(barTimer);
        bar.className = bar.className ? 'busy-done' : '';
        setTimeout(() => { if (bar.className === 'busy-done') bar.className = ''; }, 300);
    },
};
window.shellBusy = busy;

function release(form) {
    delete form.dataset.sending;
    [...form.elements].forEach((el) => {
        if (el.dataset.busyDisabled) { el.disabled = false; delete el.dataset.busyDisabled; }
    });
}

// Bubble phase: a page's own handler (a fetch, or a "return false") has
// already had its say, and anything it stopped is left alone.
document.addEventListener('submit', (e) => {
    const form = e.target;
    if (e.defaultPrevented || !(form instanceof HTMLFormElement)) return;
    // edutrust-native: the window's first screen, sent into its tab's frame.
    if (form.hasAttribute('data-no-busy') || (form.target && form.target !== '_self' && form.target !== 'edutrust-native')) return;

    const method = (form.getAttribute('method') || 'get').toLowerCase();
    if (method !== 'get') {
        if (form.dataset.sending === '1') { e.preventDefault(); return; }
        form.dataset.sending = '1';
        // After this tick, so the button's own name and value still go.
        setTimeout(() => {
            [...form.elements].forEach((el) => {
                if (el.type === 'submit' && !el.disabled) { el.disabled = true; el.dataset.busyDisabled = '1'; }
            });
        }, 0);
        setTimeout(() => release(form), 12000);
    }
    busy.start();
});

document.addEventListener('click', (e) => {
    if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
    const a = e.target.closest('a[href]');
    if (!a || a.target || a.hasAttribute('download') || a.hasAttribute('data-no-busy')) return;
    const href = a.getAttribute('href');
    if (!href || href.startsWith('#') || href.startsWith('javascript:') || href.startsWith('mailto:') || href.startsWith('tel:')) return;
    if (a.origin !== location.origin) return;
    busy.start();
});

// Back to a page from the browser's cache: nothing is being sent any more.
window.addEventListener('pageshow', (e) => {
    if (e.persisted) {
        busy.stop();
        document.querySelectorAll('form[data-sending]').forEach(release);
    }
});

// ── Connection ──────────────────────────────────────────────────────────

const conn = document.getElementById('sb-conn');
let connState = 'online';

function setConnection(state) {
    if (state === connState) return;
    const was = connState;
    connState = state;
    if (conn) {
        conn.dataset.state = state;
        conn.querySelector('[data-conn-text]').textContent = T['conn_' + state] || state;
    }
    if (state === 'offline') window.toast(T.offline_toast, 'error');
    if (state === 'unreachable') window.toast(T.unreachable_toast, 'error');
    if (state === 'online' && was !== 'online') window.toast(T.back_online, 'success');
}

// The window watches the connection for its tabs.
if (!desk) {
    window.addEventListener('offline', () => setConnection('offline'));
    window.addEventListener('online', () => ping(true));
}

// ── Session ─────────────────────────────────────────────────────────────

const lifetime = Math.max(5, Number(cfg.lifetime || 120)) * 60000;
const WARN_BEFORE = Math.min(2 * 60000, lifetime / 4);
const TOUCH_KEY = 'edutrust.sessionTouch';
let lastActivity = Date.now();
let pinging = false;
let warning = null;

store.set(TOUCH_KEY, String(Date.now()));
// Work in a tab counts as work in the window, which keeps the session.
['keydown', 'mousedown', 'touchstart', 'wheel'].forEach((ev) =>
    window.addEventListener(ev, () => { lastActivity = Date.now(); desk?.touch(); }, { passive: true }));

function lastTouch() {
    return Number(store.get(TOUCH_KEY) || 0) || Date.now();
}

// Signing in again changes the form token, so forms already on the page are
// given the new one and can still be saved.
function refreshToken(token) {
    if (!token) return;
    document.querySelector('meta[name="csrf-token"]')?.setAttribute('content', token);
    document.querySelectorAll('input[name="_token"]').forEach((i) => { i.value = token; });
    if (window.axios) window.axios.defaults.headers.common['X-CSRF-TOKEN'] = token;
    // The screens open in tabs are given it too.
    document.querySelectorAll('#app-frames iframe').forEach((f) => {
        try { f.contentWindow.edutrustToken?.(token); } catch (e) { /* not loaded */ }
    });
}
window.edutrustToken = refreshToken;

// A page's own requests (a payment, a marks save) reach the server too, and
// so keep the session alive just as a ping would.
const nativeFetch = window.fetch.bind(window);
window.fetch = async (...args) => {
    const res = await nativeFetch(...args);
    try {
        const url = new URL(res.url || String(args[0]), location.href);
        if (url.origin === location.origin && res.ok) store.set(TOUCH_KEY, String(Date.now()));
    } catch (e) { /* not a URL we can read */ }
    return res;
};

let lastPingAt = 0;

async function ping(force = false) {
    if (pinging || !cfg.keepAlive) return;
    // When the server is not answering, try again every 15 seconds, not every tick.
    if (!force && Date.now() - lastPingAt < 15000) return;
    lastPingAt = Date.now();
    pinging = true;
    try {
        const res = await nativeFetch(cfg.keepAlive, {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
            cache: 'no-store',
        });
        if (res.status === 401 || res.status === 419) {
            setConnection('online');
            showExpired();
            return;
        }
        if (!res.ok) { setConnection('unreachable'); return; }
        const data = await res.json().catch(() => ({}));
        store.set(TOUCH_KEY, String(Date.now()));
        refreshToken(data.token);
        setConnection('online');
        hideWarning();
    } catch (e) {
        setConnection(navigator.onLine === false ? 'offline' : 'unreachable');
    } finally {
        pinging = false;
    }
}

function dialog(html) {
    const back = document.createElement('div');
    back.className = 'fixed inset-0 flex items-center justify-center bg-black/50 p-4';
    back.style.zIndex = '10070';
    back.setAttribute('role', 'alertdialog');
    back.setAttribute('aria-modal', 'true');
    back.innerHTML = `<div class="w-full max-w-sm overflow-hidden rounded-xl bg-white shadow-2xl">${html}</div>`;
    document.body.appendChild(back);
    return back;
}

function showWarning(left) {
    const mins = Math.floor(left / 60000);
    const secs = String(Math.floor((left % 60000) / 1000)).padStart(2, '0');
    if (!warning) {
        warning = dialog(`
            <div class="px-5 pt-5 pb-4">
                <h3 class="text-base font-semibold text-gray-900" data-w-title></h3>
                <p class="mt-2 text-sm text-gray-600" data-w-text></p>
                <p class="mt-3 text-center text-3xl font-bold tabular-nums text-gray-900" data-w-left></p>
            </div>
            <div class="flex justify-end gap-2 border-t border-gray-100 bg-gray-50 px-4 py-3">
                <button type="button" data-w-stay class="rounded-lg bg-slate-800 px-4 py-1.5 text-sm font-semibold text-white hover:bg-slate-900"></button>
            </div>`);
        warning.querySelector('[data-w-title]').textContent = T.session_warn_title;
        warning.querySelector('[data-w-text]').textContent = T.session_warn_text;
        warning.querySelector('[data-w-stay]').textContent = T.session_stay;
        warning.querySelector('[data-w-stay]').addEventListener('click', () => { lastActivity = Date.now(); ping(true); });
        setTimeout(() => warning?.querySelector('[data-w-stay]').focus(), 20);
    }
    warning.querySelector('[data-w-left]').textContent = mins + ':' + secs;
}

function hideWarning() {
    warning?.remove();
    warning = null;
}

let expired = null;
function showExpired() {
    hideWarning();
    if (expired) return;
    expired = dialog(`
        <div class="px-5 pt-5 pb-4">
            <h3 class="text-base font-semibold text-gray-900" data-e-title></h3>
            <p class="mt-2 text-sm text-gray-600" data-e-text></p>
        </div>
        <div class="flex justify-end gap-2 border-t border-gray-100 bg-gray-50 px-4 py-3">
            <a data-e-login target="_blank" rel="opener" class="rounded-lg bg-slate-800 px-4 py-1.5 text-sm font-semibold text-white hover:bg-slate-900"></a>
        </div>`);
    expired.querySelector('[data-e-title]').textContent = T.session_ended_title;
    expired.querySelector('[data-e-text]').textContent = T.session_ended_text;
    const link = expired.querySelector('[data-e-login]');
    link.textContent = T.session_sign_in;
    link.href = cfg.login;
}

// Back from signing in on the other tab: carry on where they were.
if (!desk) window.addEventListener('focus', async () => {
    if (!expired) return;
    await ping(true);
    if (Date.now() - lastTouch() < 5000) {
        expired.remove();
        expired = null;
        window.toast(T.session_back, 'success');
    }
});

// The window keeps the session for all its tabs, and warns in one place.
if (!desk) setInterval(() => {
    if (expired) return;
    const now = Date.now();
    const sinceTouch = now - lastTouch();
    // Someone is working on this page: keep them signed in, quietly.
    if (now - lastActivity < 5 * 60000 && sinceTouch > Math.min(5 * 60000, lifetime / 3)) {
        ping();
        return;
    }
    const left = lifetime - sinceTouch;
    if (left <= 0) { ping(); return; }
    if (left <= WARN_BEFORE) showWarning(left);
    else hideWarning();
}, 1000);

// ── Status bar clock ────────────────────────────────────────────────────

const clock = document.getElementById('sb-clock');
if (clock) {
    const fmt = new Intl.DateTimeFormat(document.documentElement.lang || undefined, {
        weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit',
    });
    const tickClock = () => { clock.textContent = fmt.format(new Date()); };
    tickClock();
    setInterval(tickClock, 15000);
}

// ── Row density ─────────────────────────────────────────────────────────

const densityBtn = document.getElementById('sb-density');
function showDensity() {
    if (!densityBtn) return;
    const compact = document.documentElement.dataset.density !== 'comfortable';
    densityBtn.textContent = compact ? T.density_compact : T.density_comfortable;
    densityBtn.setAttribute('aria-pressed', compact ? 'true' : 'false');
}
densityBtn?.addEventListener('click', () => {
    const next = document.documentElement.dataset.density === 'comfortable' ? 'compact' : 'comfortable';
    document.documentElement.dataset.density = next;
    store.set('edutrust.density', next);
    showDensity();
});
showDensity();

// ── Sidebar ─────────────────────────────────────────────────────────────

const nav = document.getElementById('sidebar-nav');
if (nav && !desk) {
    // The menu is long: keep its scroll across pages instead of jumping to
    // the top every time something near the bottom is opened.
    const saved = sessionStorage.getItem('edutrust.navScroll');
    if (saved !== null) nav.scrollTop = Number(saved);
    else nav.querySelector('.bg-white\\/10')?.scrollIntoView({ block: 'center' });
    window.addEventListener('pagehide', () => sessionStorage.setItem('edutrust.navScroll', String(nav.scrollTop)));
}

document.getElementById('sidebar-toggle')?.addEventListener('click', () => {
    if (window.innerWidth >= 1024) {
        store.set('edutrust.sidebarClosed', document.body.classList.contains('sidebar-closed') ? '1' : '0');
    }
});

// ── Lists: sort, page and filter without reloading the page ─────────────
// A list wrapped in data-list-region="name" is redrawn in place: the server
// renders the whole page as usual and only that part is swapped in. Without
// the region, or if anything goes wrong, the browser simply goes there.

function sameScreen(url) {
    return url.origin === location.origin && url.pathname === location.pathname;
}

async function swapList(region, href, push = true) {
    const name = region.dataset.listRegion;
    const focused = region.contains(document.activeElement) ? document.activeElement : null;
    const focusName = focused?.name;
    const caret = typeof focused?.selectionStart === 'number' ? focused.selectionStart : null;
    busy.start();
    try {
        const res = await nativeFetch(href, {
            headers: { Accept: 'text/html', 'X-List-Swap': '1' },
            credentials: 'same-origin',
        });
        const landed = new URL(res.url || href, location.href);
        if (!res.ok || !sameScreen(landed)) throw new Error('left the screen');
        const doc = new DOMParser().parseFromString(await res.text(), 'text/html');
        const fresh = doc.querySelector('[data-list-region="' + CSS.escape(name) + '"]');
        if (!fresh) throw new Error('no list');

        region.innerHTML = fresh.innerHTML;
        if (push) history.pushState({ listRegion: name }, '', landed.href);
        // The tab keeps the screen as it was left: sorted, filtered, paged.
        onScreenMoved();
        store.set(TOUCH_KEY, String(Date.now()));

        if (focusName) {
            const again = region.querySelector('[name="' + CSS.escape(focusName) + '"]');
            if (again) {
                again.focus();
                if (caret !== null && typeof again.setSelectionRange === 'function') {
                    try { again.setSelectionRange(caret, caret); } catch (e) { /* not a text field */ }
                }
            }
        }
        const top = region.getBoundingClientRect().top;
        if (top < 0) region.scrollIntoView({ block: 'start' });
        busy.stop();
    } catch (e) {
        console.warn('List redraw fell back to a full page load:', e);
        goHere(href);
    }
}

document.addEventListener('click', (e) => {
    if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
    const a = e.target.closest('[data-list-region] a[href]');
    if (!a || a.target || a.hasAttribute('download') || a.hasAttribute('data-no-swap')) return;
    const url = new URL(a.href, location.href);
    if (!sameScreen(url)) return;
    e.preventDefault();
    swapList(a.closest('[data-list-region]'), url.href);
}, true);

document.addEventListener('submit', (e) => {
    const form = e.target;
    if (e.defaultPrevented || !(form instanceof HTMLFormElement)) return;
    const region = form.closest('[data-list-region]');
    if (!region || form.hasAttribute('data-no-swap') || (form.getAttribute('method') || 'get').toLowerCase() !== 'get') return;
    const url = new URL(form.getAttribute('action') || location.href, location.href);
    if (!sameScreen(url)) return;
    e.preventDefault();
    const data = new FormData(form);
    if (e.submitter?.name) data.append(e.submitter.name, e.submitter.value);
    url.search = new URLSearchParams([...data].filter(([, v]) => typeof v === 'string')).toString();
    swapList(region, url.href);
});

// Filters that apply as soon as they are chosen.
document.addEventListener('change', (e) => {
    const field = e.target;
    const form = field.closest?.('form[data-auto-submit]');
    if (form && field.matches('select, input[type="checkbox"], input[type="radio"], input[type="date"]')) form.requestSubmit();
});

window.addEventListener('popstate', () => {
    const region = document.querySelector('[data-list-region]');
    if (region) swapList(region, location.href, false);
});

// ── Ticking rows for one action on all of them ──────────────────────────
// Inside [data-bulk-scope]: row boxes input[data-bulk-item] (value = id),
// a header box input[data-bulk-all], a bar [data-bulk-bar] shown while any
// row is ticked, and forms form[data-bulk-form] that are sent with ids[] of
// the ticked rows. Shift-click ticks every row between two clicks.

let lastBulkBox = null;

function bulkScope(el) { return el.closest('[data-bulk-scope]'); }
function bulkItems(scope) { return [...scope.querySelectorAll('input[data-bulk-item]')]; }

function bulkRefresh(scope) {
    const items = bulkItems(scope);
    const ticked = items.filter((i) => i.checked);
    const all = scope.querySelector('input[data-bulk-all]');
    if (all) {
        all.checked = items.length > 0 && ticked.length === items.length;
        all.indeterminate = ticked.length > 0 && ticked.length < items.length;
    }
    items.forEach((i) => i.closest('tr')?.classList.toggle('bg-sky-50', i.checked));
    const bar = scope.querySelector('[data-bulk-bar]');
    if (bar) {
        bar.hidden = ticked.length === 0;
        const count = bar.querySelector('[data-bulk-count]');
        if (count) count.textContent = (count.dataset.template || ':count').replace(':count', ticked.length);
    }
}

document.addEventListener('click', (e) => {
    const box = e.target.closest?.('input[data-bulk-item]');
    if (!box) return;
    const scope = bulkScope(box);
    if (e.shiftKey && lastBulkBox && lastBulkBox !== box && scope?.contains(lastBulkBox)) {
        const items = bulkItems(scope);
        const [a, b] = [items.indexOf(lastBulkBox), items.indexOf(box)].sort((x, y) => x - y);
        items.slice(a, b + 1).forEach((i) => { i.checked = box.checked; });
    }
    lastBulkBox = box;
});

document.addEventListener('change', (e) => {
    const box = e.target;
    if (!box.matches?.('input[data-bulk-item], input[data-bulk-all]')) return;
    const scope = bulkScope(box);
    if (!scope) return;
    if (box.matches('[data-bulk-all]')) bulkItems(scope).forEach((i) => { i.checked = box.checked; });
    bulkRefresh(scope);
});

document.addEventListener('click', (e) => {
    const clear = e.target.closest?.('[data-bulk-clear]');
    if (!clear) return;
    const scope = bulkScope(clear);
    if (!scope) return;
    bulkItems(scope).forEach((i) => { i.checked = false; });
    bulkRefresh(scope);
});

document.addEventListener('submit', (e) => {
    const form = e.target;
    if (!(form instanceof HTMLFormElement) || !form.hasAttribute('data-bulk-form')) return;
    const scope = bulkScope(form);
    const ids = scope ? bulkItems(scope).filter((i) => i.checked).map((i) => i.value) : [];
    form.querySelectorAll('input[data-bulk-id]').forEach((i) => i.remove());
    if (!ids.length) {
        e.preventDefault();
        window.toast(T.bulk_none || 'Tick at least one row first.', 'warning');
        return;
    }
    ids.forEach((id) => {
        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = 'ids[]';
        input.value = id;
        input.setAttribute('data-bulk-id', '');
        form.appendChild(input);
    });
}, true);

// ── Keys ────────────────────────────────────────────────────────────────

const isTyping = (el) => !!el?.closest?.('input, textarea, select, [contenteditable="true"]');

document.addEventListener('keydown', (e) => {
    if (e.defaultPrevented) return;
    const ctrl = e.ctrlKey || e.metaKey;

    // Ctrl+K: go to any screen, or find a pupil.
    if (ctrl && !e.altKey && e.key.toLowerCase() === 'k') {
        e.preventDefault();
        openPalette();
        return;
    }

    // Ctrl+S: save the form being typed in, through its usual checks.
    if (ctrl && !e.altKey && e.key.toLowerCase() === 's') {
        const form = isTyping(e.target) ? e.target.form || e.target.closest('form') : null;
        if (form && (form.getAttribute('method') || 'get').toLowerCase() === 'post') {
            e.preventDefault();
            const button = [...form.elements].find((el) => el.type === 'submit' && !el.disabled && !el.dataset.ask);
            button ? form.requestSubmit(button) : form.requestSubmit();
        }
        return;
    }

    // "/" to find a pupil.
    if (e.key === '/' && desk && !isTyping(e.target) && !ctrl && !e.altKey) {
        e.preventDefault();
        desk.find();
        return;
    }
    if (e.key === '/' && !isTyping(e.target) && !ctrl && !e.altKey) {
        const search = document.getElementById('global-pupil-search');
        if (search && search.offsetParent !== null) {
            e.preventDefault();
            search.focus();
            search.select();
        }
    }
});

// ── Grids: marks and registers taken from the keyboard ──────────────────
// In a table marked data-grid, Up and Down (and Enter in a box) move to the
// same column one row up or down, the way a spreadsheet does, instead of
// nudging a mark by a quarter point. In a register, the letter on a status
// (data-key) marks it and moves to the next pupil.

function gridCell(row, col) {
    const cell = row?.cells?.[col];
    if (!cell) return null;
    return cell.querySelector('input[type="radio"]:checked:not(:disabled)')
        || cell.querySelector('input:not([type="hidden"]):not(:disabled), select:not(:disabled), textarea:not(:disabled)');
}

function gridMove(from, step) {
    const cell = from.closest('td, th');
    let row = from.closest('tr');
    const col = cell ? cell.cellIndex : -1;
    while (row && col >= 0) {
        row = step > 0 ? row.nextElementSibling : row.previousElementSibling;
        const target = gridCell(row, col);
        if (target) {
            target.focus();
            if (typeof target.select === 'function' && target.type !== 'radio') target.select();
            return true;
        }
    }
    return false;
}

document.addEventListener('keydown', (e) => {
    if (e.defaultPrevented || e.ctrlKey || e.metaKey || e.altKey) return;
    const el = e.target;
    if (!(el instanceof HTMLElement) || !el.closest('table[data-grid] tbody')) return;

    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
        if (el.tagName === 'SELECT' || el.tagName === 'TEXTAREA') return;
        e.preventDefault();
        gridMove(el, e.key === 'ArrowDown' ? 1 : -1);
        return;
    }

    if (e.key === 'Enter' && el.tagName === 'INPUT' && el.type !== 'checkbox' && el.type !== 'radio') {
        e.preventDefault();
        gridMove(el, e.shiftKey ? -1 : 1);
        return;
    }

    if (el.type === 'radio' && e.key.length === 1) {
        const group = el.closest('td')?.querySelectorAll('input[type="radio"][name="' + CSS.escape(el.name) + '"]') || [];
        const pick = [...group].find((r) => (r.dataset.key || '').toLowerCase() === e.key.toLowerCase() && !r.disabled);
        if (pick) {
            e.preventDefault();
            pick.checked = true;
            pick.dispatchEvent(new Event('change', { bubbles: true }));
            if (!gridMove(pick, 1)) pick.focus();
        }
    }
});

// ── Ctrl+K palette ──────────────────────────────────────────────────────

let palette = null;
window.openPalette = () => openPalette();

// Every screen in the sidebar: what this person may open, and nothing else.
function screens() {
    const seen = new Set();
    const out = [];
    document.querySelectorAll('#sidebar a[href]').forEach((a) => {
        const name = a.textContent.replace(/\s+/g, ' ').trim();
        if (!name || seen.has(a.href)) return;
        seen.add(a.href);
        const group = a.closest('.sidebar-group')?.querySelector('button')?.textContent.replace(/\s+/g, ' ').trim() || '';
        out.push({ name, detail: group, url: a.href, hay: (name + ' ' + group).toLowerCase() });
    });
    return out;
}

// A word found in the screen's own name counts for more than one found only
// in its menu group, and more again at the start of a word.
function score(item, words) {
    const name = item.name.toLowerCase();
    let total = 0;
    for (const w of words) {
        const inName = name.indexOf(w);
        if (inName >= 0) {
            total += inName === 0 || name[inName - 1] === ' ' ? 4 : 3;
            continue;
        }
        if (item.hay.indexOf(w) < 0) return -1;
        total += 1;
    }
    return total;
}

function openPalette() {
    // In a tab, the window's palette opens.
    if (desk) { desk.palette(); return; }
    if (palette) { palette.input.focus(); return; }
    const all = screens();
    const back = document.createElement('div');
    back.className = 'fixed inset-0 flex items-start justify-center bg-black/40 p-4 pt-[12vh]';
    back.style.zIndex = '10065';
    back.setAttribute('role', 'dialog');
    back.setAttribute('aria-modal', 'true');
    back.setAttribute('aria-label', T.palette_placeholder || 'Go to');
    back.innerHTML = `
        <div class="w-full max-w-xl overflow-hidden rounded-xl bg-white shadow-2xl">
            <input type="text" data-p-input autocomplete="off" spellcheck="false" role="combobox" aria-expanded="true" aria-controls="palette-list"
                   class="w-full border-0 border-b border-gray-200 px-4 py-3 text-base outline-none focus:ring-0">
            <ul id="palette-list" data-p-list role="listbox" class="max-h-[50vh] overflow-y-auto py-1"></ul>
            <div class="border-t border-gray-100 bg-gray-50 px-4 py-1.5 text-xs text-gray-500" data-p-hint></div>
        </div>`;
    const input = back.querySelector('[data-p-input]');
    const list = back.querySelector('[data-p-list]');
    input.placeholder = T.palette_placeholder || '';
    back.querySelector('[data-p-hint]').textContent = T.palette_hint || '';
    document.body.appendChild(back);

    let items = [];
    let active = 0;
    let pupils = [];
    let timer = null;
    let asked = '';

    const close = () => { back.remove(); palette = null; };
    const go = (item) => { if (!item) return; close(); openScreen(item.url); };

    function draw() {
        const q = input.value.trim().toLowerCase();
        const words = q.split(/\s+/).filter(Boolean);
        const found = words.length
            ? all.map((i) => [i, score(i, words)]).filter(([, n]) => n >= 0).sort((a, b) => b[1] - a[1]).map(([i]) => i).slice(0, 8)
            : all.slice(0, 8);
        items = [...found.map((i) => ({ ...i, kind: 'screen' })), ...pupils.map((p) => ({ ...p, kind: 'pupil' }))];
        if (active >= items.length) active = 0;
        list.replaceChildren();
        let heading = null;
        items.forEach((item, n) => {
            if (item.kind !== heading) {
                heading = item.kind;
                const h = document.createElement('li');
                h.className = 'px-4 pt-2 pb-1 text-[10px] font-semibold uppercase tracking-wide text-gray-400';
                h.textContent = item.kind === 'pupil' ? T.palette_pupils : T.palette_screens;
                h.setAttribute('role', 'presentation');
                list.appendChild(h);
            }
            const li = document.createElement('li');
            li.id = 'palette-item-' + n;
            li.setAttribute('role', 'option');
            li.setAttribute('aria-selected', n === active ? 'true' : 'false');
            li.className = 'flex cursor-pointer items-baseline justify-between gap-3 px-4 py-1.5 text-sm ' + (n === active ? 'bg-slate-800 text-white' : 'text-gray-800 hover:bg-gray-100');
            const name = document.createElement('span');
            name.textContent = item.name;
            const detail = document.createElement('span');
            detail.className = 'truncate text-xs ' + (n === active ? 'text-slate-300' : 'text-gray-400');
            detail.textContent = item.detail || '';
            li.append(name, detail);
            li.addEventListener('mousedown', (ev) => { ev.preventDefault(); go(item); });
            list.appendChild(li);
        });
        if (!items.length) {
            const li = document.createElement('li');
            li.className = 'px-4 py-3 text-sm text-gray-500';
            li.textContent = T.palette_empty || '';
            list.appendChild(li);
        }
        input.setAttribute('aria-activedescendant', items.length ? 'palette-item-' + active : '');
        list.querySelector('[aria-selected="true"]')?.scrollIntoView({ block: 'nearest' });
    }

    function findPupils() {
        clearTimeout(timer);
        const q = input.value.trim();
        if (!cfg.pupils || q.length < 2) { pupils = []; asked = ''; return; }
        timer = setTimeout(async () => {
            asked = q;
            try {
                const res = await nativeFetch(cfg.pupils + '?q=' + encodeURIComponent(q), { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
                const found = res.ok ? await res.json() : [];
                if (palette && asked === q) { pupils = found; draw(); }
            } catch (err) { /* the screens still show */ }
        }, 200);
    }

    input.addEventListener('input', () => { active = 0; draw(); findPupils(); });
    input.addEventListener('keydown', (ev) => {
        if (ev.key === 'ArrowDown') { ev.preventDefault(); active = Math.min(items.length - 1, active + 1); draw(); }
        else if (ev.key === 'ArrowUp') { ev.preventDefault(); active = Math.max(0, active - 1); draw(); }
        else if (ev.key === 'Enter') { ev.preventDefault(); go(items[active]); }
        else if (ev.key === 'Escape') { ev.preventDefault(); close(); }
    });
    back.addEventListener('mousedown', (ev) => { if (ev.target === back) close(); });

    palette = { input };
    draw();
    input.focus();
}

// ── Desktop workspace ───────────────────────────────────────────────────
// On a wide screen: menus in a title bar, a toolbar, the screens opened as
// tabs, and the sidebar as an icon rail. The menus are built from the
// sidebar, so they offer exactly what the sidebar offers, permissions
// included. Every wide screen gets this layout; phones keep the sidebar.

const deskMedia = window.matchMedia('(min-width: 1024px)');
const isDesk = () => deskMedia.matches && !desk;

// The toolbar's menu button widens the rail into the full sidebar and back.
document.addEventListener('click', (e) => {
    if (!e.target.closest?.('#sidebar-toggle') || !isDesk()) return;
    e.preventDefault();
    e.stopImmediatePropagation();
    const full = document.body.classList.toggle('sidebar-full');
    store.set('edutrust.sidebarFull', full ? '1' : '0');
}, true);

// A group clicked on the rail opens the full sidebar at that group.
document.addEventListener('click', (e) => {
    if (!isDesk() || document.body.classList.contains('sidebar-full')) return;
    const button = e.target.closest?.('#sidebar .sidebar-group > button');
    if (!button) return;
    document.body.classList.add('sidebar-full');
    store.set('edutrust.sidebarFull', '1');
    // Its own onclick toggles the group next: make sure that opens it.
    const sub = button.parentElement.querySelector('.sidebar-submenu');
    if (sub?.classList.contains('open')) {
        sub.classList.remove('open');
        document.getElementById(sub.id + '-chevron')?.classList.remove('rotated');
    }
}, true);

// Rail: a name on hover, and the group of the screen in use marked.
document.querySelectorAll('#sidebar .sidebar-link').forEach((link) => {
    if (!link.title) link.title = link.textContent.replace(/\s+/g, ' ').trim();
});
document.querySelectorAll('#sidebar .sidebar-submenu').forEach((sub) => {
    if (sub.querySelector('.bg-white\\/10')) sub.parentElement.querySelector(':scope > button')?.classList.add('rail-current');
});

// ── Menus ──
const MENU_OF = {
    'academic-menu': 'school', 'routines-menu': 'school', 'attendance-menu': 'school',
    'admissions-portal-menu': 'pupils', 'admissions-menu': 'pupils',
    'exams-menu': 'exams',
    'fees-menu': 'money', 'accounts-menu': 'money', 'payment-accounts-menu': 'money',
    'budgets-menu': 'money', 'accounting-menu': 'money',
    'hr-menu': 'people', 'user-accounts-menu': 'people', 'parent-pta-menu': 'people',
    'system-settings-menu': 'settings',
};
const LINK_MENU = [[/\/admin\/boarding/, 'school'], [/\/admin\/promotion/, 'school'], [/\/admin\/reports/, 'reports']];
const MENU_ORDER = ['go', 'school', 'pupils', 'exams', 'money', 'people', 'reports', 'settings', 'more'];
const textOf = (el) => el.textContent.replace(/\s+/g, ' ').trim();
const isCurrent = (a) => a.classList.contains('bg-white/10') || a.classList.contains('active');

let openItem = null;

function openMenu(item, focusFirst = false) {
    if (openItem && openItem !== item) closeMenus();
    openItem = item;
    item.classList.add('open');
    item.querySelector('.mb-top').setAttribute('aria-expanded', 'true');
    if (focusFirst) item.querySelector('.mb-link')?.focus();
}

function closeMenus() {
    if (!openItem) return;
    openItem.classList.remove('open');
    openItem.querySelector('.mb-top').setAttribute('aria-expanded', 'false');
    openItem = null;
}

function buildMenus() {
    const bar = document.getElementById('app-menubar');
    if (!bar) return;
    const home = document.querySelector('#app-titlebar .tb-brand')?.href;
    const menus = new Map();
    const section = (key, label) => {
        if (!menus.has(key)) menus.set(key, []);
        const list = menus.get(key);
        let s = list.find((x) => x.label === label);
        if (!s) { s = { label, links: [] }; label === null ? list.unshift(s) : list.push(s); }
        return s;
    };

    document.querySelectorAll('#sidebar a.sidebar-link, #sidebar .sidebar-group').forEach((el) => {
        if (el.closest('.sidebar-submenu')) return;
        if (el.matches('a')) {
            if (el.closest('.sidebar-group') || el.href === home) return;
            const key = (LINK_MENU.find(([re]) => re.test(new URL(el.href).pathname)) || [null, 'go'])[1];
            section(key, null).links.push({ text: textOf(el), href: el.href, current: isCurrent(el) });
            return;
        }
        const sub = el.querySelector('.sidebar-submenu');
        if (!sub) return;
        const s = section(MENU_OF[sub.id] || 'more', textOf(el.querySelector(':scope > button')));
        sub.querySelectorAll('a[href]').forEach((a) => s.links.push({ text: textOf(a), href: a.href, current: isCurrent(a) }));
    });

    MENU_ORDER.forEach((key) => {
        const sections = (menus.get(key) || []).filter((s) => s.links.length);
        if (!sections.length) return;
        const item = document.createElement('div');
        item.className = 'mb-item';
        const top = document.createElement('button');
        top.type = 'button';
        top.className = 'mb-top';
        top.textContent = T['menu_' + key] || key;
        top.setAttribute('role', 'menuitem');
        top.setAttribute('aria-haspopup', 'true');
        top.setAttribute('aria-expanded', 'false');
        const drop = document.createElement('div');
        drop.className = 'mb-drop';
        drop.setAttribute('role', 'menu');
        sections.forEach((s) => {
            // A one-group menu needs no heading: the menu's name says it.
            if (s.label && sections.length > 1) {
                const head = document.createElement('div');
                head.className = 'mb-head';
                head.textContent = s.label;
                drop.appendChild(head);
            }
            s.links.forEach((l) => {
                const a = document.createElement('a');
                a.className = 'mb-link' + (l.current ? ' current' : '');
                a.href = l.href;
                a.textContent = l.text;
                a.setAttribute('role', 'menuitem');
                if (l.current) item.classList.add('current');
                drop.appendChild(a);
            });
        });
        item.append(top, drop);
        bar.appendChild(item);

        top.addEventListener('click', () => (openItem === item ? closeMenus() : openMenu(item)));
        top.addEventListener('mouseenter', () => { if (openItem && openItem !== item) openMenu(item); });
    });

    const items = () => [...bar.querySelectorAll('.mb-item')];
    bar.addEventListener('keydown', (e) => {
        const item = e.target.closest('.mb-item');
        if (!item) return;
        const all = items();
        const i = all.indexOf(item);
        const links = [...item.querySelectorAll('.mb-link')];
        const j = links.indexOf(e.target);
        if (e.key === 'Escape') { closeMenus(); item.querySelector('.mb-top').focus(); e.preventDefault(); }
        else if (e.key === 'ArrowRight' || e.key === 'ArrowLeft') {
            const next = all[(i + (e.key === 'ArrowRight' ? 1 : -1) + all.length) % all.length];
            const wasOpen = !!openItem;
            closeMenus();
            next.querySelector('.mb-top').focus();
            if (wasOpen) openMenu(next, true);
            e.preventDefault();
        } else if (e.key === 'ArrowDown') {
            if (j < 0) openMenu(item, true); else links[Math.min(j + 1, links.length - 1)].focus();
            e.preventDefault();
        } else if (e.key === 'ArrowUp' && j >= 0) {
            (j === 0 ? item.querySelector('.mb-top') : links[j - 1]).focus();
            e.preventDefault();
        }
    });
    document.addEventListener('click', (e) => { if (!e.target.closest('#app-menubar')) closeMenus(); });
}
if (!desk) buildMenus();

// ── Tabs: the screens open in this window, kept alive ──
// The page this window loaded is the first screen. Every other screen opens
// in a frame of its own laid over the screen area, so going back to a tab
// shows the screen exactly as it was left: no reload, scroll and typing kept.
// Besides the pinned Dashboard, two screens stay open at a time; opening a
// third asks first, naming the one that will close.

const MAX_TABS = 2;
const LIVE_KEY = 'edutrust.live';
const keyOf = (href) => new URL(href, location.href).pathname.replace(/\/+$/, '');
const pageName = (doc = document) => doc.querySelector('meta[name="edutrust-page"]')?.content?.trim() || (doc.title || '').split(' - ')[0].trim();
const fill = (s, v) => String(s || '').replace(/:(\w+)/g, (m, k) => (v[k] != null ? v[k] : m));
// The window's own parts; anything else on the page belongs to its screen.
const CHROME = '#app-titlebar, #app-toolbar, #app-tabs, #sidebar, #status-bar';

let tabsApi = null;

function startTabs() {
    const strip = document.getElementById('app-tabs');
    const main = document.querySelector('#main-content > main');
    const HOME_URL = document.querySelector('#app-titlebar .tb-brand')?.href;
    if (desk || !strip || !main || !HOME_URL) return;
    // Older versions kept tabs for every window and offered a classic layout.
    try { localStorage.removeItem('edutrust.tabs'); localStorage.removeItem('edutrust.layout'); } catch (e) { /* private mode */ }

    const live = isDesk();
    const homeKey = keyOf(HOME_URL);
    const homeTitle = T.menu_home || 'Dashboard';
    // Tabs belong to this browser window: kept for a refresh, not shared.
    const saved = (() => { try { return JSON.parse(sessionStorage.getItem(LIVE_KEY) || 'null') || {}; } catch (e) { return {}; } })();
    let seq = saved.seq || 1;
    const home = { id: 'home', url: HOME_URL, title: homeTitle, pinned: true, stack: [], pos: -1 };
    const open = (Array.isArray(saved.tabs) ? saved.tabs : [])
        .filter((t) => t && t.id && t.url && keyOf(t.url) !== homeKey)
        .slice(-MAX_TABS)
        .map((t) => ({ id: t.id, url: t.url, title: t.title || '', used: t.used || 0, stack: [], pos: -1 }));
    const all = () => [home, ...open];
    let active = null;
    const save = () => {
        try {
            sessionStorage.setItem(LIVE_KEY, JSON.stringify({
                seq, active: active?.id, at: location.href, tabs: open.map(({ id, url, title, used }) => ({ id, url, title, used })),
            }));
        } catch (e) { /* private mode */ }
    };
    const byOldest = (a, b) => (a.used || 0) - (b.used || 0);
    // The tab to close when a third is wanted: the one used longest ago,
    // never the one on screen.
    const leastUsed = () => open.filter((t) => t !== active).sort(byOldest)[0] || null;
    const dropped = (t) => window.toast(fill(T.tab_dropped, { old: t.title }), 'info');

    // This page's own content is the screen of one tab.
    const nativeKey = keyOf(location.href);
    let native = nativeKey === homeKey ? home : open.find((t) => keyOf(t.url) === nativeKey);
    if (!native) {
        native = { id: 't' + seq++, url: location.href, title: pageName(), stack: [], pos: -1 };
        if (open.length >= MAX_TABS) {
            const gone = [...open].sort(byOldest)[0];
            open.splice(open.indexOf(gone), 1);
            dropped(gone);
        }
        open.push(native);
    }
    native.url = location.href;
    if (native !== home) native.title = pageName();
    native.isNative = true;
    native.stack = [location.href];
    native.pos = 0;
    native.used = Date.now();
    active = native;

    // Where a tab's screen is now, kept for its back and forward.
    const record = (t, href) => {
        if (t.goingTo != null) { t.pos = t.goingTo; t.goingTo = null; }
        else if (t.stack[t.pos] !== href) { t.stack = t.stack.slice(0, t.pos + 1); t.stack.push(href); t.pos = t.stack.length - 1; }
        t.url = href;
    };

    // The frames, laid over the screen area.
    const host = document.createElement('div');
    host.id = 'app-frames';
    document.body.appendChild(host);
    const place = () => {
        const r = main.getBoundingClientRect();
        Object.assign(host.style, { left: r.left + 'px', top: r.top + 'px', width: r.width + 'px', height: r.height + 'px' });
    };
    const makeFrame = (t, name) => {
        const f = document.createElement('iframe');
        f.title = t.title || '';
        if (name) f.name = name;
        f.tab = t;
        f.addEventListener('load', () => frameLoaded(f));
        host.appendChild(f);
        return f;
    };
    const tabOf = (win) => all().find((t) => t.frame && t.frame.contentWindow === win);

    let nativeFrame = null;
    let formWatch = null;
    if (live) {
        place();
        new ResizeObserver(place).observe(main);
        window.addEventListener('resize', place);
        // Toasts stay in reach whichever tab is on screen.
        const toasts = document.getElementById('toast-stack');
        if (toasts) document.body.appendChild(toasts);
        // Forms on this page's own screen are sent into this frame, so sending
        // one does not reload the window and close the other tabs.
        nativeFrame = makeFrame(native, 'edutrust-native');
        const aim = (f) => { if (nativeFrame && !f.getAttribute('target') && main.contains(f)) f.setAttribute('target', 'edutrust-native'); };
        main.querySelectorAll('form').forEach(aim);
        formWatch = new MutationObserver((changes) => changes.forEach((c) => c.addedNodes.forEach((n) => {
            if (n.nodeType !== 1) return;
            if (n.tagName === 'FORM') aim(n);
            n.querySelectorAll?.('form').forEach(aim);
        })));
        formWatch.observe(main, { childList: true, subtree: true });
    }
    // Once this page's screen has been replaced, let it go.
    const freeNative = () => {
        if (native.freed) return;
        native.freed = true;
        formWatch?.disconnect();
        main.replaceChildren();
        // From now on the address follows the tab on screen.
        try { history.replaceState(history.state, '', active.url); } catch (e) { /* ignore */ }
    };

    // The busy bar follows the tab on screen.
    const syncBar = () => (active?.loading ? busy.start() : busy.stop());
    const busyTimer = {};
    const setBusy = (t, on) => {
        t.loading = on;
        clearTimeout(busyTimer[t.id]);
        // A download never finishes loading a page; stop waiting for it.
        if (on) busyTimer[t.id] = setTimeout(() => { t.loading = false; drawTabs(); if (t === active) syncBar(); }, 20000);
        drawTabs();
        if (t === active) syncBar();
    };

    const titleBar = document.querySelector('#app-titlebar .tb-title');
    const suffix = document.title.includes(' - ') ? document.title.slice(document.title.indexOf(' - ')) : '';
    const markMenus = (href) => {
        const k = keyOf(href);
        document.querySelectorAll('#app-menubar .mb-item').forEach((item) => {
            let any = false;
            item.querySelectorAll('.mb-link').forEach((a) => { const on = keyOf(a.href) === k; a.classList.toggle('current', on); any = any || on; });
            item.classList.toggle('current', any);
        });
    };
    const show = (t) => {
        const framed = !!t.frame;
        host.classList.toggle('on', framed);
        main.inert = framed;
        host.querySelectorAll('iframe').forEach((f) => f.classList.toggle('on', f === t.frame));
        if (titleBar) titleBar.textContent = t.title;
        document.title = t.title + suffix;
        markMenus(t.url);
        syncBar();
        // The address follows the tab on screen, so a refresh opens it; not
        // while this page's own screen is alive, whose forms may post to it.
        if (native.freed) { try { history.replaceState(history.state, '', t.url); } catch (e) { /* ignore */ } }
    };

    function drawTabs() {
        strip.replaceChildren();
        all().forEach((t) => {
            const a = document.createElement('a');
            a.href = t.url;
            a.className = 'app-tab' + (t === active ? ' active' : '') + (t.pinned ? ' pinned' : '') + (t.loading ? ' loading' : '');
            a.dataset.id = t.id;
            a.title = t.title;
            a.setAttribute('role', 'tab');
            a.setAttribute('aria-selected', String(t === active));
            const label = document.createElement('span');
            label.textContent = t.title || T.loading || '…';
            a.appendChild(label);
            if (!t.pinned) {
                const x = document.createElement('button');
                x.type = 'button';
                x.className = 'tab-x';
                x.textContent = '×';
                x.title = T.tab_close || 'Close this tab';
                x.setAttribute('aria-label', (T.tab_close || 'Close this tab') + ': ' + t.title);
                a.appendChild(x);
            }
            strip.appendChild(a);
            if (t === active) requestAnimationFrame(() => a.scrollIntoView({ inline: 'nearest', block: 'nearest' }));
        });
    }

    const activate = (t) => {
        if (!t) return;
        if (!live) { busy.start(); location.href = t.url; return; }
        active = t;
        t.used = Date.now();
        // A tab not loaded yet (after a refresh, or this page's own once let go) loads now.
        if (!t.frame && (!t.isNative || t.freed)) {
            t.frame = makeFrame(t);
            t.stack = [];
            t.pos = -1;
            setBusy(t, true);
            t.frame.src = t.url;
        }
        show(t);
        drawTabs();
        save();
        if (t.frame) { try { t.frame.contentWindow.focus(); } catch (e) { /* ignore */ } }
    };
    const closeTab = (t, keepActive = false) => {
        const i = open.indexOf(t);
        if (i < 0) return;
        open.splice(i, 1);
        t.frame?.remove();
        if (t.isNative) {
            freeNative();
            if (nativeFrame && nativeFrame !== t.frame) nativeFrame.remove();
            nativeFrame = null;
        }
        if (active === t && !keepActive) activate(open[i] || open[i - 1] || home);
        else { drawTabs(); save(); }
    };
    const labelFor = (href) => {
        const k = keyOf(href);
        return screens().find((s) => keyOf(s.url) === k)?.name || T.loading || '…';
    };
    // This page's own screen moves on, in its tab.
    const navigateNative = (href) => {
        if (!nativeFrame) { busy.start(); location.href = href; return; }
        setBusy(native, true);
        nativeFrame.src = href;
    };
    const loadIn = (t, href) => {
        if (t.frame) { setBusy(t, true); t.frame.contentWindow.location.href = href; }
        else if (t.isNative) navigateNative(href);
    };
    // Open a screen: its tab if it is open (moved to href when fresh), else a new one.
    const openUrl = async (href, fresh = false) => {
        if (!live) { busy.start(); location.href = href; return; }
        const key = keyOf(href);
        const have = key === homeKey ? home : open.find((x) => keyOf(x.url) === key);
        if (have) {
            activate(have);
            if (fresh && have.url !== href) loadIn(have, href);
            return;
        }
        const go = () => {
            const t = { id: 't' + seq++, url: href, title: labelFor(href), stack: [], pos: -1 };
            open.push(t);
            activate(t);
        };
        if (open.length < MAX_TABS) { go(); return; }
        const victim = leastUsed();
        if (!victim) return;
        const words = { new: labelFor(href), old: victim.title };
        if (await window.askAction(fill(T.tabs_full, words), { yes: fill(T.tabs_full_ok, words) })) {
            closeTab(victim, true);
            go();
        }
    };

    function frameLoaded(f) {
        const t = f.tab;
        if (!t) return;
        let w;
        let href;
        try { w = f.contentWindow; href = w.location.href; } catch (e) { return; }
        if (!href || href === 'about:blank') return;
        const d = w.document;
        // Signed out (the session ended, or signed out in this tab): the whole window goes to sign in.
        if (!d.getElementById('app-frame') && d.querySelector('input[type="password"]')) { location.href = href; return; }
        if (t.isNative && f === nativeFrame && !t.frame) { t.frame = f; freeNative(); }
        record(t, href);
        t.title = pageName(d) || t.title;
        f.title = t.title;
        const key = keyOf(href);
        if (t === home && key !== homeKey) {
            // Something sent on the Dashboard opened another screen: that is a tab of its own.
            setBusy(home, false);
            const nt = { id: 't' + seq++, url: href, title: t.title, frame: f, stack: home.stack, pos: home.pos, used: Date.now() };
            f.tab = nt;
            Object.assign(home, { frame: null, stack: [], pos: -1, url: HOME_URL, title: homeTitle });
            if (open.length >= MAX_TABS) {
                const gone = leastUsed() || open[0];
                closeTab(gone, true);
                dropped(gone);
            }
            open.push(nt);
            activate(nt);
            return;
        }
        if (t !== home && key === homeKey) {
            // A screen led back to the Dashboard: that is the pinned tab.
            setBusy(t, false);
            const homeAlive = home.frame || (home.isNative && !home.freed);
            open.splice(open.indexOf(t), 1);
            if (homeAlive) f.remove();
            else { home.frame = f; f.tab = home; home.stack = t.stack; home.pos = t.pos; }
            activate(home);
            return;
        }
        if (t === home) home.title = homeTitle;
        setBusy(t, false);
        if (t === active) show(t);
        drawTabs();
        save();
    }

    // Back, forward and refresh act on the tab on screen, and only on it.
    const step = (d) => {
        if (!live) { history.go(d); return; }
        const t = active;
        if (!t.frame) return;
        const p = t.pos + d;
        if (p < 0 || p >= t.stack.length) return;
        t.goingTo = p;
        setBusy(t, true);
        t.frame.contentWindow.location.replace(t.stack[p]);
    };
    const reloadTab = () => {
        if (!live) { location.reload(); return; }
        const t = active;
        if (t.frame) { setBusy(t, true); t.frame.contentWindow.location.reload(); }
        // This page's own screen reloads into its frame, which keeps the other tabs.
        else if (t.isNative) navigateNative(t.url);
    };
    const printTab = () => {
        if (live && active.frame) { active.frame.contentWindow.focus(); active.frame.contentWindow.print(); }
        else window.print();
    };

    strip.addEventListener('click', (e) => {
        const a = e.target.closest('.app-tab');
        const t = a && all().find((x) => x.id === a.dataset.id);
        if (!t) return;
        e.preventDefault();
        if (e.target.closest('.tab-x')) { e.stopPropagation(); closeTab(t); return; }
        activate(t);
    });
    strip.addEventListener('auxclick', (e) => {
        const a = e.target.closest('.app-tab:not(.pinned)');
        if (e.button !== 1 || !a) return;
        e.preventDefault();
        const t = all().find((x) => x.id === a.dataset.id);
        if (t) closeTab(t);
    });

    // Which links open a screen: this admin's own pages, opened plainly.
    // Downloads and exports leave the page where it is, so they are left alone.
    const screenLink = (a) => {
        if (!a || a.hasAttribute('download') || a.hasAttribute('data-no-tab')) return null;
        const tg = (a.getAttribute('target') || '').toLowerCase();
        if (tg && tg !== '_self') return null;
        const raw = (a.getAttribute('href') || '').trim();
        if (!raw || raw.startsWith('#') || /^(javascript|mailto|tel):/i.test(raw)) return null;
        let u;
        try { u = new URL(a.href, location.href); } catch (e) { return null; }
        if (u.origin !== location.origin || !/\/admin(\/|$)/.test(u.pathname)) return null;
        if (/\/(logout|keep-alive)(\/|$)|export|download|\.(pdf|xlsx?|csv|zip)$/i.test(u.pathname)) return null;
        return u.href;
    };

    if (live) {
        openScreen = (href) => { openUrl(href); syncBar(); };
        goHere = (href) => navigateNative(href);
        onScreenMoved = () => {
            if (native.freed) return;
            record(native, location.href);
            drawTabs();
            save();
        };

        document.addEventListener('click', (e) => {
            if (e.defaultPrevented || e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return;
            const a = e.target.closest?.('a[href]');
            if (!a || a.closest('#app-tabs')) return;
            const href = screenLink(a);
            if (!href) return;
            e.preventDefault();
            closeMenus();
            // The menus, the sidebar and the Dashboard open screens in tabs;
            // a link inside a screen moves that screen on, like a browser tab.
            if (a.closest(CHROME) || native === home) openUrl(href);
            else navigateNative(href);
            // The bar started for this click; it stays only if a screen is loading.
            syncBar();
        });
        document.addEventListener('submit', (e) => {
            const form = e.target;
            if (e.defaultPrevented || !(form instanceof HTMLFormElement)) return;
            if (form.getAttribute('target') === 'edutrust-native') { setBusy(native, true); return; }
            // Find a pupil, in the toolbar: the pupils screen, in its tab.
            if (form.closest('#app-toolbar') && (form.getAttribute('method') || 'get').toLowerCase() === 'get') {
                e.preventDefault();
                const u = new URL(form.action || location.href, location.href);
                u.search = new URLSearchParams([...new FormData(form)].filter(([, v]) => typeof v === 'string')).toString();
                openUrl(u.href, true);
                syncBar();
            }
        });

        // The screens in the frames reach the window through this.
        window.EDUTRUST_DESK = {
            palette: () => openPalette(),
            find: () => {
                const search = document.getElementById('global-pupil-search');
                if (search) { search.focus(); search.select(); }
            },
            menus: () => document.querySelector('#app-menubar .mb-top')?.focus(),
            tab: (n) => activate(all()[n - 1]),
            step,
            touch: () => { lastActivity = Date.now(); },
            busy: (win, on) => { const t = tabOf(win); if (t && !!t.loading !== on) setBusy(t, on); },
            moved: (win) => {
                const t = tabOf(win);
                if (!t) return;
                record(t, win.location.href);
                if (t === active) show(t);
                drawTabs();
                save();
            },
            link: (win, a) => {
                if (tabOf(win) !== home) return false;
                const href = screenLink(a);
                if (!href) return false;
                openUrl(href);
                return true;
            },
        };
    }

    tabsApi = { live, all, activate, step, reloadTab, printTab, frameOn: () => live && !!active.frame };
    drawTabs();
    save();
    // After a refresh, the tab that was on screen comes back on screen; a
    // screen asked for by its address (a bookmark, a link) stays on screen.
    if (live && saved.at === location.href && saved.active && saved.active !== active.id) activate(all().find((x) => x.id === saved.active));
}
startTabs();

// ── Toolbar and keys ──
document.addEventListener('click', (e) => {
    const b = e.target.closest?.('[data-tb]');
    if (!b) return;
    const act = b.dataset.tb;
    if (act === 'back') { if (tabsApi) tabsApi.step(-1); else history.back(); }
    else if (act === 'forward') { if (tabsApi) tabsApi.step(1); else history.forward(); }
    else if (act === 'reload') { if (tabsApi) tabsApi.reloadTab(); else location.reload(); }
    else if (act === 'print') { if (tabsApi) tabsApi.printTab(); else window.print(); }
    else if (act === 'palette') window.openPalette?.();
});

document.addEventListener('keydown', (e) => {
    if (!isDesk() || e.defaultPrevented) return;
    const ctrl = e.ctrlKey || e.metaKey;
    // F10 reaches the menus, as in a Windows program.
    if (e.key === 'F10' && !e.shiftKey) {
        e.preventDefault();
        document.querySelector('#app-menubar .mb-top')?.focus();
        return;
    }
    // Alt+1 … Alt+9: the tab in that place.
    if (e.altKey && !ctrl && /^[1-9]$/.test(e.key)) {
        const t = tabsApi?.all()[Number(e.key) - 1];
        if (t) { e.preventDefault(); tabsApi.activate(t); }
        return;
    }
    if (!tabsApi?.live) return;
    // Alt+← and Alt+→: back and forward in the tab on screen.
    if (e.altKey && !ctrl && (e.key === 'ArrowLeft' || e.key === 'ArrowRight')) {
        e.preventDefault();
        tabsApi.step(e.key === 'ArrowLeft' ? -1 : 1);
        return;
    }
    // F5 and Ctrl+P act on the screen in the tab, not on the whole window.
    const k = (e.key || '').toLowerCase();
    if (tabsApi.frameOn() && ((e.key === 'F5' && !ctrl && !e.shiftKey) || (ctrl && !e.shiftKey && !e.altKey && k === 'r'))) {
        e.preventDefault();
        tabsApi.reloadTab();
    } else if (tabsApi.frameOn() && ctrl && !e.shiftKey && !e.altKey && k === 'p') {
        e.preventDefault();
        tabsApi.printTab();
    }
});

// Inside a tab: the window's keys, and the Dashboard's links open tabs.
if (desk) {
    document.addEventListener('keydown', (e) => {
        if (e.defaultPrevented) return;
        const ctrl = e.ctrlKey || e.metaKey;
        const k = (e.key || '').toLowerCase();
        if (e.key === 'F10' && !e.shiftKey) { e.preventDefault(); desk.menus(); }
        else if (e.altKey && !ctrl && /^[1-9]$/.test(e.key)) { e.preventDefault(); desk.tab(Number(e.key)); }
        else if (e.altKey && !ctrl && (e.key === 'ArrowLeft' || e.key === 'ArrowRight')) { e.preventDefault(); desk.step(e.key === 'ArrowLeft' ? -1 : 1); }
        // Refresh and print this tab's screen, not the whole window.
        else if ((e.key === 'F5' && !ctrl && !e.shiftKey) || (ctrl && !e.shiftKey && !e.altKey && k === 'r')) { e.preventDefault(); busy.start(); location.reload(); }
        else if (ctrl && !e.shiftKey && !e.altKey && k === 'p') { e.preventDefault(); window.print(); }
    });
    document.addEventListener('click', (e) => {
        if (e.defaultPrevented || e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return;
        const a = e.target.closest?.('a[href]');
        if (a && desk.link(window, a)) {
            e.preventDefault();
            // The bar started for a page change that is not happening here.
            busy.stop();
        }
    });
}
