<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Http\Controllers\Controller;
use App\Models\StudentEnrollment;
use App\Models\StudentFee;
use App\Models\Term;
use App\Services\BillReview;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Before and after: what the bill was made for, where the pupil is now, and
 * what each fee becomes (round 4, M2).
 */
class BillReviewController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'assignment-history';

    /** @return array<int, Middleware> */
    protected static function extraMiddleware(): array
    {
        return [
            static::can('assignment-history.edit', ['edit', 'update']),
        ];
    }

    public function edit(Request $request, StudentEnrollment $enrollment, BillReview $bills)
    {
        $enrollment->load(['student', 'classSection', 'stream', 'academicSession', 'term']);
        if (! $enrollment->bill_review) {
            return redirect()->route('admin.student-fees', $enrollment->student_id)->with('success', __('Nothing to decide: this pupil\'s bill has been reviewed.'));
        }

        $terms = Term::orderBy('term_number')->get();
        // The term now running, in the year now running: a class is not always
        // moved on when the term changes, and the pupil's own row then still
        // says the first term.
        $running = $enrollment->academicSession?->is_current ? $terms->firstWhere('is_current', true)?->term_number : null;
        $fromTerm = (int) $request->input('from_term', old('from_term', max((int) $running, (int) ($enrollment->term?->term_number ?? 1))));
        // Moved during the first term: the new price is for the whole year.
        $usual = $terms->contains(fn ($t) => (int) $t->term_number < $fromTerm) ? 'share' : 'new';

        $lines = $bills->lines($enrollment)->map(function (array $line, $id) use ($terms, $fromTerm, $usual, $bills, $enrollment) {
            $amounts = ['keep' => $line['now'], 'share' => BillReview::share($line['now'], $line['new'], $fromTerm, $terms), 'new' => $line['new']];

            return $line + ['amounts' => $amounts, 'chosen' => old("choice.$id", $line['blocked'] ? 'keep' : $usual),
                'net' => array_map(fn ($amount) => $bills->net($enrollment, $line, (int) $id, (float) $amount), $amounts)];
        });

        // The whole bill of the year before and after, and what the pupil owes
        // then, last year's debt included: the page adds it up as lines are
        // answered.
        $bill = ['before' => (float) $enrollment->fees()->sum('net_amount'), 'owes' => (float) StudentFee::owedOn($enrollment)->sum('balance')];
        $change = $lines->sum(fn ($line) => $line['net'][$line['chosen']] - $line['net']['keep']);

        return view('admin.fees.bill-review', [
            'place' => $enrollment, 'student' => $enrollment->student, 'lines' => $lines, 'terms' => $terms, 'fromTerm' => $fromTerm,
            'bill' => $bill, 'change' => $change,
            'was' => BillReview::inWords($enrollment->bill_review),
            'is' => BillReview::inWords(BillReview::placeOf($enrollment->getAttributes())),
            'choices' => ['keep' => __('Keep the bill'), 'share' => __('By terms'), 'new' => __('New price, whole year')],
        ]);
    }

    public function update(Request $request, StudentEnrollment $enrollment, BillReview $bills)
    {
        $data = $request->validate([
            'from_term' => ['required', 'integer', 'min:1'],
            'choice' => ['nullable', 'array'],
            'choice.*' => ['in:keep,share,new'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        // Another person's decision, or a price changed while this page was
        // open: what was answered is no longer what is asked.
        $open = $bills->lines($enrollment)->keys()->map(fn ($id) => (int) $id)->sort()->values()->all();
        $answered = collect($data['choice'] ?? [])->keys()->map(fn ($id) => (int) $id)->sort()->values()->all();
        if ($enrollment->bill_review && $open !== $answered) {
            throw ValidationException::withMessages(['choice' => __('Say what each fee becomes. The bill or the prices may have changed since this page was opened: look at the lines again.')]);
        }

        try {
            $bills->decide($enrollment, $data['choice'] ?? [], (int) $data['from_term'], $data['reason']);
        } catch (RuntimeException $e) {
            return back()->withInput()->with('error', \App\Support\Refusal::says($e));
        }

        return redirect()->route('admin.student-fees', $enrollment->student_id)->with('success', __('The bill is reviewed. The reason is kept with each fee that changed.'));
    }
}
