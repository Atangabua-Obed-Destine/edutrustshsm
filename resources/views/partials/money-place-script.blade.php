{{-- window.moneyPlaceDoubt(method, accountId), and the question in every form
     that holds partials/money-place. The rule is App\Support\MoneyPlace. --}}
@once
<script>
(() => {
    window.moneyPlace = {{ \Illuminate\Support\Js::from(\App\Support\MoneyPlace::forPage()) }};
    if (window.moneyPlaceDoubt) return;

    /** What to ask about this method and account, or '' when they go together. */
    window.moneyPlaceDoubt = (method, accountId) => {
        const m = window.moneyPlace, paid = m.methods[method], place = m.accounts[accountId];
        if (!paid || !place || (paid === 'cash') === (place.kind === 'cash')) return '';
        const better = Object.values(m.accounts).some((a) => (a.kind === 'cash') === (paid === 'cash'));
        return better ? (paid === 'cash' ? m.cash : m.other).replace(':account', () => place.title) : '';
    };
    document.addEventListener('change', (e) => {
        if (!['payment_method', 'payment_account_id'].includes(e.target.name)) return;
        const form = e.target.form, box = form && form.querySelector('[data-money-place]');
        if (!box) return;
        const method = box.dataset.method || (form.elements.payment_method || {}).value;
        const text = moneyPlaceDoubt(method, (form.elements.payment_account_id || {}).value);
        box.classList.toggle('hidden', !text);
        box.querySelector('[data-money-place-text]').textContent = text;
        form.elements.place_checked.checked = false;
        form.elements.place_checked.required = !!text;
    });
})();
</script>
@endonce
