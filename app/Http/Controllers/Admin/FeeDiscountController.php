<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Models\AcademicSession;
use App\Models\FeeCategory;
use App\Models\FeeDiscount;
use App\Models\StudentEnrollment;
use App\Models\StudentFee;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;

class FeeDiscountController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'fee-discount';

    public function index(Request $request)
    {
        $currentSession = AcademicSession::current();
        $query = FeeDiscount::with(['enrollment.student', 'enrollment.classSection.form', 'feeCategory', 'approvedBy']);

        if ($currentSession) {
            $query->whereHas('enrollment', fn ($q) => $q->where('academic_session_id', $currentSession->id));
        }

        if ($reason = $request->input('reason')) {
            $query->where('reason', $reason);
        }

        $list = $this->discountList($request)->filters([
            __('Reason') => $reason ? __(self::REASONS[$reason] ?? ucfirst(str_replace('_', ' ', $reason))) : null,
        ]);

        if ($download = $list->export($query)) {
            return $download;
        }

        $discounts = $list->paginate($query);

        $stats = [
            'total' => FeeDiscount::when($currentSession, fn ($q) => $q->whereHas('enrollment', fn ($sq) => $sq->where('academic_session_id', $currentSession->id)))->count(),
            'scholarship' => FeeDiscount::where('reason', 'scholarship')->when($currentSession, fn ($q) => $q->whereHas('enrollment', fn ($sq) => $sq->where('academic_session_id', $currentSession->id)))->count(),
            'staff_child' => FeeDiscount::where('reason', 'staff_child')->when($currentSession, fn ($q) => $q->whereHas('enrollment', fn ($sq) => $sq->where('academic_session_id', $currentSession->id)))->count(),
            'hardship' => FeeDiscount::where('reason', 'financial_hardship')->when($currentSession, fn ($q) => $q->whereHas('enrollment', fn ($sq) => $sq->where('academic_session_id', $currentSession->id)))->count(),
        ];

        return view('admin.fees.discounts.index', compact('discounts', 'stats', 'list'));
    }

    /** What each reason is called, as the filter on the list names it. */
    private const REASONS = [
        'scholarship' => 'Scholarship', 'staff_child' => 'Staff Child', 'sibling' => 'Sibling',
        'financial_hardship' => 'Financial Hardship', 'merit' => 'Merit', 'other' => 'Other',
    ];

    /** The discount list's columns: what sorts, and what an export writes. */
    private function discountList(Request $request): \App\Support\Listing
    {
        // The pupil's name and class, as values the list can sort on.
        $student = fn (string $column) => StudentEnrollment::query()
            ->join('students', 'students.id', '=', 'student_enrollments.student_id')
            ->whereColumn('student_enrollments.id', 'fee_discounts.student_enrollment_id')
            ->select('students.'.$column)
            ->limit(1);
        $class = fn () => StudentEnrollment::query()
            ->join('class_sections', 'class_sections.id', '=', 'student_enrollments.class_section_id')
            ->whereColumn('student_enrollments.id', 'fee_discounts.student_enrollment_id')
            ->select('class_sections.name')
            ->limit(1);

        return new \App\Support\Listing($request, 'fee-discounts', __('Discounts & Waivers'), [
            'student' => ['label' => __('Student'), 'sort' => fn ($q, $dir) => $q->orderBy($student('last_name'), $dir)->orderBy($student('first_name'), $dir),
                'value' => fn ($d) => $d->enrollment?->student?->full_name],
            'student_id' => ['label' => __('Student ID'), 'value' => fn ($d) => $d->enrollment?->student?->student_id],
            'class' => ['label' => __('Class'), 'sort' => fn ($q, $dir) => $q->orderBy($class(), $dir),
                'value' => fn ($d) => $d->enrollment?->classSection?->name],
            'reason' => ['label' => __('Reason'), 'sort' => 'fee_discounts.reason',
                'value' => fn ($d) => __(self::REASONS[$d->reason] ?? ucfirst(str_replace('_', ' ', (string) $d->reason)))],
            'type' => ['label' => __('Type'), 'sort' => 'fee_discounts.discount_type', 'value' => fn ($d) => __(ucfirst((string) $d->discount_type))],
            // A percentage or an amount, as the Type column says: a plain number either way.
            'value' => ['label' => __('Value'), 'sort' => 'fee_discounts.value', 'value' => fn ($d) => (float) $d->value],
            'applies_to' => ['label' => __('Applies To'),
                'value' => fn ($d) => $d->apply_to === 'all_fees' ? __('All fees') : ($d->feeCategory?->name ?? __('Specific'))],
            'approved_by' => ['label' => __('Approved By'), 'value' => fn ($d) => $d->approvedBy?->full_name ?? __('System')],
            // Newest first, as the list always opened.
            'date' => ['label' => __('Date'), 'sort' => 'fee_discounts.created_at', 'value' => fn ($d) => $d->created_at],
        ], default: 'date', defaultDir: 'desc');
    }

    public function create(Request $request)
    {
        $currentSession = AcademicSession::current();
        $enrollments = collect();
        $categories = FeeCategory::where('is_active', true)->orderBy('name')->get();

        if ($currentSession) {
            $enrollments = StudentEnrollment::with(['student', 'classSection.form'])
                ->onRoll($currentSession->id)
                ->get()
                ->sortBy(fn ($e) => $e->student->last_name);
        }

        return view('admin.fees.discounts.create', compact('enrollments', 'categories'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'student_enrollment_id' => ['required', 'exists:student_enrollments,id'],
            'discount_type' => ['required', 'in:percentage,fixed'],
            'value' => ['required', 'numeric', 'min:0.01'],
            'reason' => ['required', 'in:scholarship,staff_child,sibling,financial_hardship,merit,other'],
            'description' => ['nullable', 'string', 'max:500'],
            'apply_to' => ['required', 'in:all_fees,specific_category'],
            'fee_category_id' => ['required_if:apply_to,specific_category', 'nullable', 'exists:fee_categories,id'],
        ]);

        if ($validated['discount_type'] === 'percentage' && $validated['value'] > 100) {
            return back()->withInput()->withErrors(['value' => __('Percentage discount cannot exceed 100%.')]);
        }

        // A discount that would bring a fee below what has already been paid
        // used to floor the balance at zero and the family's excess vanished.
        // Refuse it here; the excess has to go back as a credit, which is a
        // deliberate act, not a side effect.
        $targets = StudentFee::where('student_enrollment_id', $validated['student_enrollment_id'])
            ->when($validated['apply_to'] === 'specific_category', fn ($q) => $q->where('fee_category_id', $validated['fee_category_id']), fn ($q) => $q->where('full_price', false))
            ->get();
        // One sum off the whole bill is one sum, not that much off every fee.
        $shares = null;
        if ($validated['discount_type'] === 'fixed' && $validated['apply_to'] === 'all_fees') {
            [$shares, $over] = FeeDiscount::shareOut(round((float) $validated['value'], 0), $targets->load('feeCategory'));
            if ($over > 0) {
                return back()->withInput()->with('error', __('This pupil has :left left to pay, less than the discount. Give a smaller sum; what was already paid can be given back as a refund.', ['left' => format_amount(round((float) $validated['value'], 0) - $over).' FCFA']));
            }
            $targets = collect();
        }
        foreach ($targets as $fee) {
            $cut = (new FeeDiscount($validated))->amountOn((float) $fee->original_amount);
            if ((float) $fee->net_amount - $cut < (float) $fee->paid_amount - 0.5) {
                return back()->withInput()->with('error', __('This discount would bring :fee below the :paid already paid. Record the refund or credit for the difference first, then apply a smaller discount.', [
                    'fee' => $fee->feeCategory?->name ?? __('a fee'),
                    'paid' => number_format((float) $fee->paid_amount),
                ]));
            }
        }

        $given = DB::transaction(function () use ($validated, $shares) {
            $discount = FeeDiscount::create(array_merge($validated, [
                'approved_by' => auth()->id(), 'shares' => $shares,
            ]));

            // Apply discount to student fees
            $query = StudentFee::where('student_enrollment_id', $validated['student_enrollment_id']);
            if ($validated['apply_to'] === 'specific_category') {
                $query->where('fee_category_id', $validated['fee_category_id']);
            } else {
                $query->where('full_price', false);
            }

            $given = [];
            foreach ($query->with('feeCategory')->get() as $fee) {
                $off = $shares === null ? $discount->amountOn((float) $fee->original_amount) : ($shares[$fee->id] ?? 0);
                if ($off <= 0) {
                    continue;
                }
                $fee->discount_amount = $fee->discount_amount + $off;
                $fee->recalculate()->save();
                $given[] = __(':amount off :fee', ['amount' => format_amount($off), 'fee' => $fee->feeCategory?->name]);
            }

            return $given;
        });

        return redirect()->route('admin.fee-discounts.index')
            ->with('success', __('Discount applied successfully.').($given ? ' '.implode(', ', $given).'.' : ''));
    }

    public function destroy(FeeDiscount $feeDiscount)
    {
        [$unplanned, $short] = DB::transaction(function () use ($feeDiscount) {
            $fees = StudentFee::with(['paymentPlan', 'feeCategory'])->where('student_enrollment_id', $feeDiscount->student_enrollment_id)
                ->when($feeDiscount->apply_to === 'specific_category', fn ($q) => $q->where('fee_category_id', $feeDiscount->fee_category_id))
                ->get();

            $feeDiscount->delete();

            // Rebuilt from the discounts that remain rather than subtracting
            // this one: the subtraction rounded to the centime while applying
            // rounded to the franc, and left fees a few francs out.
            $remaining = FeeDiscount::where('student_enrollment_id', $feeDiscount->student_enrollment_id)->get();
            $covered = $fees->filter(fn ($fee) => (float) $fee->balance <= 0 && $fee->paymentPlan?->status === 'cancelled');
            foreach ($fees as $fee) {
                $fee->discount_amount = FeeDiscount::takenOff($fee, (float) $fee->original_amount, $remaining) ?? 0;
                $fee->recalculate()->save();
            }

            // A discount that covered a fee in full ended its payment plan.
            // Taken away again, the fee is owed and nobody is to pay it by any date.
            $ended = $covered->filter(fn ($fee) => (float) $fee->balance > 0)
                ->map(fn ($fee) => $fee->feeCategory?->name)->filter()->unique();
            // One that covered a part took instalments off the plan, and they
            // do not come back either: the family's days are now for less.
            $short = $fees->filter(fn ($fee) => $fee->paymentPlan?->status === 'active')->map(function ($fee) {
                $planned = (float) $fee->paymentPlan->installments()->whereNotIn('status', ['paid', 'cancelled'])->get()->sum(fn ($line) => $line->balance);

                return (float) $fee->balance - $planned > 0.01
                    ? __(':fee: :owed is owed and the payment plan asks for :planned.', ['fee' => $fee->feeCategory?->name, 'owed' => format_amount($fee->balance), 'planned' => format_amount($planned)]) : null;
            })->filter()->values();

            return [$ended, $short];
        });

        $said = __('Discount removed and fees recalculated.');
        if ($unplanned->isNotEmpty()) {
            $said .= ' '.__('The payment plan for :fees was ended by the discount and does not come back: make a new one if the family still pays in instalments.', ['fees' => $unplanned->join(', ')]);
        }

        if ($short->isNotEmpty()) {
            $said .= ' '.$short->join(' ').' '.__('The plan was agreed with the discount: cancel it and make a new one if the family pays the rest in instalments too.');
        }

        return redirect()->route('admin.fee-discounts.index')->with('success', $said);
    }
}
