<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Models\AcademicSession;
use App\Models\FeeBreakdown;
use App\Models\FeeCategory;
use App\Models\FeeStructure;
use App\Models\Form;
use App\Models\Stream;
use App\Models\StudentEnrollment;
use App\Models\StudentFee;
use App\Services\FeeAdjustment;
use App\Support\FeeCalendar;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;

class FeeStructureController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'fee-structure';

    /** @return array<int, Middleware> */
    protected static function extraMiddleware(): array
    {
        return [
            static::can('fee-structure.view', ['getStreamsByForm', 'loadCategories', 'loadExisting', 'whoIsBilled']),
        ];
    }

    public function index(Request $request)
    {
        $currentSession = AcademicSession::current();
        $forms = Form::active()->forCurrentLevel()->ordered()->get();

        $formId = $request->input('form_id');
        $streamId = $request->input('stream_id');

        // Load streams for the selected form (for repopulating the dropdown)
        $streams = $formId ? Form::find($formId)?->streams()->orderBy('name')->get() ?? collect() : collect();

        $structures = FeeStructure::with(['form', 'stream', 'feeCategory', 'breakdowns'])
            ->when($currentSession, fn ($q) => $q->where('academic_session_id', $currentSession->id))
            ->when($formId, fn ($q) => $q->where('form_id', $formId), fn ($q) => $q->whereHas('form', fn ($f) => $f->forCurrentLevel()))
            ->when($formId && $streamId, fn ($q) => $q->where('stream_id', $streamId))
            ->orderBy('form_id')
            ->orderBy('stream_id')
            ->get()
            ->groupBy(function ($s) {
                $label = $s->form->name;
                if ($s->stream) {
                    $label .= ' - ' . $s->stream->name;
                } elseif ($s->form->has_streams) {
                    $label .= ' - ' . __('All Streams');
                }
                return $label;
            });

        // A price that changed after the class was billed stays in sight until
        // somebody says what becomes of the bills.
        $otherPrice = $structures->flatten()->mapWithKeys(fn (FeeStructure $s) => [$s->id => $s->billedAnotherPrice()->sum('pupils')])->filter();

        return view('admin.fees.structures.index', compact('structures', 'forms', 'streams', 'formId', 'streamId', 'otherPrice'));
    }

    public function create()
    {
        $forms = Form::active()->forCurrentLevel()->ordered()->get();

        return view('admin.fees.structures.create', compact('forms'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'form_id' => ['required', 'exists:forms,id'],
            'stream_id' => ['nullable', 'exists:streams,id'],
            'fees' => ['required', 'array', 'min:1'],
            'fees.*.category_id' => ['required', 'exists:fee_categories,id'],
            'fees.*.amount' => ['required', 'numeric', 'min:0'],
            'fees.*.breakdowns' => ['nullable', 'array'],
            'fees.*.breakdowns.*.name' => ['required_with:fees.*.breakdowns', 'string', 'max:150'],
            'fees.*.breakdowns.*.amount' => ['required_with:fees.*.breakdowns', 'numeric', 'min:0'],
        ]);

        $currentSession = AcademicSession::current();
        if (!$currentSession) {
            return back()->with('error', __('No active academic session found.'))->withInput();
        }

        DB::transaction(function () use ($validated, $currentSession) {
            foreach ($validated['fees'] as $fee) {
                if ($fee['amount'] <= 0) continue;

                $structure = FeeStructure::updateOrCreate(
                    [
                        'academic_session_id' => $currentSession->id,
                        'form_id' => $validated['form_id'],
                        'stream_id' => $validated['stream_id'] ?? null,
                        'fee_category_id' => $fee['category_id'],
                    ],
                    ['amount' => $fee['amount']]
                );
                // The days stay; the parts follow the price.
                if ($structure->instalments && abs(array_sum(array_column($structure->instalments, 'amount')) - (float) $fee['amount']) > 0.5) {
                    $structure->update(['instalments' => FeeCalendar::spread($structure->instalments, (float) $fee['amount'])]);
                }

                // Sync breakdowns
                $structure->breakdowns()->delete();
                if (!empty($fee['breakdowns'])) {
                    $order = 0;
                    foreach ($fee['breakdowns'] as $bd) {
                        if (empty($bd['name']) || $bd['amount'] <= 0) continue;
                        $structure->breakdowns()->create([
                            'name' => $bd['name'],
                            'amount' => $bd['amount'],
                            'sort_order' => $order++,
                        ]);
                    }
                }
            }
        });

        // Pupils already in the class this year are billed what the structure
        // now adds. Promotion places pupils in the new year before its fees
        // are set, so without this they began the year owing nothing. Fees
        // already billed are left as they are: changing one is an adjustment.
        $billed = 0;
        foreach (\App\Models\ClassSection::where('form_id', $validated['form_id'])->pluck('id') as $sectionId) {
            $billed += \App\Models\StudentEnrollment::syncFeesForClass((int) $sectionId, (int) $currentSession->id)['assigned'];
        }

        return redirect()->route('admin.fee-structures.index')
            ->with('success', $billed > 0
                ? trans_choice('{1} Fee structure saved. 1 fee billed to pupils already in the class.|[2,*] Fee structure saved. :count fees billed to pupils already in the class.', $billed, ['count' => $billed])
                : __('Fee structure saved successfully.'));
    }

    public function edit(FeeStructure $feeStructure)
    {
        $feeStructure->load(['feeCategory', 'form', 'stream', 'breakdowns']);
        // What the class was billed, and which of those prices were this
        // class's own: the others were agreed with a family.
        $billed = $feeStructure->billedAt();
        $had = $feeStructure->pricesItHad();

        return view('admin.fees.structures.edit', compact('feeStructure', 'billed', 'had'));
    }

    /**
     * The price of a class, the days it is to be paid by, and, when pupils
     * were already billed another price, what becomes of their bills. That is
     * asked, never assumed: a price typed wrong is put right for everybody,
     * one raised in the middle of the year may be for new pupils only.
     */
    public function update(Request $request, FeeStructure $feeStructure)
    {
        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'min:0'],
            'instalments' => ['nullable', 'array', 'max:'.FeeCalendar::PARTS],
            'instalments.*.due' => ['nullable', 'date'],
            'instalments.*.amount' => ['nullable', 'numeric', 'min:0'],
            'every_class' => ['nullable', 'boolean'],
            'billed' => ['nullable', 'in:keep,change'],
            'prices' => ['nullable', 'array'],
            'prices.*' => ['numeric'],
            'breakdowns' => ['nullable', 'array'],
            'breakdowns.*.name' => ['required_with:breakdowns', 'string', 'max:150'],
            'breakdowns.*.amount' => ['required_with:breakdowns', 'numeric', 'min:0'],
        ]);

        $price = (float) $validated['amount'];
        $days = $feeStructure->instalments;
        if ($request->has('instalments')) {
            [$days, $wrong] = FeeCalendar::read($validated['instalments'], $price);
            if ($wrong) {
                return back()->withInput()->withErrors(['instalments' => $wrong]);
            }
        } elseif ($days) {
            $days = FeeCalendar::spread($days, $price);
        }

        $others = $feeStructure->billedAt()->reject(fn ($row) => $row['price'] === $price);
        if ($price !== (float) $feeStructure->amount && $others->isNotEmpty() && empty($validated['billed'])) {
            return back()->withInput()->withErrors(['billed' => trans_choice('{1} :count pupil is already billed another price. Say whether their bill changes too.|[2,*] :count pupils are already billed another price. Say whether their bills change too.', $others->sum('pupils'), ['count' => $others->sum('pupils')])]);
        }

        $changed = 0;
        $left = [];
        DB::transaction(function () use ($validated, $feeStructure, $request, $price, $days, &$changed, &$left) {
            $before = $feeStructure->instalments;
            $had = $feeStructure->pricesItHad();
            $feeStructure->update(['amount' => $price, 'instalments' => $days]);

            if (($validated['billed'] ?? null) === 'change') {
                [$changed, $left] = $this->changeBills($feeStructure, isset($validated['prices']) ? array_map('floatval', $validated['prices']) : $had);
            }
            if ($feeStructure->wasChanged('instalments')) {
                FeeCalendar::apply($feeStructure, $before);
            }
            if ($request->boolean('every_class')) {
                foreach (FeeStructure::where('academic_session_id', $feeStructure->academic_session_id)
                    ->where('fee_category_id', $feeStructure->fee_category_id)->whereKeyNot($feeStructure->id)->get() as $other) {
                    $were = $other->instalments;
                    $other->update(['instalments' => FeeCalendar::spread($days, (float) $other->amount)]);
                    FeeCalendar::apply($other, $were);
                }
            }

            $feeStructure->breakdowns()->delete();
            if (!empty($validated['breakdowns'])) {
                $order = 0;
                foreach ($validated['breakdowns'] as $bd) {
                    if (empty($bd['name']) || $bd['amount'] <= 0) continue;
                    $feeStructure->breakdowns()->create([
                        'name' => $bd['name'],
                        'amount' => $bd['amount'],
                        'sort_order' => $order++,
                    ]);
                }
            }
        });

        $said = redirect()->route('admin.fee-structures.index')
            ->with('success', __('Fee amount updated.').($changed ? ' '.trans_choice('{1} :count bill changed to :price.|[2,*] :count bills changed to :price.', $changed, ['count' => $changed, 'price' => format_amount($price)]) : ''));

        return $left ? $said->with('warning', __('These bills were not changed: :list', ['list' => implode('; ', $left)])) : $said;
    }

    /**
     * Give the bills made at these prices the price of the class. What a
     * family paid over a lower price goes to what else it owes, then to its
     * credit. A fee on a payment plan is left as it is: its instalments would
     * no longer add up.
     *
     * @param  list<float>  $prices
     * @return array{0: int, 1: list<string>} bills changed, and those left with the reason
     */
    private function changeBills(FeeStructure $structure, array $prices): array
    {
        $adjust = app(FeeAdjustment::class);
        $changed = 0;
        $left = [];
        $fees = $structure->billedFees()->with(['enrollment.student', 'feeCategory'])->orderBy('id')->get()
            ->filter(fn (StudentFee $fee) => (float) $fee->original_amount !== (float) $structure->amount && in_array((float) $fee->original_amount, $prices, true));
        foreach ($fees as $fee) {
            if ($adjust->onActivePlan($fee)) {
                $left[] = __(':pupil (on a payment plan)', ['pupil' => $fee->enrollment->student->full_name]);

                continue;
            }
            try {
                $adjust->reprice($fee, (float) $structure->amount, __('the price of the class changed'));
                $changed++;
            } catch (\RuntimeException $e) {
                $left[] = $fee->enrollment->student->full_name.' ('.\App\Support\Refusal::says($e).')';
            }
        }

        return [$changed, $left];
    }

    public function destroy(FeeStructure $feeStructure)
    {
        $feeStructure->delete();

        return redirect()->route('admin.fee-structures.index')
            ->with('success', __('Fee structure entry deleted.'));
    }

    // ===== AJAX Endpoints =====

    public function getStreamsByForm(Form $form)
    {
        return response()->json(
            $form->streams()->where('is_active', true)->get(['streams.id', 'streams.name', 'streams.code'])
        );
    }

    public function loadCategories()
    {
        $categories = FeeCategory::where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'code', 'is_mandatory', 'is_tuition', 'is_boarding']);

        return response()->json($categories);
    }

    public function loadExisting(Request $request)
    {
        $request->validate([
            'form_id' => ['required', 'exists:forms,id'],
            'stream_id' => ['nullable', 'exists:streams,id'],
        ]);

        $currentSession = AcademicSession::current();

        $existing = FeeStructure::with('breakdowns')
            ->where('academic_session_id', $currentSession?->id)
            ->where('form_id', $request->form_id)
            ->where('stream_id', $request->stream_id)
            ->get()
            ->keyBy('fee_category_id');

        return response()->json($existing);
    }

    /**
     * Read back before saving: how many pupils of the class will be billed,
     * and what they were billed already.
     */
    public function whoIsBilled(Request $request)
    {
        $data = $request->validate([
            'form_id' => ['required', 'exists:forms,id'],
            'stream_id' => ['nullable', 'exists:streams,id'],
        ]);
        $session = AcademicSession::current();

        $pupils = $session ? StudentEnrollment::onRoll($session->id)->where('student_enrollments.status', '!=', 'completed')
            ->whereHas('classSection', fn ($q) => $q->where('form_id', $data['form_id']))
            ->when($data['stream_id'] ?? null, fn ($q, $stream) => $q->where('stream_id', $stream))
            ->count() : 0;
        $billed = FeeStructure::where('academic_session_id', $session?->id)->where('form_id', $data['form_id'])->where('stream_id', $data['stream_id'] ?? null)
            ->get()->mapWithKeys(fn (FeeStructure $s) => [$s->fee_category_id => $s->billedAt()])->filter(fn ($rows) => $rows->isNotEmpty());

        return response()->json(['pupils' => $pupils, 'billed' => (object) $billed->all()]);
    }
}
