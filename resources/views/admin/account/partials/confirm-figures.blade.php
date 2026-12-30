{{--
    Read the figures back before money is recorded. An expense or income takes
    effect the moment it is saved: the ledger entry posts and the account moves.
    A mistyped 150,000 for 15,000 is then a reversal, not a correction, so the
    operator confirms what they typed first. Clicking twice cannot record it
    twice either.

    Include inside the <form>, which carries:
      x-data="confirmFigures(@js($fields))" @submit="check($event)"
    and data-entry-check, data-kind and data-ignore for what EntryCheck points
    out: the same money recorded already, and a date in the wrong year.
    $fields: [field name => label]. Text of a select is read back, not its id.
--}}
<div x-show="open" x-cloak class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" @keydown.escape.window="open = false">
    <div class="bg-white rounded-xl shadow-xl w-full max-w-md p-6 overflow-y-auto" style="max-height: 90vh" @click.outside="open = false">
        <h3 class="text-lg font-semibold text-gray-800 mb-1">{{ __('Check the figures') }}</h3>
        <p class="text-sm text-gray-500 mb-4">{{ __('Once saved, this is posted to the books and the account balance moves.') }}</p>

        <dl class="divide-y divide-gray-100 border border-gray-200 rounded-lg text-sm mb-4">
            <template x-for="row in rows" :key="row.label">
                <div class="flex justify-between gap-4 px-3 py-2" :class="row.changed ? 'bg-amber-50' : ''">
                    <dt class="text-gray-500" x-text="row.label"></dt>
                    <dd class="text-right font-medium text-gray-800 break-words">
                        <span x-show="row.changed" class="text-gray-400 line-through mr-1" x-text="row.was"></span>
                        <span x-text="row.value"></span>
                    </dd>
                </div>
            </template>
        </dl>

        <p x-show="reposts" class="text-xs text-amber-700 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2 mb-4">
            {{ __('The amount, category or date changed: the old ledger entry is reversed and a new one posted.') }}
        </p>

        <p x-show="editing && !rows.some((r) => r.changed)" class="text-xs text-gray-500 mb-4">
            {{ __('None of these figures is different: the ledger stays exactly as it is.') }}
        </p>

        <div x-show="similar.length" data-look-alikes class="text-sm text-amber-900 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2 mb-4" role="alert">
            <p class="font-semibold">{{ __('The same amount is already recorded:') }}</p>
            <ul class="list-disc pl-5 my-1">
                <template x-for="(r, i) in similar" :key="i"><li x-text="r.date + ' · ' + r.title + ' · ' + r.amount"></li></template>
            </ul>
            <p class="text-xs">{{ __('If this is the same payment, go back: do not record it twice.') }}</p>
        </div>

        <div x-show="year" data-wrong-year class="text-sm text-red-800 bg-red-50 border border-red-200 rounded-lg px-3 py-2 mb-4" role="alert">
            <p class="font-semibold" x-text="year"></p>
            <label class="mt-2 flex items-start gap-2"><input type="checkbox" x-model="yearTicked" class="mt-0.5 rounded border-gray-300"><span>{{ __('Yes, this date is right.') }}</span></label>
        </div>

        <label class="flex items-start gap-2 text-sm text-gray-700 mb-5">
            <input type="checkbox" x-model="ticked" class="mt-0.5 rounded border-gray-300">
            <span>{{ __('I have checked these figures against the receipt.') }}</span>
        </label>

        <div class="flex justify-end gap-3">
            <button type="button" @click="open = false" class="px-4 py-2 text-sm text-gray-600 hover:text-gray-800">{{ __('Go back') }}</button>
            <button type="button" @click="confirm()" :disabled="!ready()"
                    class="bg-[#1e293b] hover:bg-[#334155] disabled:opacity-40 disabled:cursor-not-allowed text-white px-5 py-2 rounded-lg text-sm font-medium">
                <span x-show="!sending">{{ __('Confirm and save') }}</span>
                <span x-show="sending">{{ __('Saving…') }}</span>
            </button>
        </div>
    </div>
</div>

@once
@push('scripts')
<script>
    function confirmFigures(fields) {
        const MONEY = ['amount'];
        const POSTING = ['amount', 'category_id', 'date'];

        return {
            open: false, ticked: false, sending: false, confirmed: false,
            rows: [], reposts: false, original: {}, editing: false,
            // What the server points out about this entry, and whether we still wait to hear.
            waiting: false, asked: 0, similar: [], year: '', yearTicked: false,

            init() {
                // What the record said when the page opened, so an edit shows
                // what is about to change.
                if (this.$root.querySelector('input[name="_method"]')) {
                    this.editing = true;
                    Object.keys(fields).forEach((name) => this.original[name] = this.read(name));
                }
            },

            read(name) {
                const el = this.$root.elements[name];
                if (!el) return '';
                if (el.tagName === 'SELECT') return el.value ? el.options[el.selectedIndex].text.trim() : '—';
                if (MONEY.includes(name) && el.value !== '') return Number(el.value).toLocaleString('fr-FR') + ' FCFA';
                return el.value.trim() || '—';
            },

            check(event) {
                if (this.confirmed) return;
                event.preventDefault();
                if (!this.$root.reportValidity()) return;

                this.rows = Object.entries(fields).map(([name, label]) => {
                    const value = this.read(name);
                    const changed = this.editing && this.original[name] !== value;
                    return { name, label, value, was: this.original[name], changed };
                });
                this.reposts = this.rows.some((r) => r.changed && POSTING.includes(r.name));
                this.ticked = false;
                this.open = true;
                this.look();
            },

            // The save waits for the answer, but never on a lost one: after a
            // few seconds, or on any failure, it goes on without.
            look() {
                const form = this.$root, value = (name) => (form.elements[name] || {}).value || '', mine = ++this.asked;
                this.similar = []; this.year = ''; this.yearTicked = false; this.waiting = true;
                const done = (found) => {
                    if (mine !== this.asked || !this.waiting) return;
                    this.waiting = false;
                    this.similar = found?.similar || [];
                    this.year = found?.date || '';
                };
                setTimeout(() => done(null), 6000);
                const ask = new URLSearchParams({ kind: form.dataset.kind, ignore: form.dataset.ignore || '', date: value('date'), amount: value('amount'), title: value('title'), category: value('category_id') });
                fetch(form.dataset.entryCheck + '?' + ask, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' })
                    .then((r) => (r.ok ? r.json() : null)).then(done, () => done(null));
            },

            ready() {
                return this.ticked && !this.sending && !this.waiting && (!this.year || this.yearTicked);
            },

            confirm() {
                if (!this.ready()) return;
                this.sending = true;
                this.confirmed = true;
                this.$root.requestSubmit();
            },
        };
    }
</script>
@endpush
@endonce
