<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Models\AcademicSession;
use App\Models\FeeCategory;
use App\Models\FeeDiscount;
use App\Models\FeeDiscountRequest;
use App\Models\StudentEnrollment;
use App\Models\StudentFee;
use App\Services\FeeDiscounts;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Discounts: whoever keeps the fees asks, an administrator gives. Taking one
 * away again is for those who hold the right to delete, which the accountant
 * does not.
 */
class FeeDiscountController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'fee-discount';

    /** @return array<int, Middleware> */
    protected static function extraMiddleware(): array
    {
        return [
            // Whoever may only approve has to reach the page the requests are on.
            new Middleware('permission:fee-discount.view|fee-discount.create|fee-discount.edit|fee-discount.delete|fee-discount.approve', only: ['index']),
            static::can('fee-discount.approve', ['approve', 'reject']),
            static::can('fee-discount.create', ['withdraw']),
        ];
    }

    public function index(Request $request, FeeDiscounts $service)
    {
        $currentSession = AcademicSession::current();
        $query = FeeDiscount::with(['enrollment.student', 'enrollment.classSection.form', 'enrollment.academicSession', 'feeCategory', 'approvedBy']);

        // This year's discounts, and those given since last year ended on an
        // older bill: a request approved after the year was changed comes off
        // last year's bill, and has to be found here to be taken away again.
        // The year is often changed in the holidays, before its first day; it is
        // sometimes changed before last year's last day too, and then what
        // tells is that the pupil already had this year's place.
        $since = $currentSession?->start_date->toDateString();
        $lastEnded = $currentSession ? AcademicSession::where('start_date', '<', $since)->max('end_date') : null;
        $since = $lastEnded ? min($since, substr((string) $lastEnded, 0, 10)) : $since;
        $ofThisYear = fn ($q) => $q->when($currentSession, fn ($q) => $q->where(fn ($q) => $q
            ->whereHas('enrollment', fn ($e) => $e->where('academic_session_id', $currentSession->id))
            ->orWhere('fee_discounts.created_at', '>=', $since)
            ->orWhereExists(fn ($x) => $x->from('student_enrollments as held_on')
                ->join('student_enrollments as this_year', 'this_year.student_id', '=', 'held_on.student_id')
                ->whereColumn('held_on.id', 'fee_discounts.student_enrollment_id')
                ->where('this_year.academic_session_id', $currentSession->id)
                ->whereColumn('this_year.created_at', '<=', 'fee_discounts.created_at'))));
        $ofThisYear($query);

        if ($reason = $request->input('reason')) {
            $query->where('reason', $reason);
        }

        $list = $this->discountList($request, $currentSession?->id)->filters([
            __('Reason') => $reason ? __(self::REASONS[$reason] ?? ucfirst(str_replace('_', ' ', $reason))) : null,
        ]);

        if ($download = $list->export($query)) {
            return $download;
        }

        $discounts = $list->paginate($query);

        $stats = [
            'total' => $ofThisYear(FeeDiscount::query())->count(),
            'scholarship' => $ofThisYear(FeeDiscount::where('reason', 'scholarship'))->count(),
            'staff_child' => $ofThisYear(FeeDiscount::where('reason', 'staff_child'))->count(),
            'hardship' => $ofThisYear(FeeDiscount::where('reason', 'financial_hardship'))->count(),
        ];

        $waiting = FeeDiscountRequest::waiting()->with(['enrollment.student', 'enrollment.classSection', 'enrollment.academicSession', 'feeCategory', 'requestedBy'])->oldest('id')->get();
        // What each pupil holds already: the same discount is not given twice unseen.
        $held = FeeDiscount::with('feeCategory')->whereIn('student_enrollment_id', $waiting->pluck('student_enrollment_id'))->oldest('id')->get()->groupBy('student_enrollment_id');
        $waiting = $waiting->map(fn (FeeDiscountRequest $r) => (object) (['request' => $r, 'held' => $held->get($r->student_enrollment_id, collect())]
            + $service->effect($r->only(FeeDiscountRequest::TERMS))));
        // An answer stays in view for a month, for the person who asked.
        $refused = FeeDiscountRequest::where('status', FeeDiscountRequest::REJECTED)->where('reviewed_at', '>=', now()->subDays(30))
            ->with(['enrollment.student', 'feeCategory', 'requestedBy', 'reviewedBy'])->latest('reviewed_at')->limit(20)->get();

        return view('admin.fees.discounts.index', compact('discounts', 'stats', 'list', 'waiting', 'refused')
            + ['reasons' => self::REASONS, 'asks' => ! FeeDiscounts::givesAlone($request->user()), 'currentYear' => $currentSession?->id]);
    }

    /** What each reason is called, as the filter on the list names it. */
    private const REASONS = [
        'scholarship' => 'Scholarship', 'staff_child' => 'Staff Child', 'sibling' => 'Sibling',
        'financial_hardship' => 'Financial Hardship', 'merit' => 'Merit', 'other' => 'Other',
    ];

    /** The discount list's columns: what sorts, and what an export writes. */
    private function discountList(Request $request, ?int $currentYear): \App\Support\Listing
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
            // With the year, when the bill is not this year's.
            'class' => ['label' => __('Class'), 'sort' => fn ($q, $dir) => $q->orderBy($class(), $dir),
                'value' => fn ($d) => $currentYear && $d->enrollment && (int) $d->enrollment->academic_session_id !== $currentYear
                    ? trim($d->enrollment->classSection?->name.' ('.$d->enrollment->academicSession?->name.')')
                    : $d->enrollment?->classSection?->name],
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

        return view('admin.fees.discounts.create', compact('enrollments', 'categories') + ['asks' => ! FeeDiscounts::givesAlone($request->user())]);
    }

    public function store(Request $request, FeeDiscounts $discounts)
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
        if ($validated['apply_to'] === 'all_fees') {
            $validated['fee_category_id'] = null;   // chosen before, then hidden on the page
        }

        if (! FeeDiscounts::givesAlone($request->user())) {
            // The administrator decides on what is written here.
            $request->validate(['description' => ['required', 'string', 'min:5']], ['description.*' => __('Write why the family should have this discount: the administrator decides on it.')]);

            try {
                $asked = $discounts->ask($validated);
            } catch (\PDOException $e) {
                throw $e;   // a fault of the database is not a refusal: its SQL is never put on the screen
            } catch (RuntimeException $e) {
                return back()->withInput()->with('error', \App\Support\Refusal::says($e));
            }

            return redirect()->route('admin.fee-discounts.index')
                ->with('success', __('Sent for approval: :what. The bill changes when an administrator approves.', ['what' => $asked->inWords()])
                    .($discounts->effect($validated)['off']->isEmpty() ? ' '.FeeDiscounts::nothingComesOff(given: false) : ''));
        }

        try {
            $given = $discounts->give($validated);
        } catch (\PDOException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            return back()->withInput()->with('error', \App\Support\Refusal::says($e));
        }

        return redirect()->route('admin.fee-discounts.index')->with('success', $this->said($given));
    }

    /** @param  list<string>  $given */
    private function said(array $given): string
    {
        return $given ? __('Discount applied successfully.').' '.implode(', ', $given).'.' : FeeDiscounts::nothingComesOff(given: true);
    }

    public function approve(FeeDiscountRequest $discountRequest, FeeDiscounts $discounts)
    {
        try {
            return back()->with('success', $this->said($discounts->approve($discountRequest)));
        } catch (\PDOException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            return back()->with('error', \App\Support\Refusal::says($e));
        }
    }

    public function reject(Request $request, FeeDiscountRequest $discountRequest, FeeDiscounts $discounts)
    {
        $data = $request->validate(['rejection_reason' => ['required', 'string', 'min:5', 'max:500']]);

        try {
            $discounts->reject($discountRequest, $data['rejection_reason']);
        } catch (\PDOException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            return back()->with('error', \App\Support\Refusal::says($e));
        }

        return back()->with('success', __('The discount was refused. The person who asked sees your reason.'));
    }

    public function withdraw(FeeDiscountRequest $discountRequest, FeeDiscounts $discounts)
    {
        try {
            $discounts->withdraw($discountRequest);
        } catch (\PDOException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            return back()->with('error', \App\Support\Refusal::says($e));
        }

        return back()->with('success', __('The request was taken back.'));
    }

    public function destroy(FeeDiscount $feeDiscount)
    {
        [$unplanned, $short] = DB::transaction(function () use ($feeDiscount) {
            // The enrolment first, then its fees: the order payments lock in.
            \App\Models\StudentEnrollment::whereKey($feeDiscount->student_enrollment_id)->lockForUpdate()->value('id');
            $fees = StudentFee::with(['paymentPlan', 'feeCategory'])->lockForUpdate()->where('student_enrollment_id', $feeDiscount->student_enrollment_id)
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
