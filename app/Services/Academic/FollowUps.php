<?php

namespace App\Services\Academic;

use App\Models\AuditLog;
use App\Models\MarksSubmission;
use App\Models\PerformanceFollowUp;
use App\Models\User;
use App\Services\MarksWorkflowService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * What the school decides to do about a finding: who does it, by when, and
 * what came of it.
 *
 * "Send the marks back" is not a second workflow: the sheet goes through the
 * marks workflow's own return, with the note as the reason, so the teacher
 * sees it where returned sheets are always seen.
 */
class FollowUps
{
    public const RIGHT = 'academic-analytics.follow-up';

    public function __construct(private MarksWorkflowService $workflow) {}

    public static function may(?User $user): bool
    {
        return (bool) $user?->hasPermission(self::RIGHT);
    }

    /** The one it is given to, who started it, or anyone who may start them, closes it. */
    public static function mayClose(PerformanceFollowUp $f, ?User $user): bool
    {
        return $user && ((int) $f->assigned_to === (int) $user->id || (int) $f->created_by === (int) $user->id || self::may($user));
    }

    /**
     * Record one, about what this person sees on the page.
     *
     * @param  array{about: string, kind: ?string, student_id: ?int, class_section_id: ?int, subject_id: ?int, sequence_id: ?int}  $target
     * @param  array{action: string, reason: ?string, note: ?string, assigned_to: ?int, due_on: ?string}  $what
     *
     * @throws RuntimeException when it is not something on the page, or the sheet cannot go back
     */
    public function start(Performance $of, array $target, array $what, User $by): PerformanceFollowUp
    {
        $section = $target['class_section_id'] ?? null;
        if ($section && ! $of->allSections()->contains('id', (int) $section)) {
            throw new RuntimeException(__('That class is not one you can see here.'));
        }
        if (($target['about'] ?? null) === 'student' && ! $of->enrollments()->contains(fn ($e) => (int) $e->student_id === (int) ($target['student_id'] ?? 0))) {
            throw new RuntimeException(__('That student is not in the classes shown.'));
        }
        if ($what['action'] === 'send_back' && ($target['about'] ?? null) !== 'sheet') {
            throw new RuntimeException(__('Only a sheet of marks can be sent back to its teacher.'));
        }

        $sequenceId = $target['sequence_id'] ?? $of->sequence?->id;
        $open = PerformanceFollowUp::query()->where('status', PerformanceFollowUp::OPEN)->where('academic_session_id', $of->session?->id)
            ->where('term_id', $of->term->id)->where('about', $target['about'])->where('action', $what['action'])
            ->where('student_id', $target['student_id'] ?? null)->where('class_section_id', $section)
            ->where('subject_id', $target['subject_id'] ?? null)->where('sequence_id', $sequenceId)->first();
        if ($open) {
            throw new RuntimeException(__('The same follow-up is already open.'));
        }

        return DB::transaction(function () use ($of, $target, $what, $by, $section, $sequenceId) {
            $sheet = null;
            if ($what['action'] === 'send_back') {
                $sheet = $this->sendBack($of, $target, (string) ($what['note'] ?: $what['reason']), $by);
            }
            $followUp = PerformanceFollowUp::create([
                'academic_session_id' => $of->session?->id, 'term_id' => $of->term->id,
                'sequence_id' => $sequenceId,
                'about' => $target['about'], 'kind' => $target['kind'] ?? null,
                'student_id' => $target['student_id'] ?? null, 'class_section_id' => $section, 'subject_id' => $target['subject_id'] ?? null,
                'marks_submission_id' => $sheet?->id,
                'action' => $what['action'], 'reason' => $what['reason'] ?? null, 'note' => $what['note'] ?? null,
                'assigned_to' => $what['assigned_to'] ?? null ?: $by->id, 'due_on' => $what['due_on'] ?? null,
                'status' => PerformanceFollowUp::OPEN, 'created_by' => $by->id,
            ]);
            AuditLog::log('follow_up_started', PerformanceFollowUp::class, $followUp->id, null, $followUp->only(['about', 'kind', 'action', 'student_id', 'class_section_id', 'subject_id', 'sequence_id', 'assigned_to', 'due_on', 'reason']));

            return $followUp;
        });
    }

    /** The sheet goes back to its teacher through the marks workflow. */
    private function sendBack(Performance $of, array $target, string $note, User $by): MarksSubmission
    {
        if (! $by->hasPermission('marks-entry.edit')) {
            throw new RuntimeException(__('Sending marks back needs the right to approve marks.'));
        }
        $sheet = MarksSubmission::query()->forSession($of->session?->id)->where('class_section_id', $target['class_section_id'])
            ->where('subject_id', $target['subject_id'])->where('sequence_id', $target['sequence_id'])->first();
        if (! $sheet) {
            throw new RuntimeException(__('This sheet has not been sent yet: there is nothing to send back.'));
        }
        if ($sheet->status === 'published') {
            throw new RuntimeException(__('These marks are published. Unpublish them first, or correct the mark under Results Control.'));
        }
        if (! $this->workflow->can($sheet, 'returned')) {
            throw new RuntimeException(__('This sheet is still with its teacher: there is nothing to send back.'));
        }
        $this->workflow->apply($sheet, 'returned', $note ?: __('Sent back from the Performance page.'));

        return $sheet;
    }

    public function close(PerformanceFollowUp $f, bool $done, string $outcome, User $by): void
    {
        $old = $f->only(['status', 'outcome']);
        $f->update(['status' => $done ? PerformanceFollowUp::DONE : PerformanceFollowUp::DROPPED, 'outcome' => $outcome, 'closed_by' => $by->id, 'closed_at' => now()]);
        AuditLog::log('follow_up_closed', PerformanceFollowUp::class, $f->id, $old, $f->only(['status', 'outcome']));
    }

    /** This term's follow-ups in the classes on the page, open ones first. */
    public static function of(Performance $of, string $show = 'open'): Collection
    {
        return PerformanceFollowUp::query()->with(['student', 'classSection', 'subject', 'sequence', 'assignee', 'creator'])
            ->where('academic_session_id', $of->session?->id)->where('term_id', $of->term->id)
            ->where(fn ($q) => $q->whereIn('class_section_id', $of->allSections()->pluck('id')->all() ?: [0])->orWhereNull('class_section_id'))
            ->when($show === 'open', fn ($q) => $q->where('status', PerformanceFollowUp::OPEN))
            ->when($show === 'closed', fn ($q) => $q->where('status', '!=', PerformanceFollowUp::OPEN))
            ->orderByRaw("CASE WHEN status = 'open' THEN 0 ELSE 1 END")->orderBy('due_on')->latest('id')->get();
    }

    /** Open ones by what they are about, to mark the findings already in hand. */
    public static function openKeys(Collection $followUps): array
    {
        return $followUps->where('status', PerformanceFollowUp::OPEN)
            ->mapWithKeys(fn ($f) => [self::key((array) $f->only(['about', 'student_id', 'class_section_id', 'subject_id', 'sequence_id'])) => true])->all();
    }

    public static function key(array $target): string
    {
        return implode(':', [$target['about'] ?? '', $target['student_id'] ?? '', $target['class_section_id'] ?? '', $target['subject_id'] ?? '', ($target['about'] ?? '') === 'sheet' ? ($target['sequence_id'] ?? '') : '']);
    }
}
