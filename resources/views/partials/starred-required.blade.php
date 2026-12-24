{{--
    A starred box is a required box, while it is shown (paxhitestbed round 4, R2).

    Most starred boxes on the stepped forms carried no `required`, so a step's
    check passed and the form went on to fail at the end, or not at all. This
    marks the box under every starred label as required, and only while the
    level or class shown keeps it visible (a box hidden for nursery never
    blocks the form). A step being hidden does not count: only the field's own
    containers up to its step panel. Call syncStarredRequired() before
    checking a step and before submitting; it also runs on every change.

    Parameters: $form (form id), $star (selector of the star), $panel (step panel selector).
--}}
<script>
(function () {
    const form = document.getElementById(@json($form));
    if (!form) return;

    function shownInItsStep(el) {
        for (let node = el; node && node !== form; node = node.parentElement) {
            if (node.matches(@json($panel))) return true;
            if (getComputedStyle(node).display === 'none' || node.hidden) return false;
        }
        return true;
    }

    window.syncStarredRequired = function () {
        form.querySelectorAll(@json($star)).forEach(function (star) {
            const label = star.closest('label') || star.parentElement;
            const box = label && label.parentElement && label.parentElement.querySelector('input:not([type=hidden]):not([type=checkbox]):not([type=radio]), select, textarea');
            if (!box || box.dataset.optional === '1') return;
            box.required = shownInItsStep(box);
        });
    };

    form.addEventListener('change', function () { setTimeout(window.syncStarredRequired, 0); });
    document.addEventListener('DOMContentLoaded', window.syncStarredRequired);
    window.syncStarredRequired();
})();
</script>
