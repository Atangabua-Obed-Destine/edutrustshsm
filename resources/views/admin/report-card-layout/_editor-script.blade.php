{{-- The arranging screen's workings, shared by report cards and transcripts: reads #cl-data, draws the parts and asks D.sample for the sample. --}}
<script>
(function () {
    const D = JSON.parse(document.getElementById('cl-data').textContent), say = D.say;
    const $ = function (id) { return document.getElementById(id); };
    let L = D.layout, open = null, before = [], dirty = false, timer = null, asked = 0;

    // ---- small helpers
    function el(tag, set, kids) {
        const e = document.createElement(tag);
        Object.entries(set || {}).forEach(function ([k, v]) {
            if (k === 'on') Object.entries(v).forEach(function ([n, f]) { e.addEventListener(n, f); });
            else if (k in e && k !== 'list') e[k] = v;
            else e.setAttribute(k, v);
        });
        (kids || []).forEach(function (c) { if (c) e.append(c); });
        return e;
    }
    // One change: kept for Undo, then drawn. Typing in one box is one change.
    let typing = null;
    function change(what, box) {
        if (! box || typing !== box) before.push(JSON.stringify(L));
        if (before.length > 60) before.shift();
        typing = box || null;
        what();
        dirty = true;
        $('cl-undo').disabled = false;
        if (! box) draw();
        sample();
    }
    function move(list, from, to) {
        if (from === to || to < 0 || to >= list.length) return;
        change(function () { list.splice(to, 0, list.splice(from, 1)[0]); });
    }
    function button(text, label, click, off) {
        return el('button', { type: 'button', className: 'cl-btn', textContent: text, title: label, ariaLabel: label, disabled: !! off, on: { click: click } });
    }
    function pick(options, value, change, label) {
        const s = el('select', { ariaLabel: label || '', on: { change: function () { change(s.value); } } });
        // Entries, not keys: a list of numbers keeps the order it was given in.
        options.forEach(function ([v, t]) { s.append(el('option', { value: v, textContent: t })); });
        s.value = String(value);
        return s;
    }
    function check(text, on, change, off) {
        return el('label', {}, [el('input', { type: 'checkbox', checked: on, disabled: !! off, on: { change: function () { change(this.checked); } } }), document.createTextNode(text)]);
    }
    // Moved by its handle; a list takes only what is its own.
    let held = null;
    function draggable(row, list, thing) {
        const grip = el('span', { className: 'cl-grip', textContent: '⠿', title: say.drag, 'aria-hidden': 'true' });
        grip.addEventListener('mousedown', function () { row.draggable = true; });
        grip.addEventListener('mouseup', function () { row.draggable = false; });
        row.addEventListener('dragstart', function (e) { e.stopPropagation(); held = { list: list, thing: thing }; e.dataTransfer.effectAllowed = 'move'; e.dataTransfer.setData('text/plain', ''); row.classList.add('drag'); });
        row.addEventListener('dragend', function () { held = null; row.draggable = false; row.classList.remove('drag'); });
        row.addEventListener('dragover', function (e) { if (held && held.list === list && held.thing !== thing) { e.preventDefault(); e.stopPropagation(); row.classList.add('over'); } });
        row.addEventListener('dragleave', function () { row.classList.remove('over'); });
        row.addEventListener('drop', function (e) {
            if (! held || held.list !== list) return;
            e.preventDefault(); e.stopPropagation(); row.classList.remove('over');
            const from = list.indexOf(held.thing), to = list.indexOf(thing);
            move(list, from, from < to ? to - 1 : to);
        });
        return grip;
    }
    // Up and down pass over what is not on the card.
    function step(list, thing, by) {
        let to = list.indexOf(thing) + by;
        while (list[to] && ! list[to].on) to += by;
        return list[to] ? to : -1;
    }

    // ---- what can be chosen
    function drawPage() {
        const box = $('cl-page');
        box.replaceChildren();
        Object.entries(D.page).forEach(function ([what, [name, may]]) {
            box.append(el('div', { className: 'cl-pick' }, [el('span', { textContent: name }), pick(Object.entries(may), L.page[what], function (v) { change(function () { L.page[what] = v; }); }, name)]));
        });
    }

    function panel(p, known) {
        const printed = D.printed[p.part], box = el('div', { className: 'cl-panel' });
        if (known.title) {
            const title = el('input', { type: 'text', value: p.title || '', placeholder: printed.title, maxLength: 120, style: 'width:100%;', ariaLabel: say.heading });
            title.addEventListener('input', function () { change(function () { p.title = title.value || null; }, title); });
            box.append(el('div', {}, [el('div', { textContent: say.heading }), title]));
            if (! ['title', 'next_term', 'printed_on'].includes(p.part)) box.append(check(say.printHeading, p.heading, function (on) { change(function () { p.heading = on; }); }));
        }
        if ('text' in known) {
            const text = el('textarea', { value: p.text || '', placeholder: printed.text || '', maxLength: 600, rows: 3, style: 'width:100%;', ariaLabel: say.words });
            text.addEventListener('input', function () { change(function () { p.text = text.value || null; }, text); });
            box.append(el('div', {}, [el('div', { textContent: say.words }), text]));
        }
        Object.entries(known.choices || {}).forEach(function ([choice, [name, may]]) {
            box.append(el('div', { className: 'cl-pick' }, [el('span', { textContent: name }), pick(Object.entries(may), p.choices[choice], function (v) { change(function () { p.choices[choice] = v; }); }, name)]));
        });
        if (p.part !== 'letterhead' && p.part !== 'subjects' && p.part !== 'areas') box.append(check(say.frame, p.frame, function (on) { change(function () { p.frame = on; }); }));
        if (p.items.length) {
            const list = el('div', {}, [el('div', { textContent: known.columns ? say.columns : say.lines })]);
            p.items.forEach(function (i) {
                const name = known.items[i.item], must = (known.needs || []).includes(i.item), row = el('div', { className: 'cl-item' + (i.on ? '' : ' off') });
                row.append(draggable(row, p.items, i));
                row.append(el('input', { type: 'checkbox', checked: i.on, disabled: must, title: must ? say.must : name, ariaLabel: name, on: { change: function () { const on = this.checked; change(function () { i.on = on; }); } } }));
                if (i.on && ! (known.silent || []).includes(i.item)) {
                    const label = el('input', { type: 'text', value: i.label || '', placeholder: p.part === 'title' ? name : printed.items[i.item], maxLength: 80, title: name + ' — ' + say.own, ariaLabel: name + ' — ' + say.own });
                    label.addEventListener('input', function () { change(function () { i.label = label.value || null; }, label); });
                    row.append(label);
                    if (known.columns) row.append(pick([['narrow', say.narrow], ['normal', say.normal], ['wide', say.wide]], i.size, function (v) { change(function () { i.size = v; }); }, say.width));
                } else {
                    row.append(el('span', { className: 'cl-what', textContent: name }));
                }
                if (i.on) {
                    const up = step(p.items, i, -1), down = step(p.items, i, 1);
                    row.append(button('↑', say.up, function () { move(p.items, p.items.indexOf(i), up); }, up < 0), button('↓', say.down, function () { move(p.items, p.items.indexOf(i), down); }, down < 0));
                }
                list.append(row);
            });
            box.append(list);
        }
        return box;
    }

    function draw() {
        const on = $('cl-on'), off = $('cl-off');
        on.replaceChildren();
        off.replaceChildren();
        let taken = 100;
        L.parts.forEach(function (p) {
            const known = D.parts[p.part];
            if (! p.on) {
                off.append(el('div', { className: 'cl-part' }, [el('div', { className: 'cl-row' }, [el('span', { className: 'cl-name', textContent: known.name }),
                    button('+', say.add, function () {
                        change(function () {
                            // Last on the card, before those that are not on it.
                            L.parts.splice(L.parts.indexOf(p), 1);
                            p.on = true;
                            let end = -1;
                            L.parts.forEach(function (q, n) { if (q.on) end = n; });
                            L.parts.splice(end + 1, 0, p);
                            // One that had nothing on it would print nothing.
                            if (p.items.length && ! p.items.some(function (i) { return i.on; })) p.items.forEach(function (i) { i.on = true; });
                            open = p.part;
                        });
                        show(p.part);
                    })])]));
                return;
            }
            const beside = taken + p.width <= 100;
            taken = beside ? taken + p.width : p.width;
            const row = el('div', { className: 'cl-part' + (beside ? ' beside' : '') + (open === p.part ? ' open' : ''), id: 'cl-part-' + p.part });
            const up = step(L.parts, p, -1), down = step(L.parts, p, 1);
            row.append(el('div', { className: 'cl-row' }, [
                draggable(row, L.parts, p),
                el('button', { type: 'button', className: 'cl-name', ariaExpanded: String(open === p.part), on: { click: function () { open = open === p.part ? null : p.part; draw(); mark(); } } },
                    [document.createTextNode(known.name), beside ? el('small', { textContent: say.beside }) : null]),
                known.wide ? null : pick(D.widthList, p.width, function (v) { change(function () { p.width = Number(v); }); }, say.width),
                button('↑', say.up, function () { move(L.parts, L.parts.indexOf(p), up); }, up < 0),
                button('↓', say.down, function () { move(L.parts, L.parts.indexOf(p), down); }, down < 0),
                button('×', known.always ? say.must : say.off, function () { change(function () { p.on = false; if (open === p.part) open = null; }); }, known.always),
            ]));
            if (open === p.part) row.append(panel(p, known));
            on.append(row);
        });
        if (! off.children.length) off.append(el('p', { className: 'text-xs text-gray-500', textContent: say.none }));
        drawPage();
    }
    function show(part) {
        const row = $('cl-part-' + part);
        if (row) row.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
        mark();
    }

    // ---- the sample
    const frame = $('cl-frame');
    function page() { return frame.contentDocument; }
    function sample() {
        clearTimeout(timer);
        timer = setTimeout(async function () {
            const mine = ++asked;
            $('cl-sheet').classList.add('busy');
            try {
                const answer = await fetch(D.sample, {
                    method: 'POST', credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'text/html', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content },
                    body: JSON.stringify({ scope: D.scope, card: D.card, layout: L }),
                });
                const html = await answer.text();
                if (mine !== asked) return;
                if (! answer.ok || answer.redirected || ! html.includes('class="page"')) throw new Error(answer.status);
                // Put in place of the last one, so that it does not blink.
                page().documentElement.innerHTML = new DOMParser().parseFromString(html, 'text/html').documentElement.innerHTML;
                fit();
                setTimeout(fit, 250);
            } catch (e) {
                if (mine === asked) { $('cl-sides').textContent = say.failed; $('cl-sides').style.color = '#b91c1c'; }
            }
            if (mine === asked) $('cl-sheet').classList.remove('busy');
        }, 250);
    }
    function fit() {
        const sheet = page() && page().querySelector('.page');
        if (! sheet) return;
        page().body.style.background = '#fff';
        const side = L.page.turn === 'landscape' || (L.page.turn === 'auto' && !! D.wide), wide = side ? 1123 : 794, high = side ? 794 : 1123, margin = 76;
        frame.style.width = wide + 'px';
        sheet.style.minHeight = '0';
        const inside = sheet.scrollHeight - margin, sides = Math.max(1, Math.ceil((inside - 4) / (high - margin)));
        sheet.style.minHeight = '';
        const tall = Math.max(high, sheet.scrollHeight);
        frame.style.height = tall + 'px';
        const by = Math.min(1, ($('cl-sheet').clientWidth - 26) / wide);
        frame.style.transform = 'scale(' + by + ')';
        $('cl-fit').style.width = wide * by + 'px';
        $('cl-fit').style.height = tall * by + 'px';
        $('cl-sides').textContent = sides === 1 ? say.one : sides === 2 ? say.two : say.more.replace(':n', sides);
        $('cl-sides').style.color = sides === 1 ? '#166534' : '#92400e';
        mark();
    }
    function mark() {
        if (! page()) return;
        page().querySelectorAll('[data-part]').forEach(function (e) {
            e.style.cursor = 'pointer';
            e.style.outline = e.dataset.part === open ? '2px solid #2563eb' : '';
            e.style.outlineOffset = '2px';
        });
    }
    function press(e) {
        const part = e.target.closest('[data-part]');
        if (! part) return;
        e.preventDefault();
        open = part.dataset.part;
        draw();
        show(open);
    }
    window.addEventListener('resize', fit);

    // ---- keep and undo
    $('cl-undo').addEventListener('click', function () {
        if (! before.length) return;
        L = JSON.parse(before.pop());
        typing = null;
        this.disabled = ! before.length;
        dirty = before.length > 0;
        draw();
        sample();
    });
    $('cl-save').addEventListener('submit', function () { $('cl-layout').value = JSON.stringify(L); dirty = false; });
    window.addEventListener('beforeunload', function (e) { if (dirty) e.preventDefault(); });

    // Widest first: an object of numbers would come smallest first.
    D.widthList = Object.entries(D.widths).sort(function (a, b) { return b[0] - a[0]; });
    draw();
    // With its document type: without one a browser draws tables by old rules, in another size of writing.
    frame.addEventListener('load', function () { page().addEventListener('click', press); sample(); }, { once: true });
    frame.srcdoc = '<!DOCTYPE html><html><head><title></title></head><body></body></html>';
})();
</script>
