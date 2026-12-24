@extends('layouts.admin')

@section('title', __('Create Payment Plan'))
@section('breadcrumb', __('Fees > Payment Plans > Create'))

@section('content')
<div style="max-width: 900px;">

    {{-- Header --}}
    <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 24px;">
        <div>
            <h2 style="font-size: 1.25rem; font-weight: 700; color: #1e293b;">{{ __('Create Payment Plan') }}</h2>
            <p style="font-size: 0.825rem; color: #64748b; margin-top: 2px;">{{ __('Set up an instalment plan for a student\'s fee.') }}</p>
        </div>
        <a href="{{ route('admin.payment-plans.index') }}"
           style="padding: 9px 18px; background: #f1f5f9; color: #475569; border-radius: 8px; font-size: 0.85rem; font-weight: 500; text-decoration: none;"
           onmouseover="this.style.background='#e2e8f0'" onmouseout="this.style.background='#f1f5f9'">
            {{ __('← Back to Plans') }}
        </a>
    </div>

    @if($errors->any())
        <div style="background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; padding: 12px 16px; border-radius: 8px; margin-bottom: 16px; font-size: 0.85rem;">
            <ul style="margin: 0; padding-left: 18px;">
                @foreach($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <form method="POST" action="{{ route('admin.payment-plans.store') }}" id="paymentPlanForm">
        @csrf

        {{-- Student & Fee Selection --}}
        <div style="background: #ffffff; border-radius: 12px; box-shadow: 0 1px 3px rgba(0,0,0,0.08); border: 1px solid #e2e8f0; padding: 24px; margin-bottom: 20px;">
            <h3 style="font-size: 0.95rem; font-weight: 600; color: #334155; margin-bottom: 16px;">{{ __('Student & Fee Selection') }}</h3>

            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 16px;">
                {{-- Student --}}
                <div>
                    <label for="studentSearch" style="display: block; font-size: 0.8rem; font-weight: 600; color: #374151; margin-bottom: 6px;">{{ __('Student') }} <span style="color: #dc2626;">*</span></label>
                    <div id="studentBox" style="position: relative;">
                        <input type="search" id="studentSearch" autocomplete="off" role="combobox" aria-expanded="false" aria-controls="studentList" aria-autocomplete="list"
                               placeholder="{{ __('Type student ID or name to search...') }}"
                               style="width: 100%; padding: 9px 14px; border: 1px solid #d1d5db; border-radius: 8px; font-size: 0.85rem; background: #fff;">
                        <div id="studentList" role="listbox" aria-label="{{ __('Student') }}" style="display: none; position: absolute; top: 100%; left: 0; right: 0; margin-top: 4px; max-height: 260px; overflow-y: auto; background: #fff; border: 1px solid #e2e8f0; border-radius: 8px; box-shadow: 0 10px 25px rgba(0,0,0,0.12); z-index: 30;"></div>
                    </div>
                    <p id="studentChosen" style="font-size: 0.75rem; color: #64748b; margin-top: 6px;" role="status"></p>
                </div>

                {{-- Fee --}}
                <div>
                    <label style="display: block; font-size: 0.8rem; font-weight: 600; color: #374151; margin-bottom: 6px;">{{ __('Fee') }} <span style="color: #dc2626;">*</span></label>
                    <select id="feeSelect" name="student_fee_id"
                            style="width: 100%; padding: 9px 14px; border: 1px solid #d1d5db; border-radius: 8px; font-size: 0.85rem; outline: none; appearance: auto; -webkit-appearance: menulist; background: #fff;">
                        <option value="">{{ __('Select a student first') }}</option>
                    </select>
                </div>
            </div>
        </div>

        {{-- Fee Details Card (hidden until fee selected) --}}
        <div id="feeDetailsCard" style="display: none; background: #f8fafc; border-radius: 12px; border: 1px solid #e2e8f0; padding: 24px; margin-bottom: 20px;">
            <h3 style="font-size: 0.95rem; font-weight: 600; color: #334155; margin-bottom: 16px;">{{ __('Fee Details') }}</h3>
            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(130px, 1fr)); gap: 16px;">
                <div>
                    <span style="display: block; font-size: 0.75rem; color: #64748b; margin-bottom: 4px;">{{ __('Fee Amount') }}</span>
                    <span id="feeAmount" style="font-size: 1rem; font-weight: 700; color: #1e293b;">0</span>
                </div>
                <div>
                    <span style="display: block; font-size: 0.75rem; color: #64748b; margin-bottom: 4px;">{{ __('Discount') }}</span>
                    <span id="feeDiscount" style="font-size: 1rem; font-weight: 700; color: #dc2626;">0</span>
                </div>
                <div>
                    <span style="display: block; font-size: 0.75rem; color: #64748b; margin-bottom: 4px;">{{ __('Fine') }}</span>
                    <span id="feeFine" style="font-size: 1rem; font-weight: 700; color: #b45309;">0</span>
                </div>
                <div>
                    <span style="display: block; font-size: 0.75rem; color: #64748b; margin-bottom: 4px;">{{ __('Already paid') }}</span>
                    <span id="feeAlreadyPaid" style="font-size: 1rem; font-weight: 700; color: #059669;">0</span>
                </div>
                <div>
                    <span style="display: block; font-size: 0.75rem; color: #64748b; margin-bottom: 4px;">{{ __('Still owed') }}</span>
                    <span id="feeTotalAmount" style="font-size: 1rem; font-weight: 700; color: #1e293b;">0</span>
                </div>
            </div>
        </div>

        {{-- Plan Configuration --}}
        <div id="planConfigCard" style="display: none; background: #ffffff; border-radius: 12px; box-shadow: 0 1px 3px rgba(0,0,0,0.08); border: 1px solid #e2e8f0; padding: 24px; margin-bottom: 20px;">
            <h3 style="font-size: 0.95rem; font-weight: 600; color: #334155; margin-bottom: 16px;">{{ __('Plan Configuration') }}</h3>

            <div style="display: grid; grid-template-columns: minmax(0, 260px); gap: 16px; margin-bottom: 20px;">
                <div>
                    <label style="display: block; font-size: 0.8rem; font-weight: 600; color: #374151; margin-bottom: 6px;">{{ __('Number of Instalments') }} <span style="color: #dc2626;">*</span></label>
                    <input type="number" name="number_of_installments" id="numInstallments" min="2" max="24" value="{{ old('number_of_installments', 3) }}"
                           style="width: 100%; padding: 9px 14px; border: 1px solid #d1d5db; border-radius: 8px; font-size: 0.85rem; outline: none; background: #fff;">
                </div>
            </div>

            <button type="button" id="generateBtn"
                    style="padding: 10px 24px; background: #059669; color: #fff; border-radius: 8px; border: none; font-size: 0.85rem; font-weight: 600; cursor: pointer;"
                    onmouseover="this.style.background='#047857'" onmouseout="this.style.background='#059669'">
                {{ __('Generate Schedule') }}
            </button>
        </div>

        {{-- Installment Schedule (hidden until generated) --}}
        <div id="scheduleCard" style="display: none; background: #ffffff; border-radius: 12px; box-shadow: 0 1px 3px rgba(0,0,0,0.08); border: 1px solid #e2e8f0; padding: 24px; margin-bottom: 20px;">
            <h3 style="font-size: 0.95rem; font-weight: 600; color: #334155; margin-bottom: 16px;">{{ __('Instalment Schedule') }}</h3>

            <div style="overflow-x: auto;">
                <table style="width: 100%; border-collapse: collapse; font-size: 0.85rem;">
                    <thead>
                        <tr style="background: #f8fafc; border-bottom: 2px solid #e2e8f0;">
                            <th style="padding: 10px 14px; text-align: center; font-weight: 600; color: #475569; width: 100px;">{{ __('Instalment #') }}</th>
                            <th style="padding: 10px 14px; text-align: left; font-weight: 600; color: #475569;">{{ __('Amount') }}</th>
                            <th style="padding: 10px 14px; text-align: left; font-weight: 600; color: #475569;">{{ __('Due Date') }}</th>
                        </tr>
                    </thead>
                    <tbody id="installmentBody">
                    </tbody>
                    <tfoot>
                        <tr style="border-top: 2px solid #e2e8f0; background: #f8fafc;">
                            <td style="padding: 12px 14px; font-weight: 700; color: #334155; text-align: center;">{{ __('Total') }}</td>
                            <td style="padding: 12px 14px; font-weight: 700; color: #1e293b;" id="installmentTotalCell">0.00</td>
                            <td style="padding: 12px 14px;" id="validationCell"></td>
                        </tr>
                    </tfoot>
                </table>
            </div>

            {{-- Notes --}}
            <div style="margin-top: 20px;">
                <label style="display: block; font-size: 0.8rem; font-weight: 600; color: #374151; margin-bottom: 6px;">{{ __('Notes') }}</label>
                <textarea name="notes" rows="3" placeholder="{{ __('Optional notes about this payment plan...') }}"
                          style="width: 100%; padding: 9px 14px; border: 1px solid #d1d5db; border-radius: 8px; font-size: 0.85rem; outline: none; background: #fff; resize: vertical;">{{ old('notes') }}</textarea>
            </div>

            {{-- Buttons --}}
            <div style="display: flex; align-items: center; gap: 12px; margin-top: 20px;">
                <button type="submit" id="submitBtn"
                        style="padding: 10px 28px; background: #1e293b; color: #fff; border-radius: 8px; border: none; font-size: 0.85rem; font-weight: 600; cursor: pointer;"
                        onmouseover="this.style.background='#334155'" onmouseout="this.style.background='#1e293b'">
                    {{ __('Create Payment Plan') }}
                </button>
                <a href="{{ route('admin.payment-plans.index') }}"
                   style="padding: 10px 24px; background: #f1f5f9; color: #475569; border-radius: 8px; font-size: 0.85rem; font-weight: 500; text-decoration: none;"
                   onmouseover="this.style.background='#e2e8f0'" onmouseout="this.style.background='#f1f5f9'">
                    {{ __('Cancel') }}
                </a>
            </div>
        </div>
    </form>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const studentSearch = document.getElementById('studentSearch');
    const studentList   = document.getElementById('studentList');
    const studentChosen = document.getElementById('studentChosen');
    const feeSelect     = document.getElementById('feeSelect');
    const feeDetailsCard = document.getElementById('feeDetailsCard');
    const planConfigCard = document.getElementById('planConfigCard');
    const scheduleCard   = document.getElementById('scheduleCard');
    const generateBtn    = document.getElementById('generateBtn');
    const installmentBody = document.getElementById('installmentBody');
    const baseUrl = @json(url('admin/payment-plans'));

    // Sent back with an error: the agreement as it was typed.
    let typed = @json($typed);
    const PLAN_T = {!! json_encode([
        'owes' => __('Still owed'),
        'between' => __('Instalments must be between 2 and 24.'),
        'nothing' => __('Nothing is owed on this fee.'),
        'over' => __('Over by'),
        'under' => __('Under by'),
        'order' => __('Each instalment must be due after the one before it.'),
        'nobody' => __('No students found.'),
        'offline' => __('The server does not answer. Try again in a moment.'),
    ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!};

    let selectedFee = null;
    let feesData = [];

    // Pupils as they are typed, with the arrow keys and Enter to choose
    let waiting = null, asked = 0, found = [], at = -1;

    studentSearch.addEventListener('input', function () {
        clearTimeout(waiting);
        const q = this.value.trim();
        if (q.length < 2) { closeList(); return; }
        waiting = setTimeout(() => {
            const mine = ++asked;
            fetch(baseUrl + '/search-students?q=' + encodeURIComponent(q), {
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
            })
            .then(r => { if (!r.ok) throw r; return r.json(); })
            .then(data => { if (mine === asked) showList(data); })
            .catch(() => { if (mine === asked) showList([], PLAN_T.offline); });
        }, 250);
    });

    studentSearch.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') { closeList(); return; }
        if (studentList.style.display === 'none') return;
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            e.preventDefault();
            if (found.length) mark((at + (e.key === 'ArrowDown' ? 1 : -1) + found.length) % found.length);
        } else if (e.key === 'Enter') {
            e.preventDefault();
            if (found.length) choose(found[Math.max(at, 0)]);
        }
    });

    document.addEventListener('click', e => { if (!document.getElementById('studentBox').contains(e.target)) closeList(); });

    function showList(data, instead) {
        found = data; at = -1;
        studentList.innerHTML = '';
        if (!data.length) {
            const none = document.createElement('div');
            none.style.cssText = 'padding: 12px 14px; font-size: 0.83rem; color: #64748b;';
            none.textContent = instead || PLAN_T.nobody;
            studentList.appendChild(none);
        }
        data.forEach((s, i) => {
            const row = document.createElement('div');
            row.id = 'studentOption' + i;
            row.setAttribute('role', 'option');
            row.style.cssText = 'padding: 9px 14px; cursor: pointer; font-size: 0.83rem; border-bottom: 1px solid #f1f5f9;';
            row.innerHTML = '<span style="font-weight: 600; color: #1e293b;">' + escapeHtml(s.name) + '</span><br><span style="font-size: 0.72rem; color: #64748b;">' + escapeHtml(s.about) + '</span>';
            row.addEventListener('mouseenter', () => mark(i));
            row.addEventListener('click', () => choose(s));
            studentList.appendChild(row);
        });
        studentList.style.display = 'block';
        studentSearch.setAttribute('aria-expanded', 'true');
    }

    function mark(i) {
        at = i;
        [...studentList.children].forEach((row, n) => {
            row.style.background = n === i ? '#f0f9ff' : '';
            row.setAttribute('aria-selected', n === i ? 'true' : 'false');
        });
        studentList.children[i].scrollIntoView({ block: 'nearest' });
        studentSearch.setAttribute('aria-activedescendant', 'studentOption' + i);
    }

    function closeList() {
        asked++;
        studentList.style.display = 'none';
        studentSearch.setAttribute('aria-expanded', 'false');
        studentSearch.removeAttribute('aria-activedescendant');
    }

    // Student chosen: load fees via AJAX
    function choose(student) {
        clearTimeout(waiting);
        closeList();
        studentSearch.value = student.name;
        studentChosen.textContent = student.about;
        feeSelect.innerHTML = '<option value="">{{ __("Loading...") }}</option>';
        feeDetailsCard.style.display = 'none';
        planConfigCard.style.display = 'none';
        scheduleCard.style.display = 'none';
        selectedFee = null;
        feesData = [];

        fetch(baseUrl + '/student-fees/' + student.id, {
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
        })
        .then(r => r.json())
        .then(data => {
            feesData = data;
            let html = '<option value="">{{ __("-- Select Fee --") }}</option>';
            data.forEach(f => {
                html += '<option value="' + f.id + '">' + escapeHtml(f.label) + ' (' + escapeHtml(PLAN_T.owes) + ': ' + numberFormat(f.balance) + ' FCFA)</option>';
            });
            feeSelect.innerHTML = html;
            if (typed) {
                feeSelect.value = typed.fee;
                feeSelect.dispatchEvent(new Event('change'));
                if (selectedFee && typed.lines.length) showLines(typed.lines);
                typed = null;
            }
        })
        .catch(() => {
            feeSelect.innerHTML = '<option value="">{{ __("Error loading fees") }}</option>';
        });
    }

    // Fee changed: show what it is made of and what is still owed
    feeSelect.addEventListener('change', function () {
        scheduleCard.style.display = 'none';
        const feeId = parseInt(this.value);
        selectedFee = feesData.find(f => f.id === feeId) || null;

        if (!selectedFee) {
            feeDetailsCard.style.display = 'none';
            planConfigCard.style.display = 'none';
            return;
        }

        document.getElementById('feeAmount').textContent = numberFormat(selectedFee.original_amount);
        document.getElementById('feeDiscount').textContent = numberFormat(selectedFee.discount_amount + selectedFee.waiver_amount);
        document.getElementById('feeFine').textContent = numberFormat(selectedFee.fine_amount);
        document.getElementById('feeAlreadyPaid').textContent = numberFormat(selectedFee.paid_amount);
        document.getElementById('feeTotalAmount').textContent = numberFormat(selectedFee.balance);

        feeDetailsCard.style.display = 'block';
        planConfigCard.style.display = 'block';
    });

    // Generate schedule
    generateBtn.addEventListener('click', function () {
        if (!selectedFee) return;

        const n = parseInt(document.getElementById('numInstallments').value) || 3;
        if (n < 2 || n > 24) { window.toast(PLAN_T.between, 'warning'); return; }

        const totalAmount = parseFloat(selectedFee.balance);
        if (totalAmount <= 0) { window.toast(PLAN_T.nothing, 'warning'); return; }

        // Amounts a family can count out; the last instalment takes what is left.
        const each = Math.floor(totalAmount / n / 25) * 25 || Math.floor(totalAmount / n);
        const today = new Date();
        const lines = [];
        for (let i = 0; i < n; i++) {
            // The same day of each month, or the month's last when it is shorter.
            const month = new Date(today.getFullYear(), today.getMonth() + i + 1, 1);
            const last = new Date(month.getFullYear(), month.getMonth() + 1, 0).getDate();
            const day = Math.min(today.getDate(), last);
            lines.push({
                amount: i === n - 1 ? Math.round((totalAmount - each * (n - 1)) * 100) / 100 : each,
                due_date: month.getFullYear() + '-' + String(month.getMonth() + 1).padStart(2, '0') + '-' + String(day).padStart(2, '0'),
            });
        }
        showLines(lines);
    });

    function showLines(lines) {
        installmentBody.innerHTML = lines.map((line, i) =>
            '<tr style="border-bottom: 1px solid #f1f5f9;">'
            + '<td style="padding: 10px 14px; text-align: center; font-weight: 600; color: #475569;">' + (i + 1) + '</td>'
            + '<td style="padding: 10px 14px;"><input type="number" name="installments[' + i + '][amount]" min="1" step="any" required class="inst-amount" style="width: 160px; padding: 8px 12px; border: 1px solid #d1d5db; border-radius: 6px; font-size: 0.85rem; background: #fff;"></td>'
            + '<td style="padding: 10px 14px;"><input type="date" name="installments[' + i + '][due_date]" required class="inst-date" style="padding: 8px 12px; border: 1px solid #d1d5db; border-radius: 6px; font-size: 0.85rem; background: #fff;"></td>'
            + '</tr>').join('');
        const amounts = document.querySelectorAll('.inst-amount');
        const dates = document.querySelectorAll('.inst-date');
        lines.forEach((line, i) => { amounts[i].value = line.amount ?? ''; dates[i].value = line.due_date ?? ''; });
        [...amounts, ...dates].forEach(input => input.addEventListener('input', recalcTotal));
        document.getElementById('numInstallments').value = lines.length;
        scheduleCard.style.display = 'block';
        recalcTotal();
    }

    function recalcTotal() {
        let sum = 0;
        document.querySelectorAll('.inst-amount').forEach(input => {
            sum += parseFloat(input.value) || 0;
        });
        document.getElementById('installmentTotalCell').textContent = numberFormat(sum);

        const target = parseFloat(selectedFee.balance);
        const cell = document.getElementById('validationCell');
        const days = [...document.querySelectorAll('.inst-date')].map(input => input.value);
        const inOrder = days.every((day, i) => i === 0 || !day || day > days[i - 1]);
        if (Math.abs(sum - target) < 0.02 && inOrder) {
            cell.innerHTML = '<span style="display: inline-flex; align-items: center; gap: 4px; color: #059669; font-size: 0.85rem; font-weight: 600;"><svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg> {{ __("Total matches fee amount") }}</span>';
            document.getElementById('submitBtn').disabled = false;
            document.getElementById('submitBtn').style.opacity = '1';
        } else {
            const label = escapeHtml(Math.abs(sum - target) < 0.02 ? PLAN_T.order
                : (sum > target ? PLAN_T.over : PLAN_T.under) + ' ' + numberFormat(Math.abs(sum - target)));
            cell.innerHTML = '<span style="display: inline-flex; align-items: center; gap: 4px; color: #dc2626; font-size: 0.85rem; font-weight: 600;"><svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg> ' + label + '</span>';
            document.getElementById('submitBtn').disabled = true;
            document.getElementById('submitBtn').style.opacity = '0.5';
        }
    }

    if (typed && typed.student) choose(typed.student);

    function numberFormat(num) {
        return parseFloat(num).toLocaleString('fr-FR', { maximumFractionDigits: 2 });
    }

    function escapeHtml(str) {
        const div = document.createElement('div');
        div.textContent = str;
        return div.innerHTML;
    }
});
</script>
@endsection
