@extends('layouts.admin')

@section('title', __('Enrol Sequences') . ' — ' . $form->name)
@section('breadcrumb', __('Academic > Enrol Sequences') . ' > ' . $form->name)

@section('content')
<div class="max-w-6xl">
    {{-- Header --}}
    <div class="flex items-center justify-between mb-6">
        <div class="flex items-center gap-4">
            <a href="{{ route('admin.sequence-enrollments.index') }}"
               class="inline-flex items-center text-sm text-gray-500 hover:text-gray-700 transition">
                <svg class="w-4 h-4 mr-1" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/></svg>
                {{ __('Back') }}
            </a>
            <div>
                <h3 class="text-lg font-semibold text-gray-700">
                    {{ $form->name }}
                    <span class="font-mono text-xs bg-gray-100 text-gray-500 px-2 py-0.5 rounded ml-2">{{ $form->short_name }}</span>
                    <span class="inline-flex px-2 py-0.5 rounded-full text-xs font-medium ml-2 {{ in_array($form->level, ['first_cycle', 'nursery']) ? 'bg-sky-100 text-sky-700' : 'bg-violet-100 text-violet-700' }}">
                        {{ \App\Models\Form::levelLabel($form->level) }}
                    </span>
                </h3>
                <p class="text-sm text-gray-500 mt-0.5">{{ $form->has_streams ? __('The sequences of each term. They count for the whole class, in every stream.') : __('The sequences of each term.') }}</p>
            </div>
        </div>
        <button id="btn-save" onclick="saveAll()" disabled
                class="px-5 py-2 bg-[#1e293b] text-white rounded-lg hover:bg-[#334155] transition text-sm font-medium disabled:opacity-50 disabled:cursor-not-allowed flex items-center gap-2">
            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
            <span id="btn-save-text">{{ __('Save') }}</span>
        </button>
    </div>

    @if($terms->count() === 0 || $sequences->count() === 0)
    <div class="bg-amber-50 border border-amber-200 text-amber-700 px-5 py-4 rounded-xl text-sm space-y-1">
        @if($terms->count() === 0)
            <p>{{ __('No terms defined yet.') }} <a href="{{ route('admin.terms.index') }}" class="underline font-medium">{{ __('Create terms first') }}</a>.</p>
        @endif
        @if($sequences->count() === 0)
            <p>{{ __('No exam sequences defined yet.') }} <a href="{{ route('admin.sequences.index') }}" class="underline font-medium">{{ __('Create sequences first') }}</a>.</p>
        @endif
    </div>
    @else

    {{-- Term Tabs --}}
    <div class="mb-4">
        <div class="flex flex-wrap gap-2" id="term-tabs">
            @foreach($terms as $term)
            <button onclick="selectTerm({{ $term->id }})"
                    data-term="{{ $term->id }}"
                    class="term-tab relative px-4 py-2 rounded-lg text-sm font-medium border transition
                           {{ $term->id === ($terms->firstWhere('is_current', true) ?? $terms->first())->id ? 'bg-[#1e293b] text-white border-[#1e293b]' : 'bg-white text-gray-600 border-gray-200 hover:border-gray-300 hover:bg-gray-50' }}">
                {{ $term->name }}
                @if($term->is_current)
                    <span class="ml-1 text-xs bg-emerald-200 text-emerald-800 px-1 rounded">{{ __('CURRENT') }}</span>
                @endif
                {{-- Dirty indicator dot --}}
                <span class="dirty-dot hidden absolute -top-1 -right-1 w-2.5 h-2.5 bg-amber-400 rounded-full border-2 border-white"></span>
                {{-- Count badge --}}
                <span class="count-badge ml-1.5 text-xs opacity-60">0</span>
            </button>
            @endforeach
        </div>
    </div>

    {{-- Stats Bar --}}
    <div class="bg-white rounded-lg border border-gray-200 px-4 py-3 mb-4 flex items-center justify-between">
        <div class="flex items-center gap-6 text-sm">
            <span class="text-gray-500">
                {{ __('Sequences enrolled:') }} <strong id="stat-enrolled" class="text-gray-800">0</strong> / {{ $sequences->count() }}
            </span>
        </div>
        <span id="unsaved-badge" class="hidden text-xs bg-amber-100 text-amber-700 px-2 py-0.5 rounded-full font-medium">
            {{ __('Unsaved changes') }}
        </span>
    </div>

    {{-- Toolbar --}}
    <div class="flex flex-wrap items-center gap-2 mb-3">
        <button onclick="bulkAction('select-all')" class="px-3 py-1.5 text-xs font-medium bg-blue-50 text-blue-700 border border-blue-200 rounded-lg hover:bg-blue-100 transition">
            {{ __('Select All') }}
        </button>
        <button onclick="bulkAction('clear')" class="px-3 py-1.5 text-xs font-medium bg-gray-50 text-gray-600 border border-gray-200 rounded-lg hover:bg-gray-100 transition">
            {{ __('Clear All') }}
        </button>
        <button onclick="bulkAction('copy-to-all-terms')" class="px-3 py-1.5 text-xs font-medium bg-violet-50 text-violet-700 border border-violet-200 rounded-lg hover:bg-violet-100 transition" title="{{ __('Copy current term configuration to all other terms') }}">
            {{ __('Copy to All Terms') }}
        </button>
    </div>

    <div class="bg-white rounded-xl shadow-sm border border-gray-200 overflow-hidden">
        <table class="w-full text-sm">
            <thead class="bg-gray-50 border-b border-gray-200">
                <tr>
                    <th class="w-12 px-4 py-3 text-center">
                        <input type="checkbox" id="check-all" class="rounded border-gray-300"
                               onchange="toggleAll(this.checked)">
                    </th>
                    <th class="px-4 py-3 text-left text-xs font-semibold text-gray-500 uppercase">{{ __('Sequence') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
                @foreach($sequences as $seq)
                <tr class="hover:bg-gray-50 transition-colors">
                    <td class="px-4 py-3 text-center">
                        <input type="checkbox" class="cell-check rounded border-gray-300"
                               data-seq="{{ $seq->id }}"
                               onchange="toggleCell({{ $seq->id }}, this.checked)">
                    </td>
                    <td class="px-4 py-3 font-medium text-gray-800">{{ $seq->name }}</td>
                </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    {{-- Bottom Save --}}
    <div class="mt-4 flex justify-end">
        <button onclick="saveAll()" id="btn-save-bottom" disabled
                class="px-5 py-2 bg-[#1e293b] text-white rounded-lg hover:bg-[#334155] transition text-sm font-medium disabled:opacity-50 disabled:cursor-not-allowed">
            {{ __('Save Changes') }}
        </button>
    </div>

    @can('sequence-enrollment.enroll')
        @include('partials.copy-to-classes', ['action' => route('admin.sequence-enrollments.copy', $form), 'what' => 'sequences'])
    @endcan
    @endif
</div>

{{-- Toast Notification --}}
<div id="toast" class="fixed bottom-6 right-6 z-50 hidden transform transition-all duration-300 translate-y-4 opacity-0">
    <div class="flex items-center gap-3 px-5 py-3 rounded-lg shadow-lg border" id="toast-inner">
        <svg id="toast-icon-success" class="w-5 h-5 text-emerald-500 hidden" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
        <svg id="toast-icon-error" class="w-5 h-5 text-red-500 hidden" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
        <span id="toast-message" class="text-sm font-medium"></span>
    </div>
</div>

<script>
// ── Server Data ──
const formId = {{ $form->id }};
const terms = @json($termsJson);
const sequences = @json($sequencesJson);
const serverEnrollments = @json($enrollments);
const csrfToken = document.querySelector('meta[name="csrf-token"]').content;

// ── State ──
// enrollmentMap: { termId: Set of sequence ids }
let enrollmentMap = {};
let currentTermId = (terms.find(t => t.is_current) || terms[0] || { id: null }).id;
let dirtyTerms = new Set();
let saving = false;

// ── Initialize ──
function init() {
    // Build enrollment map from server data
    terms.forEach(t => { enrollmentMap[t.id] = new Set(); });

    serverEnrollments.forEach(e => {
        if (enrollmentMap[e.term_id]) enrollmentMap[e.term_id].add(e.sequence_id);
    });

    renderTerm();
    updateTermCounts();
}

// ── Term Selection ──
function selectTerm(termId) {
    currentTermId = termId;
    renderTerm();

    document.querySelectorAll('.term-tab').forEach(tab => {
        const tid = parseInt(tab.dataset.term);
        if (tid === termId) {
            tab.classList.add('bg-[#1e293b]', 'text-white', 'border-[#1e293b]');
            tab.classList.remove('bg-white', 'text-gray-600', 'border-gray-200', 'hover:border-gray-300', 'hover:bg-gray-50');
        } else {
            tab.classList.remove('bg-[#1e293b]', 'text-white', 'border-[#1e293b]');
            tab.classList.add('bg-white', 'text-gray-600', 'border-gray-200', 'hover:border-gray-300', 'hover:bg-gray-50');
        }
    });
}

// ── Render Matrix for Current Term ──
function renderTerm() {
    const data = enrollmentMap[currentTermId] || new Set();

    document.querySelectorAll('.cell-check').forEach(cb => { cb.checked = data.has(parseInt(cb.dataset.seq)); });
    updateCheckAll();

    updateStats();
}

// ── Tick ──
function toggleCell(seqId, checked) {
    const data = enrollmentMap[currentTermId];
    if (checked) { data.add(seqId); } else { data.delete(seqId); }
    markDirty();
    updateStats();
    updateCheckAll();
}

// ── Tick all ──
function toggleAll(checked) {
    const data = enrollmentMap[currentTermId];
    sequences.forEach(seq => {
        if (checked) { data.add(seq.id); } else { data.delete(seq.id); }
    });
    document.querySelectorAll('.cell-check').forEach(cb => { cb.checked = checked; });
    markDirty();
    updateStats();
}

function updateCheckAll() {
    const data = enrollmentMap[currentTermId] || new Set();
    const allChecked = sequences.every(seq => data.has(seq.id));
    const el = document.getElementById('check-all');
    if (el) el.checked = allChecked && sequences.length > 0;
}

// ── Bulk Actions ──
function bulkAction(action) {
    const data = enrollmentMap[currentTermId];

    if (action === 'select-all') {
        sequences.forEach(seq => { data.add(seq.id); });
    } else if (action === 'clear') {
        data.clear();
    } else if (action === 'copy-to-all-terms') {
        const source = new Set(data);
        terms.forEach(t => {
            if (t.id !== currentTermId) {
                enrollmentMap[t.id] = new Set(source);
                dirtyTerms.add(String(t.id));
            }
        });
    }

    markDirty();
    renderTerm();
    updateTermCounts();
}

// ── Stats ──
function updateStats() {
    const data = enrollmentMap[currentTermId] || new Set();
    document.getElementById('stat-enrolled').textContent = data.size;
}

// ── Term Counts ──
function updateTermCounts() {
    document.querySelectorAll('.term-tab').forEach(tab => {
        const tid = parseInt(tab.dataset.term);
        const data = enrollmentMap[tid] || new Set();
        tab.querySelector('.count-badge').textContent = data.size;
    });
}

// ── Dirty State ──
function markDirty() {
    dirtyTerms.add(String(currentTermId));
    updateDirtyUI();
    updateTermCounts();
}

function updateDirtyUI() {
    const hasDirty = dirtyTerms.size > 0;

    document.getElementById('btn-save').disabled = !hasDirty;
    document.getElementById('btn-save-bottom').disabled = !hasDirty;
    document.getElementById('unsaved-badge').classList.toggle('hidden', !hasDirty);

    document.querySelectorAll('.term-tab').forEach(tab => {
        const tid = tab.dataset.term;
        const dot = tab.querySelector('.dirty-dot');
        if (dot) dot.classList.toggle('hidden', !dirtyTerms.has(tid));
    });
}

// ── Save ──
async function saveAll() {
    if (saving || dirtyTerms.size === 0) return;
    saving = true;

    const btnSave = document.getElementById('btn-save');
    const btnSaveBottom = document.getElementById('btn-save-bottom');
    const btnText = document.getElementById('btn-save-text');
    btnText.textContent = '{{ __("Saving...") }}';
    btnSave.disabled = true;
    btnSaveBottom.disabled = true;

    let allSuccess = true;
    let totalSaved = 0;
    let why = '';

    for (const tid of [...dirtyTerms]) {
        const termId = parseInt(tid);
        const data = enrollmentMap[termId] || new Set();

        const assignments = [...data].map(id => ({ sequence_id: id }));

        const send = async (confirmed) => {
            const resp = await fetch(`{{ url('admin/sequence-enrollments') }}/${formId}`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                    'Accept': 'application/json'
                },
                body: JSON.stringify({
                    term_id: termId,
                    assignments: assignments,
                    confirmed: confirmed
                })
            });
            return resp.json();
        };
        try {
            let result = await send(false);
            // Marks would stop counting: say how many, and ask.
            if (result.confirm) {
                result = await askAction(result.message, { danger: true, yes: @json(__('Take them out')) })
                    ? await send(true) : { success: false, message: @json(__('Not saved: the sequences are as they were.')) };
            }
            if (result.success) {
                totalSaved += result.count;
                dirtyTerms.delete(tid);
            } else {
                allSuccess = false;
                why = result.message || why;
            }
        } catch (e) {
            allSuccess = false;
        }
    }

    saving = false;
    btnText.textContent = '{{ __("Save") }}';

    if (allSuccess) {
        dirtyTerms.clear();
        updateDirtyUI();
        updateTermCounts();
        showToast('success', `{{ __("Saved successfully!") }} ${totalSaved} {{ __("assignment(s) saved.") }}`);
    } else {
        showToast('error', why || @json(__('Some changes could not be saved. Please try again.')));
        updateDirtyUI();
    }
}

// ── Toast ──
function showToast(type, message) {
    const toast = document.getElementById('toast');
    const inner = document.getElementById('toast-inner');
    const msgEl = document.getElementById('toast-message');
    const iconSuccess = document.getElementById('toast-icon-success');
    const iconError = document.getElementById('toast-icon-error');

    msgEl.textContent = message;
    iconSuccess.classList.toggle('hidden', type !== 'success');
    iconError.classList.toggle('hidden', type !== 'error');

    if (type === 'success') {
        inner.className = 'flex items-center gap-3 px-5 py-3 rounded-lg shadow-lg border bg-emerald-50 border-emerald-200 text-emerald-800';
    } else {
        inner.className = 'flex items-center gap-3 px-5 py-3 rounded-lg shadow-lg border bg-red-50 border-red-200 text-red-800';
    }

    toast.classList.remove('hidden');
    requestAnimationFrame(() => {
        toast.classList.remove('translate-y-4', 'opacity-0');
        toast.classList.add('translate-y-0', 'opacity-100');
    });

    setTimeout(() => {
        toast.classList.remove('translate-y-0', 'opacity-100');
        toast.classList.add('translate-y-4', 'opacity-0');
        setTimeout(() => toast.classList.add('hidden'), 300);
    }, type === 'error' ? 9000 : 3000);
}

// ── Prevent Accidental Navigation ──
window.addEventListener('beforeunload', function(e) {
    if (dirtyTerms.size > 0) {
        e.preventDefault();
        e.returnValue = '';
    }
});

// ── Init ──
document.addEventListener('DOMContentLoaded', init);
</script>
@endsection
