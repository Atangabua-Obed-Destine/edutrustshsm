@extends('layouts.admin')

@section('title', __('Generate Payroll'))
@section('breadcrumb', __('Human Resources > Payroll > Generate'))

@php $currency = \App\Models\SchoolSetting::current()->money_name ?? 'FCFA'; @endphp

@section('content')
<div class="space-y-4">
    {{-- Header --}}
    <div class="bg-white rounded-lg border border-gray-200 border-l-4 border-l-slate-700 px-5 py-4">
        <div class="flex flex-wrap items-center justify-between gap-4">
            <div>
                <h3 class="text-lg font-semibold text-gray-900">{{ $staff->full_name }}</h3>
                <p class="text-sm text-gray-500">{{ collect([$staff->staff_id, $staff->designation?->title, $staff->department?->name])->filter()->join(' · ') }}</p>
            </div>
            <div class="text-right"><p class="text-xs uppercase tracking-wide text-gray-500">{{ __('Pay Period') }}</p><p class="font-semibold text-gray-900">{{ \Illuminate\Support\Carbon::parse($salaryMonth.'-01')->translatedFormat('F Y') }}</p></div>
            <div class="text-right"><p class="text-xs uppercase tracking-wide text-gray-500">{{ $preview['salary_type'] === 2 ? __('Hourly rate') : __('Basic Salary') }}</p><p class="text-xl font-semibold text-gray-900 tabular-nums">{{ $preview['salary_type'] === 2 && (float) $staff->basic_salary <= 0 ? __('Rate card') : format_amount($staff->basic_salary).' '.$currency }}</p></div>
        </div>
    </div>

    <form method="POST" action="{{ route('admin.payroll.store', $staff) }}" id="payslip-form" class="space-y-4">
        @csrf
        <input type="hidden" name="salary_month" value="{{ $salaryMonth }}">
        <input type="hidden" name="hours_posted" value="1">
        {{-- What the page shows, compared when it is saved: see PayrollController::store. --}}
        @foreach(['total_earning', 'gross_salary', 'tax', 'net_salary'] as $field)<input type="hidden" name="shown[{{ $field }}]" value="{{ $preview[$field] }}" data-shown="{{ $field }}">@endforeach

        {{-- Hours: the whole pay of staff paid by the hour, extra teaching for the others --}}
        <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-5" id="hours-card">
            <div class="flex flex-wrap items-start justify-between gap-3 mb-3">
                <div>
                    <h4 class="font-semibold text-gray-700">{{ $preview['salary_type'] === 2 ? __('Hours taught this month') : __('Extra teaching hours') }}</h4>
                    <p class="text-xs text-gray-500">{{ $preview['salary_type'] === 2
                        ? __('Enter the hours from the signed claim form, one line per subject and class. The pay is the hours times the rate of each line.')
                        : __('Only for hours paid on top of the salary, such as extra teaching. Leave empty otherwise.') }}</p>
                </div>
                <div class="flex flex-wrap items-center gap-2 text-sm">
                    @if($preview['salary_type'] === 2)@can('hourly-attendance.report')<a href="{{ route('admin.hourly-attendance.details', ['staff' => $staff->id, 'month' => $salaryMonth]) }}" target="_blank" class="border border-gray-300 hover:bg-gray-50 px-3 py-1.5 rounded-lg">{{ __('Register of lessons') }}</a>@endcan @endif
                    @can('payroll.settings')<a href="{{ route('admin.hourly-rates.index') }}" target="_blank" class="border border-gray-300 hover:bg-gray-50 px-3 py-1.5 rounded-lg">{{ __('Hourly rate card') }}</a>@endcan
                    <button type="button" id="add-hours" class="bg-blue-500 hover:bg-blue-600 text-white px-3 py-1.5 rounded-lg">+ {{ __('Add') }}</button>
                </div>
            </div>
            <div class="overflow-x-auto {{ $hourRows === [] ? 'hidden' : '' }}" id="hours-table">
                <table class="w-full text-sm">
                    <thead class="text-xs text-gray-500 uppercase">
                        <tr><th class="px-2 py-2 text-left">{{ __('For') }}</th><th class="px-2 py-2 text-left">{{ __('Subject') }}</th><th class="px-2 py-2 text-left">{{ __('Class') }}</th>
                            <th class="px-2 py-2 text-right">{{ __('Quantity') }}</th><th class="px-2 py-2 text-right">{{ __('Rate') }}</th><th class="px-2 py-2 text-right">{{ __('Amount') }}</th><th class="px-2 py-2 text-left">{{ __('Note') }}</th><th></th></tr>
                    </thead>
                    <tbody id="hour-rows">
                        @foreach($hourRows as $i => $row)@include('admin.hr.payroll._hour-row')@endforeach
                    </tbody>
                    <tfoot class="border-t border-gray-200 font-semibold"><tr><td colspan="3" class="px-2 py-2 text-right">{{ __('Total') }}</td><td class="px-2 py-2 text-right tabular-nums whitespace-nowrap" id="hours-total"></td><td></td><td class="px-2 py-2 text-right tabular-nums whitespace-nowrap" id="hours-amount"></td><td colspan="2"></td></tr></tfoot>
                </table>
            </div>
            <div class="mt-3"><label class="block text-xs text-gray-500 mb-1">{{ __('Claim form number or date') }}</label>
                <input type="text" name="claim_reference" maxlength="100" value="{{ $claimReference }}" class="px-3 py-2 border border-gray-300 rounded-lg text-sm"></div>
            <template id="hour-template">@include('admin.hr.payroll._hour-row', ['i' => '__i__', 'row' => []])</template>
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-3 gap-4">
            {{-- Allowances --}}
            <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-5">
                <div class="flex items-center justify-between mb-3"><h4 class="font-semibold text-emerald-600">{{ __('Allowance') }}</h4><button type="button" onclick="addRow('allow')" class="bg-emerald-500 text-white px-3 py-1 rounded text-sm">+ {{ __('Add') }}</button></div>
                <div id="allow-rows" class="space-y-2"></div>
                <div class="mt-3"><label class="block text-xs text-gray-500 mb-1">{{ __('Bonus') }}</label><input type="number" step="0.01" name="bonus" id="bonus" value="{{ old('bonus', $starting['bonus'] ?? 0) }}" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm"></div>
            </div>
            {{-- Deductions --}}
            <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-5">
                <div class="flex items-center justify-between mb-3"><h4 class="font-semibold text-red-600">{{ __('Deduction') }}</h4><button type="button" onclick="addRow('deduct')" class="bg-red-500 text-white px-3 py-1 rounded text-sm">+ {{ __('Add') }}</button></div>
                <div id="deduct-rows" class="space-y-2"></div>
            </div>
            {{-- Calculate --}}
            <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-5">
                <h4 class="font-semibold text-gray-700 mb-3">{{ __('Calculate') }}</h4>
                <dl class="space-y-1.5 text-sm">
                    <div class="flex justify-between"><dt class="text-gray-500">{{ __('Earning') }}</dt><dd id="c-earning">{{ format_amount($preview['total_earning']) }}</dd></div>
                    <div class="flex justify-between"><dt class="text-gray-500">{{ __('Allowance') }}</dt><dd id="c-allow" class="text-emerald-600">{{ format_amount($preview['total_allowance'] + $preview['bonus']) }}</dd></div>
                    <div class="flex justify-between"><dt class="text-gray-500">{{ __('Deduction') }}</dt><dd id="c-deduct" class="text-red-600">{{ format_amount($preview['total_deduction']) }}</dd></div>
                    <div class="flex justify-between font-semibold border-t pt-1.5"><dt>{{ __('Gross Salary') }}</dt><dd id="c-gross">{{ format_amount($preview['gross_salary']) }}</dd></div>
                    <div class="flex justify-between text-gray-500"><dt>{{ __('Taxable salary') }}</dt><dd id="c-taxable">{{ format_amount($preview['taxable_salary']) }}</dd></div>
                    @if($preview['period_days'])<div class="flex justify-between text-gray-500"><dt>{{ __('Days paid') }}</dt><dd>{{ (float) $preview['paid_days'] }} / {{ (float) $preview['period_days'] }}</dd></div>@endif
                    <div class="flex justify-between"><dt class="text-gray-500">{{ __('Employee Tax') }}</dt><dd id="c-emptax" class="text-red-600">{{ format_amount($taxBreakdown['employee_tax']) }}</dd></div>
                    <div class="flex justify-between"><dt class="text-gray-500">{{ __('Employer Tax') }}</dt><dd id="c-emprtax" class="text-amber-600">{{ format_amount($taxBreakdown['employer_tax']) }}</dd></div>
                    <div class="flex justify-between font-bold text-green-700 border-t pt-1.5"><dt>{{ __('Net Salary') }}</dt><dd id="c-net">{{ format_amount($preview['net_salary']) }}</dd></div>
                    <div class="flex justify-between text-gray-500"><dt>{{ __('Total Labour Cost') }}</dt><dd id="c-cost">{{ format_amount($preview['total_cost']) }}</dd></div>
                </dl>

                <div class="mt-4 border-t pt-3">
                    <p class="text-xs font-semibold text-gray-500 mb-2">{{ $paid ? __('Tax breakdown') : __('Tax breakdown (current config)') }}</p>
                    <div id="tax-lines">
                    @foreach($taxBreakdown['lines'] as $l)
                    <div class="flex justify-between text-xs py-0.5"><span class="text-gray-600">{{ $l['title'] }}</span><span>{{ format_amount($l['employee']) }} / {{ format_amount($l['employer']) }}</span></div>
                    @endforeach
                    </div>
                    <p class="text-[11px] text-gray-400 mt-1">{{ $preview['hourly_untaxed'] ? __('The school does not tax staff paid by the hour (Payroll settings).') : __('Tax is on earnings plus taxable allowances, before deductions.') }}</p>
                </div>

                <ul id="calc-problems" class="mt-3 text-sm text-red-700 space-y-1 {{ $preview['problems'] === [] ? 'hidden' : '' }}">@foreach($preview['problems'] as $line)<li>{{ $line }}</li>@endforeach</ul>
                <ul id="calc-notes" class="mt-3 text-sm text-amber-700 space-y-1 {{ $preview['notes'] === [] ? 'hidden' : '' }}">@foreach($preview['notes'] as $line)<li>{{ $line }}</li>@endforeach</ul>

                {{-- A paid payslip is history: no Save, and the figures are the ones it was paid with. --}}
                @if($paid)
                    <p class="mt-4 text-sm text-gray-600" id="paid-figures">{{ __('This payslip is paid: these are the figures it was paid with. Un-pay it first if it needs correcting.') }}</p>
                @else
                    <button type="submit" id="payslip-save" class="mt-4 w-full bg-emerald-500 hover:bg-emerald-600 text-white px-4 py-2 rounded-lg text-sm font-medium">{{ __('Save Payroll') }}</button>
                @endif
            </div>
        </div>
    </form>

    {{-- Pay / Unpay --}}
    @if($existing)
    <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-5">
        <div class="flex items-center justify-between mb-3">
            <h4 class="font-semibold text-gray-700">{{ __('Payment') }}</h4>
            <span class="inline-flex px-2.5 py-0.5 rounded-full text-xs {{ $existing->status ? 'bg-green-100 text-green-700' : 'bg-gray-100 text-gray-600' }}">{{ $existing->status ? __('Paid') : __('Unpaid') }}</span>
            <a href="{{ route('admin.payroll.payslip', $existing) }}" target="_blank" class="text-sm text-blue-600 hover:underline ml-2">{{ __('Print payslip') }}</a>
        </div>
        {{-- Approve and Pay act on the payslip as it was saved, which the figures above may no longer be. --}}
        @if(! $existing->status)
            <p class="mb-3 text-sm {{ $savedDiffers ? 'text-amber-700 font-medium' : 'text-gray-600' }}" id="saved-figures">
                {{ __('The saved payslip is of :net :currency net.', ['net' => format_amount($existing->net_salary), 'currency' => $currency]) }}
                @if($savedDiffers){{ __('The figures above are today\'s and are not the same: a rate or the staff record has changed since it was saved. Save the payslip again to use them, or keep the saved one if it is right for this month.') }}@endif
            </p>
        @endif
        @if(! $existing->status && $requireApproval)
            <div class="mb-3 text-sm {{ $existing->isApproved() ? 'text-indigo-700' : 'text-amber-700' }}">
                @if($existing->isApproved())
                    {{ __('Approved by :name on :date.', ['name' => $existing->approvedBy?->full_name, 'date' => $existing->approved_at->format('d/m/Y')]) }}
                @else
                    {{ __('This payslip must be approved before it can be paid.') }}
                    @can('payroll.approve')
                        <form method="POST" action="{{ route('admin.payroll.approve', $existing) }}" class="inline">@csrf @if($savedDiffers)<input type="hidden" name="as_saved" value="1">@endif<button class="ml-2 bg-indigo-500 hover:bg-indigo-600 text-white px-3 py-1 rounded text-sm">{{ $savedDiffers ? __('Approve it as saved (:net)', ['net' => format_amount($existing->net_salary)]) : __('Approve') }}</button></form>
                    @endcan
                @endif
            </div>
        @endif
        @if($existing->status)
            <p class="text-sm text-gray-600">{{ __('Paid on') }} {{ optional($existing->pay_date)->format('d/m/Y') }} · {{ say_code($existing->payment_method) }} · {{ __('Net') }} {{ format_amount($existing->net_salary) }}
                @if($existing->payslip_emailed_at) · {{ __('Emailed :date', ['date' => $existing->payslip_emailed_at->format('d/m/Y')]) }} @endif</p>
            @can('payroll.pay')
                <form method="POST" action="{{ route('admin.payroll.email', $existing) }}" class="mt-2 inline-block">@csrf<button class="border border-gray-300 hover:bg-gray-50 px-3 py-1.5 rounded-lg text-sm">{{ __('Email payslip') }}</button></form>
            @endcan
            <form method="POST" action="{{ route('admin.payroll.unpay', $existing) }}" class="mt-3"
                  data-review="{{ __('This salary was not in fact paid, and I want the payment and its ledger entry reversed.') }}"
                  data-review-label="{{ __('Yes, mark it unpaid') }}" data-review-tone="danger">@csrf<button class="bg-amber-500 hover:bg-amber-600 text-white px-4 py-2 rounded-lg text-sm">{{ __('Un-pay') }}</button></form>
        @else
            <form method="POST" action="{{ route('admin.payroll.pay', $existing) }}" class="grid grid-cols-1 md:grid-cols-5 gap-3 items-end"
                  data-review="{{ __('I have checked the salary, the account it is paid from and the ledger entry above.') }}"
                  data-review-label="{{ __('Yes, pay and post') }}">
                @csrf
                <div><label class="block text-xs text-gray-500 mb-1">{{ __('Method') }}</label>
                    <select name="payment_method" style="appearance:auto;-webkit-appearance:menulist;" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm" required>
                        @foreach(['Cash','Bank','MTN Mobile Money','Orange Money'] as $m)<option value="{{ $m }}">{{ __($m) }}</option>@endforeach
                    </select>
                </div>
                <div><label class="block text-xs text-gray-500 mb-1">{{ __('Paid from') }} @if($paymentAccounts->isNotEmpty())<span class="text-red-600">*</span>@endif</label>
                    <select name="payment_account_id" @required($paymentAccounts->isNotEmpty()) style="appearance:auto;-webkit-appearance:menulist;" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">
                        <option value="">—</option>
                        @foreach($paymentAccounts as $a)<option value="{{ $a->id }}">{{ $a->title }}</option>@endforeach
                    </select>
                </div>
                <div><label class="block text-xs text-gray-500 mb-1">{{ __('Staff bank account') }}</label>
                    <select name="bank_account_id" style="appearance:auto;-webkit-appearance:menulist;" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">
                        <option value="">—</option>
                        @foreach($staff->bankAccounts as $b)<option value="{{ $b->id }}">{{ $b->bank_name }} · {{ $b->account_number }}</option>@endforeach
                    </select>
                </div>
                <div><label class="block text-xs text-gray-500 mb-1">{{ __('Pay Date') }}</label><input type="date" name="pay_date" value="{{ $payDate }}" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm" required></div>
                <button type="submit" class="bg-green-600 hover:bg-green-700 text-white px-4 py-2 rounded-lg text-sm font-medium">{{ __('Pay & Post to Ledger') }}</button>
                @if($salaryExpenses->isNotEmpty())
                    <div style="grid-column: 1 / -1;" class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                        <p class="mb-1">{{ __('Salaries are already recorded as an expense in this month or the next. Paying this payslip too would count them twice:') }}</p>
                        <ul class="list-disc pl-5 mb-2">@foreach($salaryExpenses as $e)<li>{{ $e->title }} · {{ format_date($e->date) }} · {{ format_amount($e->amount) }}</li>@endforeach</ul>
                        <label class="flex items-start gap-2"><input type="checkbox" name="salary_expense_ok" value="1" class="mt-0.5 rounded"> <span>{{ __('I checked: these are not the salaries on this payslip.') }}</span></label>
                    </div>
                @endif
            </form>
        @endif
    </div>
    @endif
</div>

@push('scripts')
<script>
    const allowTypes = @json($allowanceTypes->pluck('title'));
    const deductTypes = @json($deductionTypes->pluck('title'));
    let ai = 0, di = 0;

    function addRow(kind, loanId = null) {
        const isAllow = kind === 'allow';
        const i = isAllow ? ai++ : di++;
        const types = isAllow ? allowTypes : deductTypes;
        const name = isAllow ? 'allowances' : 'deductions';
        const wrap = document.getElementById(isAllow ? 'allow-rows' : 'deduct-rows');
        const row = document.createElement('div');
        row.className = 'grid grid-cols-12 gap-2 items-center';
        row.innerHTML = `
            <input list="${kind}-types" name="${name}[${i}][title]" placeholder="{{ __('Title') }}" class="col-span-6 px-2 py-1.5 border border-gray-300 rounded text-sm" required>
            <input type="number" step="0.01" name="${name}[${i}][amount]" placeholder="0" class="amt col-span-5 px-2 py-1.5 border border-gray-300 rounded text-sm text-right" required>
            <button type="button" class="col-span-1 text-red-500" onclick="this.parentElement.remove(); changed();">&times;</button>
            ${loanId ? `<input type="hidden" name="${name}[${i}][staff_loan_id]" value="${loanId}">` : ''}`;
        wrap.appendChild(row);
        if (!document.getElementById(`${kind}-types`)) {
            const dl = document.createElement('datalist'); dl.id = `${kind}-types`;
            dl.innerHTML = types.map(t => `<option value="${t}">`).join(''); document.body.appendChild(dl);
        }
    }
    // Every figure comes from the server as the lines are typed, so the page
    // cannot show a pay that saving would then refuse (paxhitestbed's flow).
    const form = document.getElementById('payslip-form');
    const saveButton = document.getElementById('payslip-save');
    const subjectForms = {{ \Illuminate\Support\Js::from($hourSubjectForms) }};
    const money = v => Math.round(parseFloat(v) || 0).toLocaleString('fr-FR');
    const plain = v => String(Math.round((parseFloat(v) || 0) * 100) / 100);
    let asked = 0, timer = null;

    function list(id, lines) {
        const ul = document.getElementById(id);
        ul.replaceChildren(...lines.map(text => Object.assign(document.createElement('li'), { textContent: text })));
        ul.classList.toggle('hidden', lines.length === 0);
    }
    function apply(c) {
        const set = (id, v) => { document.getElementById(id).textContent = money(v); };
        set('c-earning', c.total_earning); set('c-allow', c.total_allowance + c.bonus); set('c-deduct', c.total_deduction);
        set('c-gross', c.gross_salary); set('c-taxable', c.taxable_salary); set('c-emptax', c.tax); set('c-emprtax', c.employer_tax);
        set('c-net', c.net_salary); set('c-cost', c.total_cost);
        document.querySelectorAll('[data-shown]').forEach(i => { i.value = c[i.dataset.shown]; });
        document.getElementById('tax-lines').replaceChildren(...c.tax_lines.map(l => {
            const row = document.createElement('div');
            row.className = 'flex justify-between text-xs py-0.5';
            row.append(Object.assign(document.createElement('span'), { className: 'text-gray-600', textContent: l.title }),
                Object.assign(document.createElement('span'), { textContent: money(l.employee) + ' / ' + money(l.employer) }));
            return row;
        }));
        const priced = Object.fromEntries(c.hour_lines.map(l => [String(l.row), l]));
        document.querySelectorAll('#hour-rows .hour-row').forEach(r => {
            const l = priced[r.dataset.row];
            r.querySelector('.hour-amount').textContent = l ? money(l.amount) : '';
            r.querySelector('.hour-source').textContent = l ? l.rate_label : '';
            r.querySelector('.hour-rate').placeholder = l && l.card_rate !== null ? plain(l.card_rate) : {{ \Illuminate\Support\Js::from(__('auto')) }};
        });
        document.getElementById('hours-total').textContent = plain(c.hours_worked) + ' h';
        document.getElementById('hours-amount').textContent = money(c.hours_amount);
        list('calc-problems', c.problems); list('calc-notes', c.notes);
        if (!saveButton) return;   // a paid payslip
        saveButton.disabled = c.problems.length > 0;
        saveButton.style.opacity = saveButton.disabled ? .5 : 1;
    }
    function changed() {
        if (!saveButton) return;   // a paid payslip keeps the figures it was paid with
        const mine = ++asked;   // an answer still on its way is out of date
        // Until the new figures are in, the page shows none that could be compared.
        document.querySelectorAll('[data-shown]').forEach(i => { i.value = ''; });
        saveButton.disabled = false; saveButton.style.opacity = 1;
        clearTimeout(timer);
        timer = setTimeout(async () => {
            try {
                const answer = await fetch({{ \Illuminate\Support\Js::from(route('admin.payroll.preview', $staff)) }}, { method: 'POST', body: new FormData(form), headers: { Accept: 'application/json' } });
                if (answer.ok && mine === asked) apply(await answer.json());
            } catch (e) { /* no connection: saving still works the pay out */ }
        }, 350);
    }

    const hourRows = document.getElementById('hour-rows');
    let hi = hourRows.children.length;
    function classesOf(row, choose) {
        const taught = subjectForms[row.querySelector('.hour-subject').value];
        const select = row.querySelector('.hour-form');
        [...select.options].forEach(o => { o.hidden = !!taught && o.value !== '' && !o.selected && !taught.includes(Number(o.value)); });
        if (choose && taught && taught.length === 1) select.value = taught[0];
    }
    document.getElementById('add-hours').addEventListener('click', () => {
        const row = document.createElement('tbody');
        row.innerHTML = document.getElementById('hour-template').innerHTML.replaceAll('__i__', hi++);
        hourRows.appendChild(row.firstElementChild);
        document.getElementById('hours-table').classList.remove('hidden');
        hourRows.lastElementChild.querySelector('select').focus();
    });
    hourRows.addEventListener('click', e => {
        if (e.target.closest('.hour-remove')) { e.target.closest('.hour-row').remove(); changed(); }
    });
    hourRows.addEventListener('change', e => {
        if (e.target.matches('.hour-subject')) classesOf(e.target.closest('.hour-row'), true);
    });
    hourRows.querySelectorAll('.hour-row').forEach(r => classesOf(r, false));
    form.addEventListener('input', changed);

    // Start from the lines worked out on the server: this payslip's own,
    // or last month's carried over, plus the loan instalments due.
    (function(){
        const lines = {{ \Illuminate\Support\Js::from($startingRows) }};
        lines.forEach(d => {
            addRow(d.allow ? 'allow' : 'deduct', d.loan);
            const wrap = document.getElementById(d.allow ? 'allow-rows' : 'deduct-rows');
            const r = wrap.lastElementChild;
            r.children[0].value = d.title;
            r.children[1].value = d.amount;
            if (d.loan) { r.children[0].readOnly = true; r.children[0].classList.add('bg-gray-50'); }
        });
        apply({{ \Illuminate\Support\Js::from($preview) }});
    })();
</script>
@endpush
@endsection
