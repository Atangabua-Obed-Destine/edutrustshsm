<?php

namespace App\Services\WhatsApp;

use App\Models\AcademicSession;
use App\Models\Applicant;
use App\Models\Guardian;
use App\Models\MarksEntryDeadline;
use App\Models\Student;
use App\Models\StudentFee;
use App\Models\Term;
use App\Models\TermResult;
use App\Models\User;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppBatch;
use App\Models\WhatsAppConsent;
use App\Models\WhatsAppMessage;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Makes the lists of messages to many people: once a day the fees falling due,
 * the late ones and the marks deadlines, and the report cards when they are
 * published. Each is one list with who is on it and who is left out, and why.
 *
 * A family is one line of a list, whatever the number of its children.
 *
 * In "check" a list waits for an office; in "auto" it goes straight into the
 * line.
 */
class Planner
{
    /** Days a fee is given to arrive before the first "it is late". */
    public const GRACE_DAYS = 3;

    /** Time to notice a mistake and take the cards back. */
    public const RESULTS_WAIT_MINUTES = 30;

    public function __construct(protected Outbox $outbox, protected Facts $facts, protected Family $family)
    {
    }

    /** Once a day, from the hour messages may go. @return array<string, int> messages per kind */
    public function day(?CarbonInterface $now = null): array
    {
        $now ??= now();
        $account = WhatsAppAccount::current();
        $this->dropOld($now);

        if (! $account->ready() || Outbox::closedNow($account, $now) || $account->planned_on?->isSameDay($now)) {
            return [];
        }
        $account->forceFill(['planned_on' => $now->toDateString()])->save();
        $this->facts->forget();

        $made = [];
        foreach (['fee_late' => 'lateFees', 'fee_due' => 'dueFees', 'deadline' => 'deadlines'] as $kind => $make) {
            if (! $account->uses($kind)) {
                continue;
            }
            try {
                $made[$kind] = $this->{$make}($account, $now);
            } catch (\Throwable $e) {
                // One kind must not take the others with it.
                Log::error('WhatsApp list could not be made', ['kind' => $kind, 'error' => $e->getMessage(), 'at' => basename($e->getFile()).':'.$e->getLine()]);
            }
        }

        return $made;
    }

    protected function lateFees(WhatsAppAccount $account, CarbonInterface $now): int
    {
        $list = $this->open($account, 'fee_late', $now->toDateString(), __('Late fees, :date', ['date' => format_date($now)]));
        $grace = $now->copy()->startOfDay()->subDays(self::GRACE_DAYS)->toDateString();

        $families = $this->families(fn (Collection $owed) => $owed->where('late', true)
            ->filter(fn ($o) => $o['due']->toDateString() <= $grace)->map(fn ($o) => $o['due']->toDateString())->min(), $list);
        foreach ($families as [$parent, $children]) {
            // Counted from the oldest unpaid date: a new late fee is a new
            // matter, but no reason to write twice in one week.
            $since = $children->min();
            $times = WhatsAppMessage::where('once', 'like', "late:{$parent->id}:{$since}:%")->count();
            $last = WhatsAppMessage::where('kind', 'fee_late')->where('person_type', WhatsAppConsent::GUARDIAN)->where('person_id', $parent->id)->max('created_at');
            if ($times >= (int) $account->setting('late_times')
                || ($last && Carbon::parse($last)->startOfDay()->gt($now->copy()->startOfDay()->subDays((int) $account->setting('late_every'))))) {
                continue;
            }
            $this->add($list, $parent, ['once' => "late:{$parent->id}:{$since}:".($times + 1)]);
        }

        return $this->close($list);
    }

    protected function dueFees(WhatsAppAccount $account, CarbonInterface $now): int
    {
        $list = $this->open($account, 'fee_due', $now->toDateString(), __('Fees to pay soon, :date', ['date' => format_date($now)]));
        $days = $this->days($account->setting('days_before'));

        // Each family's nearest date still to come. A reminder missed on a
        // Sunday goes on Monday: the nearest one still ahead counts.
        $families = $this->families(fn (Collection $owed) => $owed->filter(fn ($o) => ! $o['late'] && $o['due'])
            ->map(fn ($o) => $o['due']->toDateString())->filter(fn ($due) => $this->step($days, $now, $due) !== null)->min(), $list);
        foreach ($families as [$parent, $children]) {
            // Two messages about fees on one morning are one too many.
            if (WhatsAppMessage::where('kind', 'fee_late')->where('person_type', WhatsAppConsent::GUARDIAN)->where('person_id', $parent->id)->whereDate('created_at', $now->toDateString())->exists()) {
                continue;
            }
            $due = $children->min();
            $this->add($list, $parent, ['about' => ['due' => $due], 'once' => "due:{$parent->id}:{$due}:".$this->step($days, $now, $due)]);
        }

        return $this->close($list);
    }

    protected function deadlines(WhatsAppAccount $account, CarbonInterface $now): int
    {
        $n = 0;
        $days = $this->days($account->setting('deadline_days'));
        $deadlines = MarksEntryDeadline::with('sequence')->where('academic_session_id', AcademicSession::current()?->id)
            ->whereDate('closes_on', '>=', $now->toDateString())->orderBy('closes_on')->get();
        foreach ($deadlines as $deadline) {
            $day = $deadline->closes_on->toDateString();
            $step = $this->step($days, $now, $day);
            if ($step === null || ! $deadline->sequence) {
                continue;
            }
            $list = $this->open($account, 'deadline', "{$deadline->id}:{$day}:{$step}", __(':title marks close on :date', ['title' => $deadline->sequence->name, 'date' => format_date($deadline->closes_on)]));
            foreach (User::whereIn('id', array_keys($this->facts->marksLeft($deadline)))->orderBy('id')->get() as $teacher) {
                $this->add($list, $teacher, ['subject' => $deadline->id, 'once' => "deadline:{$deadline->id}:{$day}:{$step}:{$teacher->id}"]);
            }
            $n += $this->close($list);
        }

        return $n;
    }

    /**
     * Report cards were published. A family with children in three classes
     * hears once about the three, and nobody twice about the same card.
     *
     * @param  list<int>  $termResultIds
     */
    public function results(array $termResultIds): int
    {
        $account = WhatsAppAccount::current();
        if (! $account->uses('results')) {
            return 0;
        }
        $n = 0;
        $cards = TermResult::whereIn('id', $termResultIds)->where('is_published', true)
            // A year recorded from the old papers is no news to anybody.
            ->where(fn ($q) => $q->whereNull('source')->orWhere('source', '!=', 'recorded'))
            ->with(['enrollment.student', 'enrollment.academicSession'])->get()->filter(fn ($card) => $card->enrollment?->student);
        foreach ($cards->groupBy(fn ($card) => $card->term_id.':'.$card->enrollment->academic_session_id) as $of => $some) {
            [$term, $session] = array_map('intval', explode(':', $of));
            $list = $this->open($account, 'results', $of.':'.today()->toDateString(), __('Report cards of :term, :date', ['term' => Term::find($term)?->name, 'date' => format_date(today())]));
            $families = [];
            foreach ($some->map(fn ($card) => $card->enrollment->student)->unique('id') as $child) {
                if (! in_array($child->status, Family::HERE, true)) {
                    continue;
                }
                [$open, $why] = $this->facts->openCards([$child->id], $term, $session);
                if ($open->isEmpty()) {
                    $this->leave($list, $this->family->parents($child)->first(), $child, $why ?? __('The report cards are not open to this family any more.'));

                    continue;
                }
                $parent = $this->family->recipient($child);
                if ($parent) {
                    $families[$parent->id] = [$parent, [...($families[$parent->id][1] ?? []), $child->id]];
                } else {
                    $this->nobody($list, $child);
                }
            }
            foreach ($families as [$parent, $children]) {
                $this->tell($list, $parent, $children, $term, $session);
            }
            $n += $this->close($list);
        }

        return $n;
    }

    /** @param  list<int>  $children  whose cards came out */
    private function tell(array &$list, Guardian $parent, array $children, int $term, int $session): void
    {
        $prefix = "results:{$parent->id}:{$session}:{$term}:";
        DB::transaction(function () use (&$list, $parent, $children, $term, $session, $prefix) {
            $before = WhatsAppMessage::where('once', 'like', $prefix.'%')->lockForUpdate()->get();
            $told = $before->where('status', '!=', WhatsAppMessage::SKIPPED)->flatMap(fn ($m) => $m->about['children'] ?? [])->all();
            $new = array_values(array_diff($children, $told));
            if ($new === []) {
                return;
            }
            // The message about a brother's card has not left yet: it takes this one along.
            $open = $before->first(fn ($m) => $m->status === ($list['batch']->status === WhatsAppBatch::CHECK ? WhatsAppMessage::CHECK : WhatsAppMessage::WAITING) && $m->tries === 0);
            if ($open) {
                $open->about = ['children' => [...$open->about['children'], ...$new]] + $open->about;
                if (is_array($this->outbox->write($open))) {
                    $open->save();
                }

                return;
            }
            $this->add($list, $parent, [
                'about' => ['term' => $term, 'session' => $session, 'children' => $new], 'once' => $prefix.($before->count() + 1),
                'after' => now()->addMinutes(self::RESULTS_WAIT_MINUTES),
            ]);
        });
    }

    /**
     * The families with something to say to, and what the question found for
     * each of their children. Those nobody may be written to about are put
     * down as left out.
     *
     * @param  \Closure(Collection): ?string  $ask  of what one child owes; null when this list is not about it
     * @return array<int, array{0: Guardian, 1: Collection<int, string>}>
     */
    private function families(\Closure $ask, array &$list): array
    {
        $families = [];
        $owing = Student::whereIn('status', Family::HERE)
            ->whereIn('id', StudentFee::where('student_fees.balance', '>', 0.005)->join('student_enrollments as se', 'se.id', '=', 'student_fees.student_enrollment_id')->select('se.student_id'));
        foreach ($owing->lazyById(100) as $child) {
            $found = $ask($this->family->owed($child));
            if ($found === null) {
                continue;
            }
            $parent = $this->family->recipient($child);
            if (! $parent) {
                $this->nobody($list, $child);
            } elseif ($wait = $this->family->reasonsToWait($child)) {
                $this->leave($list, $parent, $child, $wait[0]);
            } else {
                $families[$parent->id] = [$parent, ($families[$parent->id][1] ?? collect())->push($found)];
            }
        }

        return $families;
    }

    /** @return Collection<int, int> */
    private function days(array $days): Collection
    {
        return collect($days)->map(fn ($d) => (int) $d)->filter(fn ($d) => $d >= 0)->sort()->values();
    }

    /** The nearest reminder still ahead of a date: the 7 of "7 and 1 days before" when 5 are left. */
    private function step(Collection $days, CarbonInterface $now, string $date): ?int
    {
        $left = (int) round($now->copy()->startOfDay()->diffInDays(Carbon::parse($date)->startOfDay(), false));

        return $left < 0 ? null : $days->first(fn ($d) => $left <= $d);
    }

    /** @return array{batch: WhatsAppBatch, added: int, left: array} */
    protected function open(WhatsAppAccount $account, string $kind, string $about, string $title): array
    {
        $status = $account->mode($kind) === WhatsAppAccount::AUTO ? WhatsAppBatch::SENT : WhatsAppBatch::CHECK;
        // More for a list that is still being looked at is added to it.
        $batch = WhatsAppBatch::where('kind', $kind)->where('about', $about)->where('status', $status)->latest('id')->first()
            ?? new WhatsAppBatch(['kind' => $kind, 'about' => $about, 'title' => mb_substr($title, 0, 191), 'status' => $status]);

        return ['batch' => $batch, 'added' => 0, 'left' => $batch->left_out ?? []];
    }

    protected function add(array &$list, Guardian|Applicant|User $person, array $m): void
    {
        $batch = $list['batch'];
        if (! $batch->exists) {
            $batch->save();
        }
        $got = $this->outbox->prepare($batch->kind, $person, ['batch' => $batch] + $m);
        if ($got instanceof WhatsAppMessage) {
            $list['added']++;
        } elseif (is_string($got)) {
            $this->leave($list, $person, null, $got);
        }
    }

    /** Nobody of this child's family may be written to: the main contact's answer says why. */
    private function nobody(array &$list, Student $child): void
    {
        $main = $this->family->parents($child)->first();
        $this->leave($list, $main, $child, $main ? $this->outbox->unwilling(WhatsAppConsent::of($main)) ?? __('No mobile number that WhatsApp can use.') : __('No parent is on the record.'));
    }

    private function leave(array &$list, Guardian|Applicant|User|null $person, ?Student $child, string $why): void
    {
        $name = WhatsAppConsent::name($person);
        $list['left'][($person ? WhatsAppConsent::type($person).$person->id : 'child').':'.$child?->id] = [
            'name' => $child ? $child->full_name.($name !== '' ? ' ('.$name.')' : '') : $name, 'why' => $why,
        ];
    }

    protected function close(array $list): int
    {
        $batch = $list['batch'];
        if (! $batch->exists || ! $batch->messages()->exists()) {
            // Nobody to write to: no empty list for the office to open.
            if ($batch->exists) {
                $batch->delete();
            }
            if ($list['left']) {
                Log::info('WhatsApp: nobody on this list may be written to', ['kind' => $batch->kind, 'left_out' => count($list['left'])]);
            }

            return 0;
        }
        $batch->update(['left_out' => $list['left']]);

        return $list['added'];
    }

    /** A list nobody looked at is out of date: its messages are left out, not sent late. */
    protected function dropOld(CarbonInterface $now): void
    {
        foreach (WhatsAppBatch::toCheck()->where('created_at', '<', $now->copy()->subDays(WhatsAppBatch::KEEP_DAYS))->get() as $batch) {
            $batch->messages()->where('status', WhatsAppMessage::CHECK)
                ->update(['status' => WhatsAppMessage::SKIPPED, 'error' => __('Nobody checked the list in time.')]);
            $batch->update(['status' => WhatsAppBatch::DROPPED, 'decided_at' => $now]);
        }
    }
}
