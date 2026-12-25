{{--
    The review dialog every posting action goes through (paxhitestbed parity).

    The admin layout includes it on every screen; a page that includes it too
    is harmless (@once).

    Two ways in:

    1. A trigger button (supplier bills and payments, bank reconciliation,
       month close and reopen, journal reversal), carrying:
        data-review-url     where the preview comes from (GET), or, with
        data-review-form    the id of a form whose fields are POSTed to the url
        data-confirm-form   the id of the form that confirming submits
        data-confirm-label  the confirm button's text
        data-confirm-check  the wording of the tick box (optional)
        data-confirm-tone   "danger" for a void or a reversal (optional)
        data-needs-reason   "1" when a reason must be typed first; it is copied
                            into the confirm form's field named by
        data-reason-field   (default "reason")

    2. A form marked data-review="<what the person confirms>" (payroll, tax,
       loans, transfers, deposits, journal posting, year end; the list is
       config/review.php). Or a submit button marked so, when only that button
       posts money (bulk payroll's Pay). Submitting opens this dialog instead;
       the preview is the form's own request replayed and rolled back
       (Admin\ReviewController::dryRun). Optional on the same element:
        data-review-label   the confirm button's text
        data-review-tone    "danger" for a void or a reversal
        data-review-reason  "1" when a reason must be typed first, copied into
                            the field named by data-review-reason-field
                            (default "reason")
       The review replaces the form's data-ask and data-confirm: neither opens
       for a form under review.

    Confirm needs all of: the preview reports no problem, the box is ticked,
    and the reason when one is asked for. Confirming adds reviewed=1 to the
    form; the server refuses the action without it (RequireReview, or the
    controller's own check).
--}}
@once
<div id="review-dialog" style="z-index: 10055" class="fixed inset-0 hidden items-center justify-center bg-black/40 p-4" role="dialog" aria-modal="true" aria-labelledby="review-dialog-title">
    <div class="w-full max-w-4xl max-h-[90vh] flex flex-col rounded-xl bg-white shadow-2xl">
        <div class="flex items-center justify-between border-b border-gray-200 px-5 py-3">
            <h3 id="review-dialog-title" class="text-base font-semibold text-gray-900">{{ __('Review before confirming') }}</h3>
            <button type="button" data-review-close class="rounded p-1 text-gray-400 hover:text-gray-700" aria-label="{{ __('Close') }}">&times;</button>
        </div>
        <div class="overflow-y-auto px-5 py-4 space-y-4">
            <div id="review-body"></div>
            <div id="review-reason" class="hidden">
                <label for="review-reason-input" class="block text-sm font-medium text-gray-700 mb-1">{{ __('Reason') }} <span class="text-red-600">*</span></label>
                <textarea id="review-reason-input" rows="2" maxlength="1000" class="w-full rounded-lg border border-gray-300 text-sm px-3 py-2"></textarea>
            </div>
            <label class="flex items-start gap-2 text-sm text-gray-700">
                <input type="checkbox" id="review-check" class="mt-0.5 rounded border-gray-300" disabled>
                <span id="review-check-label"></span>
            </label>
        </div>
        <div class="flex justify-end gap-2 border-t border-gray-100 bg-gray-50 px-5 py-3 rounded-b-xl">
            <button type="button" data-review-close class="rounded-lg border border-gray-300 bg-white px-4 py-1.5 text-sm text-gray-700 hover:bg-gray-100">{{ __('Go back and change') }}</button>
            <button type="button" id="review-confirm" disabled class="rounded-lg px-4 py-1.5 text-sm font-semibold text-white disabled:opacity-40 disabled:cursor-not-allowed"></button>
        </div>
    </div>
</div>

@push('scripts')
<script>
(function () {
    const T = {
        checking: @js(__('Checking…')),
        failed: @js(__('The check could not be run.')),
        forbidden: @js(__('You are not allowed to do this.')),
        confirm: @js(__('Confirm')),
        confirmPost: @js(__('Confirm and post')),
        working: @js(__('Working…')),
        check: @js(__('I have checked the entry above and confirm it is correct.')),
    };
    const DRY_RUN = @js(route('admin.review.dry-run'));
    const dialog = document.getElementById('review-dialog');
    const body = document.getElementById('review-body');
    const confirmBtn = document.getElementById('review-confirm');
    const reasonBox = document.getElementById('review-reason');
    const reasonInput = document.getElementById('review-reason-input');
    const check = document.getElementById('review-check');
    const checkLabel = document.getElementById('review-check-label');

    // What is being reviewed: { url, body, confirmForm, submitter, label,
    // tone, check, needsReason, reasonField }.
    let current = null;

    const previewOk = () => body.querySelector('.review-preview')?.dataset.ok === '1';

    function refresh() {
        const ok = previewOk();
        // Nothing to vouch for while the action would be refused.
        check.disabled = !ok;
        if (!ok) check.checked = false;
        confirmBtn.disabled = !ok || !check.checked || (!!current?.needsReason && reasonInput.value.trim() === '');
    }

    function message(text) {
        body.innerHTML = '<div class="review-preview" data-ok="0"><p class="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-800"></p></div>';
        body.querySelector('p').textContent = text;
    }

    function close() {
        dialog.classList.add('hidden');
        dialog.classList.remove('flex');
        current = null;
    }

    async function open(cfg) {
        current = cfg;
        body.innerHTML = '';
        const wait = document.createElement('p');
        wait.className = 'text-sm text-gray-500';
        wait.textContent = T.checking;
        body.appendChild(wait);
        confirmBtn.textContent = cfg.label || T.confirm;
        confirmBtn.className = 'rounded-lg px-4 py-1.5 text-sm font-semibold text-white disabled:opacity-40 disabled:cursor-not-allowed '
            + (cfg.tone === 'danger' ? 'bg-red-600 hover:bg-red-700' : 'bg-slate-800 hover:bg-slate-900');
        checkLabel.textContent = cfg.check || T.check;
        check.checked = false;
        reasonInput.value = '';
        reasonBox.classList.toggle('hidden', !cfg.needsReason);
        refresh();
        dialog.classList.remove('hidden');
        dialog.classList.add('flex');

        try {
            const res = await fetch(cfg.url, {
                method: cfg.body ? 'POST' : 'GET',
                body: cfg.body || undefined,
                headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'text/html, application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '' },
                credentials: 'same-origin',
            });
            if (current !== cfg) return;
            if (res.ok) {
                body.innerHTML = await res.text();
            } else if (res.status === 422) {
                const data = await res.json().catch(() => ({}));
                message(Object.values(data.errors || {}).map((m) => m[0]).join(' ') || data.message || T.failed);
            } else {
                message(res.status === 403 ? T.forbidden : T.failed);
            }
        } catch (err) {
            if (current !== cfg) return;
            message(T.failed);
        }
        refresh();
    }

    // 1. Trigger buttons.
    document.addEventListener('click', function (e) {
        const trigger = e.target.closest('[data-review-url]');
        if (!trigger) return;
        e.preventDefault();

        const formId = trigger.dataset.reviewForm;
        const source = formId ? document.getElementById(formId) : null;
        if (source && !source.reportValidity()) return;

        open({
            url: trigger.dataset.reviewUrl,
            body: source ? new FormData(source) : null,
            confirmForm: document.getElementById(trigger.dataset.confirmForm),
            submitter: null,
            label: trigger.dataset.confirmLabel,
            tone: trigger.dataset.confirmTone,
            check: trigger.dataset.confirmCheck,
            needsReason: trigger.dataset.needsReason === '1',
            reasonField: trigger.dataset.reasonField || 'reason',
        });
    });

    // 2. Forms (or submit buttons) marked data-review. Caught on the window,
    // before the document's own submit guards, so data-ask, data-confirm and
    // the busy guard never see a form that is going to its review instead.
    function formData(form, submitter) {
        if (!submitter) return new FormData(form);
        try {
            return new FormData(form, submitter);
        } catch (err) {
            const data = new FormData(form);
            if (submitter.name) data.append(submitter.name, submitter.value);
            return data;
        }
    }

    window.addEventListener('submit', function (e) {
        const form = e.target;
        if (!(form instanceof HTMLFormElement)) return;
        const submitter = e.submitter || null;
        const reviewer = submitter && submitter.hasAttribute('data-review') ? submitter
            : (form.hasAttribute('data-review') ? form : null);
        if (!reviewer) return;

        e.preventDefault();
        e.stopImmediatePropagation();
        if (!form.noValidate && !form.reportValidity()) return;

        // getAttribute: a field named "action" or "method" would shadow form.action.
        const data = formData(form, submitter);
        const spoofed = data.get('_method');
        data.delete('_method');
        data.delete('reviewed');
        data.set('_review_target', new URL(form.getAttribute('action') || location.href, location.href).href);
        data.set('_review_method', String(spoofed || form.getAttribute('method') || 'POST').toUpperCase());

        open({
            url: DRY_RUN,
            body: data,
            confirmForm: form,
            submitter: submitter,
            label: reviewer.dataset.reviewLabel || T.confirmPost,
            tone: reviewer.dataset.reviewTone,
            check: reviewer.dataset.review || T.check,
            needsReason: reviewer.dataset.reviewReason === '1',
            reasonField: reviewer.dataset.reviewReasonField || 'reason',
        });
    }, true);

    dialog.querySelectorAll('[data-review-close]').forEach((b) => b.addEventListener('click', close));
    dialog.addEventListener('click', (e) => { if (e.target === dialog) close(); });
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && current) close(); });
    reasonInput.addEventListener('input', refresh);
    check.addEventListener('change', refresh);

    confirmBtn.addEventListener('click', function () {
        if (confirmBtn.disabled || !current || !check.checked) return;
        const form = current.confirmForm;
        if (!form) return;
        const put = (name, value, hiddenOnly) => {
            let field = form.querySelector((hiddenOnly ? 'input[type="hidden"]' : '') + '[name="' + name + '"]');
            if (!field) {
                field = document.createElement('input');
                field.type = 'hidden';
                field.name = name;
                form.appendChild(field);
            }
            field.value = value;
        };
        if (current.needsReason) put(current.reasonField, reasonInput.value.trim());
        // Sent without a submitter below, so the button's own name and value
        // (bulk payroll's action=pay) go as a field.
        if (current.submitter && current.submitter.name) put(current.submitter.name, current.submitter.value, true);
        put('reviewed', '1');
        confirmBtn.disabled = true;
        confirmBtn.textContent = T.working;
        window.shellBusy?.start();
        // On a page opened directly, the tabs send its forms into a frame and
        // the page itself stays: close this once the answer is there, or it
        // reads "Working…" over money that is already saved.
        const frame = form.getAttribute('target') ? [...document.querySelectorAll('iframe')].find((f) => f.name === form.getAttribute('target')) : null;
        frame?.addEventListener('load', close, { once: true });
        // Submitted as-is: the data-ask, data-confirm and busy guards are for
        // forms posted without a review, and this one has had its review.
        HTMLFormElement.prototype.submit.call(form);
    });
})();
</script>
@endpush
@endonce
