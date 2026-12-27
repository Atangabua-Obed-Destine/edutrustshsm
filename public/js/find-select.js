/*
 * Type to find in a long list (review C2, V1, V3). Any <select data-find>
 * gets a find box: typing a code or part of a name keeps only the matching
 * choices and shows the first one.
 *
 * - Emptying the box, or Escape, puts back the choice held before typing.
 * - A search that matches nothing leaves the choice alone.
 * - <select data-find="toggle"> keeps the box shut behind a small "Find"
 *   button, for pages with many lists (mappings): only the list in use opens.
 *
 * Works on lists added later by script (journal lines), and on phones:
 * options are taken out, not just hidden, since iPhones show hidden options.
 */
(function () {
    var me = document.currentScript;
    var label = (me && me.dataset.label) || 'Type to find';
    var findWord = (me && me.dataset.find) || 'Find';
    var noneWord = (me && me.dataset.none) || 'No match';

    function fold(s) {
        return String(s || '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '');
    }

    function enhance(sel) {
        if (sel.dataset.findReady || sel.multiple) return;
        sel.dataset.findReady = '1';
        var toggle = sel.dataset.find === 'toggle';
        var all = Array.prototype.slice.call(sel.options).map(function (o) {
            return { node: o, text: fold(o.text) };
        });
        var held = null;

        var box = document.createElement('input');
        box.type = 'search';
        box.placeholder = label;
        box.setAttribute('aria-label', label);
        box.autocomplete = 'off';
        box.className = 'find-select w-full px-2 py-1 mb-1 border border-gray-200 rounded text-xs';
        sel.parentNode.insertBefore(box, sel);

        var none = document.createElement('p');
        none.className = 'text-xs text-amber-700 mb-1';
        none.textContent = noneWord;
        none.hidden = true;
        sel.parentNode.insertBefore(none, sel);

        var button = null;
        if (toggle) {
            box.hidden = true;
            button = document.createElement('button');
            button.type = 'button';
            button.className = 'find-open text-xs text-blue-600 hover:underline' + (sel.parentNode.querySelector('[data-find-slot]') ? '' : ' mb-1');
            button.textContent = findWord;
            button.setAttribute('aria-label', findWord);
            // At the right end of the label line when the page left a place for it.
            var slot = sel.parentNode.querySelector('[data-find-slot]');
            if (slot) slot.appendChild(button);
            else sel.parentNode.insertBefore(button, box);
            button.addEventListener('click', function () {
                box.hidden = false;
                button.hidden = true;
                box.focus();
            });
        }

        function showAll() {
            sel.textContent = '';
            all.forEach(function (o) { sel.appendChild(o.node); });
        }

        function put(value) {
            var before = sel.value;
            sel.value = value;
            if (sel.value !== before) sel.dispatchEvent(new Event('change', { bubbles: true }));
        }

        function close() {
            if (!toggle) return;
            box.hidden = true;
            button.hidden = false;
        }

        box.addEventListener('focus', function () {
            if (held === null) held = sel.value;
        });

        box.addEventListener('input', function () {
            if (held === null) held = sel.value;
            var q = fold(box.value.trim());
            if (!q) {
                none.hidden = true;
                showAll();
                put(held);
                return;
            }
            var hits = all.filter(function (o) { return o.node.value !== '' && o.text.indexOf(q) !== -1; });
            if (!hits.length) {
                // Nothing matches: the list and the choice stay as they were.
                none.hidden = false;
                showAll();
                put(held);
                return;
            }
            none.hidden = true;
            sel.textContent = '';
            all.forEach(function (o) {
                if (o.node.value === '' || hits.indexOf(o) !== -1) sel.appendChild(o.node);
            });
            var keep = hits.some(function (o) { return o.node.value === held && held !== ''; });
            put(keep ? held : hits[0].node.value);
        });

        box.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') {
                // Enter keeps what is shown and moves on; it does not send the form.
                e.preventDefault();
                held = null;
                sel.focus();
            } else if (e.key === 'Escape') {
                e.preventDefault();
                box.value = '';
                none.hidden = true;
                showAll();
                if (held !== null) put(held);
                held = null;
                close();
                sel.focus();
            }
        });

        // Leaving an empty box forgets the held choice. With a search still
        // typed it is kept, so emptying the box later still puts it back.
        box.addEventListener('blur', function () {
            if (!box.value.trim()) { held = null; none.hidden = true; close(); }
        });

        // A choice made in the list itself is the one held from now on.
        sel.addEventListener('change', function (e) {
            if (e.isTrusted) held = null;
        });
    }

    function scan(root) {
        if (!root.querySelectorAll) return;
        if (root.matches && root.matches('select[data-find]')) enhance(root);
        root.querySelectorAll('select[data-find]').forEach(enhance);
    }

    function start() {
        scan(document);
        new MutationObserver(function (changes) {
            changes.forEach(function (c) { c.addedNodes.forEach(scan); });
        }).observe(document.body, { childList: true, subtree: true });
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
    else start();
})();
