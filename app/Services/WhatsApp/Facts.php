<?php

namespace App\Services\WhatsApp;

use App\Models\AcademicSession;
use App\Models\AdmissionApplication;
use App\Models\Applicant;
use App\Models\Guardian;
use App\Models\MarksEntryDeadline;
use App\Models\ParentPaymentSubmission;
use App\Models\Payment;
use App\Models\ResultHold;
use App\Models\Student;
use App\Models\Term;
use App\Models\TermResult;
use App\Models\User;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppMessage;
use App\Services\TeacherSubjects;
use App\Support\ResultsWhenOwing;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What an automatic message says, worked out when the list is made and once
 * more in the moment it leaves: hours or days may lie between, and nobody is
 * to be asked for money they have paid since.
 *
 * of() answers the values of the text in the language of the message, or, in
 * the language of the office, why there is nothing to say any more.
 */
class Facts
{
    /** @var array<string, mixed> */
    protected array $known = [];

    public function __construct(protected Family $family)
    {
    }

    /** @return array{values?: list<string>, skip?: string} */
    public function of(WhatsAppMessage $m): array
    {
        $person = $m->person();

        return match (true) {
            $person === null => $this->skip(__('This person is no longer in the system.')),
            $person instanceof Guardian && in_array($m->kind, ['fee_due', 'fee_late'], true) => $this->fee($m, $person),
            $person instanceof Guardian && $m->kind === 'paid' => $this->paid($m, $person),
            $person instanceof Guardian && $m->kind === 'refused' => $this->refused($m, $person),
            $person instanceof Guardian && $m->kind === 'results' => $this->results($m, $person),
            $person instanceof Applicant && $m->kind === 'application' => $this->application($m, $person),
            $person instanceof User && $m->kind === 'deadline' => $this->deadline($m, $person),
            default => $this->skip(__('Unknown kind of message.')),
        };
    }

    /** Fees of all the family's children in one message. */
    protected function fee(WhatsAppMessage $m, Guardian $guardian): array
    {
        $children = collect();
        $why = null;
        foreach ($this->family->childrenOf($guardian) as $child) {
            $parts = $this->partsFor($m->kind, $this->family->owed($child), (string) ($m->about['due'] ?? ''));
            if ($parts->isEmpty()) {
                continue;
            }
            // One child's receipt is being checked: the others are still asked for.
            if ($wait = $this->family->reasonsToWait($child)) {
                $why = $wait[0];

                continue;
            }
            $children->push(['child' => $child, 'parts' => $parts, 'amount' => $parts->sum('amount')]);
        }
        if ($children->isEmpty()) {
            return $this->skip($why ?? __('Paid in the meantime, or the date was changed.'));
        }

        return $this->values($m, fn () => [
            $children->count() === 1
                ? $this->childWith($children[0]['child'], $children[0]['parts']->pluck('name'))
                : $this->list($children->map(fn ($c) => $c['child']->full_name.' ('.format_currency($c['amount']).')')),
            format_currency($children->sum('amount')),
            format_date($children->flatMap(fn ($c) => $c['parts']->pluck('due'))->sort()->first()),
        ]);
    }

    /** The parts of what a child owes that a message of this kind asks for. */
    public function partsFor(string $kind, Collection $owed, string $due): Collection
    {
        return $kind === 'fee_late'
            ? $owed->where('late', true)->values()
            : $owed->filter(fn ($o) => ! $o['late'] && $o['due']?->toDateString() === $due)->values();
    }

    protected function paid(WhatsAppMessage $m, Guardian $guardian): array
    {
        $payment = Payment::with(['enrollment.student', 'allocations.studentFee.feeCategory'])->find($m->subject_id);
        $child = $payment?->enrollment?->student;
        if (! $payment || $payment->isReversed() || ! $child) {
            return $this->skip(__('This payment was taken back.'));
        }
        if (! $this->family->mayKnow($guardian, $child)) {
            return $this->skip(__('This parent is not entitled to news of the child any more.'));
        }
        $left = (float) $this->family->owed($child)->sum('amount');

        return $this->values($m, fn () => [
            format_currency($payment->amount), format_date($payment->payment_date),
            $this->childWith($child, $payment->allocations->map(fn ($a) => $a->studentFee?->feeCategory?->name)),
            $payment->receipt_number,
            $left > 0.005 ? format_currency($left) : __('nothing'),
        ]);
    }

    protected function refused(WhatsAppMessage $m, Guardian $guardian): array
    {
        $row = ParentPaymentSubmission::with('enrollment.student')->find($m->subject_id);
        $child = $row?->enrollment?->student;
        if ($row?->status !== 'rejected' || ! $child) {
            return $this->skip(__('The decision was changed.'));
        }
        if (! $this->family->mayKnow($guardian, $child)) {
            return $this->skip(__('This parent is not entitled to news of the child any more.'));
        }

        return $this->values($m, fn () => [
            format_currency($row->amount), format_date($row->created_at), $child->full_name,
            rtrim(trim((string) $row->review_notes), '. ') ?: __('please ask at the school'),
        ]);
    }

    protected function results(WhatsAppMessage $m, Guardian $guardian): array
    {
        $term = Term::find($m->about['term'] ?? 0);
        [$open, $why] = $this->openCards(array_map('intval', (array) ($m->about['children'] ?? [])), (int) $term?->id, (int) ($m->about['session'] ?? 0));
        $open = $open->filter(fn (Student $child) => $this->family->mayKnow($guardian, $child))->values();
        if ($open->isEmpty()) {
            return $this->skip($why ?? __('The report cards are not open to this family any more.'));
        }

        // Not in the order of the usual two: the term stands before the school.
        return $this->in($m->language, fn () => [
            $m->personName(), $term->name, $this->list($open->pluck('full_name')), $this->school(), $this->page(route('parent.dashboard')),
        ]);
    }

    /**
     * Which of these children have a published card their family may read.
     *
     * @param  list<int>  $studentIds
     * @return array{0: Collection<int, Student>, 1: ?string} the children, and why another is not among them
     */
    public function openCards(array $studentIds, int $termId, int $sessionId): array
    {
        $why = null;
        $kept = ResultsWhenOwing::keptFor($studentIds);
        $open = TermResult::where('term_id', $termId)->where('is_published', true)
            ->whereHas('enrollment', fn ($q) => $q->where('academic_session_id', $sessionId)->whereIn('student_id', $studentIds))
            ->with('enrollment.student')->get()
            ->filter(function (TermResult $card) use ($kept, &$why) {
                if (ResultHold::holds($card)) {
                    $why = __('The card is withheld from the family.');
                } elseif (isset($kept[$card->enrollment->student_id])) {
                    $why = __('The card opens once the fees that are due are paid.');
                } else {
                    return in_array($card->enrollment->student?->status, Family::HERE, true);
                }

                return false;
            })->map(fn (TermResult $card) => $card->enrollment->student)->unique('id')->values();

        return [$open, $why];
    }

    protected function application(WhatsAppMessage $m, Applicant $applicant): array
    {
        $application = AdmissionApplication::find($m->subject_id);
        if (! $application || (int) $application->applicant_id !== $applicant->id || $application->status !== ($m->about['status'] ?? null)) {
            return $this->skip(__('The application has moved on since.'));
        }

        return $this->in($m->language, fn () => [
            $m->personName(), $application->application_number, $application->full_name, $this->school(), $this->page(route('apply.dashboard')),
        ]);
    }

    protected function deadline(WhatsAppMessage $m, User $teacher): array
    {
        $deadline = MarksEntryDeadline::with('sequence')->find($m->subject_id);
        if (! $deadline?->sequence || $deadline->isClosed()) {
            return $this->skip(__('The date has passed or was taken away.'));
        }
        $left = $teacher->is_active ? ($this->marksLeft($deadline)[$teacher->id] ?? []) : [];
        if ($left === []) {
            return $this->skip(__('All their marks came in.'));
        }

        return $this->values($m, fn () => [
            $deadline->sequence->name, format_date($deadline->closes_on),
            trans_choice('{1} 1 sheet (:sheets)|[2,*] :count sheets (:sheets)', count($left),
                ['count' => count($left), 'sheets' => implode(', ', array_slice($left, 0, 4)).(count($left) > 4 ? '…' : '')]),
        ]);
    }

    /** Mark sheets not sent in yet, by teacher. @return array<int, list<string>> */
    public function marksLeft(MarksEntryDeadline $deadline): array
    {
        return $this->known['left'.$deadline->id] ??= $this->countMarksLeft($deadline);
    }

    private function countMarksLeft(MarksEntryDeadline $deadline): array
    {
        $year = AcademicSession::find($deadline->academic_session_id);
        $terms = Term::whereIn('id', DB::table('form_sequence')->where('sequence_id', $deadline->sequence_id)->pluck('term_id'))->get();
        $left = [];
        foreach (User::holdingRole('teacher')->where('is_active', true)->get() as $teacher) {
            foreach ($terms as $term) {
                foreach (app(TeacherSubjects::class)->cards($teacher, $year, $term)->where('nursery', false)->where('pupils', '>', 0) as $card) {
                    $open = collect($card['sequences'])->contains(fn ($c) => $c['sequence']->id === (int) $deadline->sequence_id && in_array($c['status'], ['none', 'draft', 'returned'], true));
                    if ($open) {
                        $left[$teacher->id][] = $card['section']->name.' '.$card['subject']->name;
                    }
                }
            }
        }

        return $left;
    }

    /** Long runs must not answer from what was true when they began. */
    public function forget(): void
    {
        $this->known = [];
    }

    /** Most texts begin with who and which school. */
    protected function values(WhatsAppMessage $m, \Closure $rest): array
    {
        return $this->in($m->language, fn () => [$m->personName(), $this->school(), ...$rest()]);
    }

    /** As the reader's language writes it, whatever the office speaks. */
    protected function in(?string $language, \Closure $say): array
    {
        $before = app()->getLocale();
        app()->setLocale($language ?: $before);
        try {
            return ['values' => array_values($say())];
        } finally {
            app()->setLocale($before);
        }
    }

    protected function childWith(Student $child, Collection $names): string
    {
        $names = $names->filter()->unique()->implode(', ');

        return $child->full_name.($names !== '' ? ' ('.$names.')' : '');
    }

    /** "Mary Tabe, John Tabe and Peter Tabe" */
    protected function list(Collection $names): string
    {
        return $names->values()->join(', ', ' '.__('and').' ');
    }

    protected function school(): string
    {
        return WhatsAppAccount::school();
    }

    /** An address without https://, as people type it. */
    protected function page(string $url): string
    {
        return (string) preg_replace('~^https?://~', '', rtrim($url, '/'));
    }

    private function skip(string $why): array
    {
        return ['skip' => $why];
    }
}
