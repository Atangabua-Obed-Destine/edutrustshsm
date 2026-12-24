<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Models\AcademicSession;
use App\Models\Form;
use App\Models\Mark;
use App\Models\Sequence;
use App\Models\Term;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;

class SequenceEnrollmentController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'sequence-enrollment';

    /** @return array<int, Middleware> */
    protected static function extraMiddleware(): array
    {
        return [
            static::can('sequence-enrollment.view', ['index', 'configure']),
            static::can('sequence-enrollment.enroll', ['save']),
        ];
    }

    public function index()
    {
        $forms = Form::withCount('streams')
            ->forCurrentLevel()
            ->ordered()
            ->get();

        // Count total sequence assignments per form
        $enrollmentCounts = DB::table('form_sequence')
            ->selectRaw('form_id, COUNT(*) as total')
            ->groupBy('form_id')
            ->pluck('total', 'form_id');

        // Count distinct terms configured per form
        $termCounts = DB::table('form_sequence')
            ->selectRaw('form_id, COUNT(DISTINCT term_id) as total')
            ->groupBy('form_id')
            ->pluck('total', 'form_id');

        $totalTerms = Term::count();
        $totalSequences = Sequence::count();

        return view('admin.sequence-enrollments.index', compact(
            'forms', 'enrollmentCounts', 'termCounts', 'totalTerms', 'totalSequences'
        ));
    }

    public function configure(Form $form)
    {
        $streams = $form->streams()
            ->where('streams.is_active', true)
            ->orderBy('streams.name')
            ->get();

        $terms = Term::orderBy('term_number')->get();
        $sequences = Sequence::orderBy('sequence_number')->get();

        // Existing enrollments for this form
        $enrollments = DB::table('form_sequence')
            ->where('form_id', $form->id)
            ->get();

        $termsJson = $terms->map(fn($t) => [
            'id' => $t->id,
            'name' => $t->name,
            'term_number' => $t->term_number,
            'is_current' => $t->is_current,
        ]);

        $streamsJson = $streams->map(fn($s) => [
            'id' => $s->id,
            'name' => $s->name,
            'code' => $s->code,
            'is_general' => $s->is_general,
        ]);

        $sequencesJson = $sequences->map(fn($s) => [
            'id' => $s->id,
            'name' => $s->name,
            'sequence_number' => $s->sequence_number,
        ]);

        return view('admin.sequence-enrollments.configure', compact(
            'form', 'streams', 'terms', 'sequences',
            'enrollments', 'termsJson', 'streamsJson', 'sequencesJson'
        ));
    }

    public function save(Request $request, Form $form)
    {
        $request->validate([
            'term_id' => ['required', 'integer', 'exists:terms,id'],
            'assignments' => ['present', 'array'],
            'assignments.*.stream_id' => ['nullable', 'integer', 'exists:streams,id'],
            'assignments.*.sequence_id' => ['required', 'integer', 'exists:sequences,id'],
            'confirmed' => ['nullable', 'boolean'],
        ]);

        $termId = $request->input('term_id');
        $assignments = $request->input('assignments', []);

        $before = DB::table('form_sequence')->where('form_id', $form->id)->where('term_id', $termId)
            ->get(['stream_id', 'sequence_id'])->map(fn ($r) => ($r->stream_id ?? '-').':'.$r->sequence_id)->sort()->values()->all();

        // A sequence taken out of a term takes its marks out of every average
        // of that term: 6 and 18 became 18.00 without a word (round 4, A4).
        $gone = collect($before)->map(fn ($k) => (int) \Illuminate\Support\Str::after($k, ':'))->unique()
            ->diff(collect($assignments)->pluck('sequence_id')->map(fn ($id) => (int) $id))->values();
        if ($gone->isNotEmpty() && ($held = $this->marksHeld($form, $gone->all())) !== []) {
            $term = Term::find($termId);
            $list = collect($held)->map(fn ($n, $name) => $name.' ('.trans_choice(':count mark|:count marks', $n, ['count' => $n]).')')->implode(', ');
            if (\App\Support\ChangedCoefficients::published($form, (int) AcademicSession::current()?->id, [(int) $termId])) {
                return response()->json(['success' => false, 'message' => __('Not saved: the report cards of :term are with the parents, and :list count in them. Take the cards back first.', ['term' => $term->name, 'list' => $list])], 422);
            }
            if (! $request->boolean('confirmed')) {
                return response()->json(['success' => false, 'confirm' => true, 'message' => __(':list of this year would no longer count in :term, and every average of :form changes. The marks stay on record. Take them out?', ['list' => $list, 'term' => $term->name, 'form' => $form->name])], 409);
            }
        }

        DB::transaction(function () use ($form, $termId, $assignments) {
            // Delete existing assignments for this form + term
            DB::table('form_sequence')
                ->where('form_id', $form->id)
                ->where('term_id', $termId)
                ->delete();

            $rows = [];
            $now = now();
            foreach ($assignments as $item) {
                $rows[] = [
                    'form_id' => $form->id,
                    'stream_id' => $item['stream_id'] ?? null,
                    'term_id' => $termId,
                    'sequence_id' => $item['sequence_id'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            if (!empty($rows)) {
                DB::table('form_sequence')->insert($rows);
            }
        });

        // The sequences of a term decide every average of it (round 4, A1).
        $after = collect($assignments)->map(fn ($a) => ($a['stream_id'] ?? '-').':'.$a['sequence_id'])->sort()->values()->all();
        if ($before !== $after) {
            \App\Support\ResultsOutOfDate::forForm($form->id, [(int) $termId], __('Sequences of :term changed for :form', [
                'term' => \App\Models\Term::whereKey($termId)->value('name'), 'form' => $form->name,
            ]));
        }

        return response()->json([
            'success' => true,
            'message' => __('Sequence enrollment saved successfully.'),
            'count' => count($assignments),
        ]);
    }

    /**
     * This year's marks of this form in these sequences, by sequence name.
     *
     * @param  list<int>  $sequenceIds
     * @return array<string, int>
     */
    private function marksHeld(Form $form, array $sequenceIds): array
    {
        return Mark::whereIn('sequence_id', $sequenceIds)
            ->where(fn ($q) => $q->whereNotNull('score')->orWhere('is_absent', true))
            ->whereHas('enrollment', fn ($q) => $q->where('academic_session_id', AcademicSession::current()?->id)
                ->whereHas('classSection', fn ($c) => $c->where('form_id', $form->id)))
            ->with('sequence:id,name')->get(['id', 'sequence_id'])
            ->countBy(fn ($m) => $m->sequence?->name ?? '?')->all();
    }
}
