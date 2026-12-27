/*
 * Type to find in a long list (review C2). Any <select data-find> gets a small
 * box above it: typing a code or part of a name keeps only the matching
 * choices and picks the first one. Works on lists added later by script
 * (journal lines), and on phones: options are taken out, not just hidden,
 * since iPhones show hidden options anyway.
 */
(function () {
    var me = document.currentScript;
    var label = (me && me.dataset.label) || 'Type to find';

    function fold(s) {
        return String(s || '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '');
    }

    function enhance(sel) {
        if (sel.dataset.findReady || sel.multiple) return;
        sel.dataset.findReady = '1';
        var all = Array.prototype.slice.call(sel.options).map(function (o) {
            return { node: o, text: fold(o.text) };
        });
        var box = document.createElement('input');
        box.type = 'search';
        box.placeholder = sel.dataset.find || label;
        box.setAttribute('aria-label', box.placeholder);
        box.autocomplete = 'off';
        box.className = 'find-select w-full px-2 py-1 mb-1 border border-gray-200 rounded text-xs';
        sel.parentNode.insertBefore(box, sel);

        box.addEventListener('input', function () {
            var q = fold(box.value.trim());
            var was = sel.value, first = null, keep = false;
            sel.textContent = '';
            all.forEach(function (o) {
                var empty = o.node.value === '';
                var hit = !q || empty || o.text.indexOf(q) !== -1;
                if (!hit) return;
                sel.appendChild(o.node);
                if (!empty && !first) first = o.node;
                if (o.node.value === was) keep = true;
            });
            if (keep && was !== '') sel.value = was;
            else if (q && first) sel.value = first.value;
            else sel.value = keep ? was : '';
            if (sel.value !== was) sel.dispatchEvent(new Event('change', { bubbles: true }));
        });
        // Enter picks what is shown and moves on; it does not send the form.
        box.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') { e.preventDefault(); sel.focus(); }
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
