<?php

namespace App\Services;

use App\Models\AcademicSession;
use App\Models\AuditLog;
use App\Models\Form;
use App\Models\Mark;
use App\Models\Term;
use App\Support\ChangedCoefficients;
use App\Support\ResultsOutOfDate;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Give other classes the subjects or the sequences of one class (round 4,
 * section 5, 6): a school with sixteen classes filled in sixteen screens.
 *
 * A class that already has its own is left alone unless the school says to
 * replace it, and one that cannot take the copy says why.
 */
class CopyClassSetup
{
    /**
     * The classes that may be given the set-up of this one: same school, and
     * not the nursery for sequences (it is rated by competence).
     *
     * @return Collection<int, array{id: int, name: string, level: string, same: bool, has: int}>
     */
    public static function targets(Form $from, string $what): Collection
    {
        $table = $what === 'sequences' ? 'form_sequence' : 'form_subject';
        $has = DB::table($table)->selectRaw('form_id, COUNT(DISTINCT '.($what === 'sequences' ? 'sequence_id' : 'subject_id').') as n')->groupBy('form_id')->pluck('n', 'form_id');

        return Form::where('school_level', $from->school_level)->whereKeyNot($from->id)
            ->when($what === 'sequences', fn ($q) => $q->where('level', '!=', 'nursery'))
            ->ordered()->get()
            ->map(fn (Form $form) => [
                'id' => $form->id, 'name' => $form->name, 'level' => Form::levelLabel($form->level),
                'same' => $form->level === $from->level && $form->education_system === $from->education_system,
                'has' => (int) ($has[$form->id] ?? 0),
            ])->sortByDesc('same')->values();
    }

    /**
     * @param  list<int>  $to
     * @return array{done: list<string>, left: array<string, string>} classes given it, and the others with the reason
     */
    public static function subjects(Form $from, array $to, bool $replace): array
    {
        $rows = DB::table('form_subject')->where('form_id', $from->id)->get(['subject_id', 'stream_id', 'coefficient', 'type']);
        $own = $rows->pluck('stream_id')->unique();

        return self::each($from, $to, 'subjects', function (Form $form) use ($from, $rows, $own, $replace) {
            if (! $replace && DB::table('form_subject')->where('form_id', $form->id)->exists()) {
                return __('it has its own already');
            }
            $streams = $form->streams()->where('streams.is_active', true)->pluck('streams.id');
            $copy = match (true) {
                // A class without streams gives the same list to each stream of the other.
                $own->all() === [null] => ($streams->isEmpty() ? collect([null]) : $streams)
                    ->flatMap(fn ($stream) => $rows->map(fn ($r) => ['stream_id' => $stream] + (array) $r)),
                $streams->isEmpty() => collect(),
                default => $rows->whereIn('stream_id', $streams)->map(fn ($r) => (array) $r),
            };
            if ($copy->isEmpty()) {
                return $streams->isEmpty() ? __('it has no streams, and :from has', ['from' => $from->name]) : __('it has none of the streams of :from', ['from' => $from->name]);
            }
            DB::table('form_subject')->where('form_id', $form->id)->delete();
            DB::table('form_subject')->insert($copy->map(fn ($r) => ['form_id' => $form->id] + $r)->values()->all());

            return null;
        });
    }

    /**
     * @param  list<int>  $to
     * @return array{done: list<string>, left: array<string, string>}
     */
    public static function sequences(Form $from, array $to, bool $replace): array
    {
        $rows = DB::table('form_sequence')->where('form_id', $from->id)->distinct()->get(['term_id', 'sequence_id']);
        $year = (int) AcademicSession::current()?->id;

        return self::each($from, $to, 'sequences', function (Form $form) use ($from, $rows, $replace, $year) {
            $before = DB::table('form_sequence')->where('form_id', $form->id)->distinct()->get(['term_id', 'sequence_id']);
            if (! $replace && $before->isNotEmpty()) {
                return __('it has its own already');
            }
            $write = fn ($set) => $set->map(fn ($r) => $r->term_id.'-'.$r->sequence_id);
            $terms = $write($before)->diff($write($rows))->merge($write($rows)->diff($write($before)))->map(fn ($r) => (int) explode('-', $r)[0])->unique()->values();
            if ($terms->isEmpty()) {
                return null;
            }
            if (ChangedCoefficients::published($form, $year, $terms->all())) {
                return __('its report cards are with the parents');
            }
            // Marks already in stop counting or count elsewhere: that is
            // decided on the class's own screen, which says which marks.
            if ($year && Mark::whereIn('sequence_id', $before->pluck('sequence_id'))->where(fn ($q) => $q->whereNotNull('score')->orWhere('is_absent', true))
                ->whereHas('enrollment', fn ($q) => $q->where('academic_session_id', $year)->whereHas('classSection', fn ($c) => $c->where('form_id', $form->id)))->exists()) {
                return __('it has marks in its sequences. Change them on its own page');
            }
            DB::table('form_sequence')->where('form_id', $form->id)->delete();
            DB::table('form_sequence')->insert($rows->map(fn ($r) => ['form_id' => $form->id, 'stream_id' => null, 'term_id' => $r->term_id, 'sequence_id' => $r->sequence_id, 'created_at' => now(), 'updated_at' => now()])->all());
            ResultsOutOfDate::forForm($form->id, $terms->all(), __('Sequences of :term changed for :form', [
                'term' => Term::whereIn('id', $terms)->orderBy('term_number')->get()->pluck('name')->implode(', '), 'form' => $form->name,
            ]));

            return null;
        });
    }

    /** @param  callable(Form): ?string  $copy  the reason it was not done, or null */
    private static function each(Form $from, array $to, string $what, callable $copy): array
    {
        $allowed = self::targets($from, $what)->pluck('id');
        $done = $left = [];
        foreach (Form::whereIn('id', $to)->whereIn('id', $allowed)->ordered()->get() as $form) {
            $why = DB::transaction(fn () => $copy($form));
            $why === null ? $done[] = $form->name : $left[$form->name] = $why;
        }
        if ($done) {
            AuditLog::log('updated', 'class-'.$what, $from->id, null, ['copied_from' => $from->name, 'to' => $done]);
        }

        return ['done' => $done, 'left' => $left];
    }

    /** What happened, in one message for each colour. */
    public static function flash(array $result): array
    {
        return array_filter([
            'success' => $result['done'] ? __('Copied to :classes.', ['classes' => implode(', ', $result['done'])]) : null,
            'error' => $result['left'] ? __('Not copied: :classes.', ['classes' => collect($result['left'])->map(fn ($why, $name) => $name.' ('.$why.')')->implode('; ')]) : null,
        ]);
    }
}
