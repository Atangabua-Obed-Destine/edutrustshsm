<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Term;
use App\Services\Academic\TermChange;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

/**
 * The change of term and of school year, as one checklist: what is still to
 * do before, the change itself, and what follows it. Only someone who may
 * change the term or the year sees it.
 */
class TermChangeController extends Controller implements HasMiddleware
{
    /** @return array<int, Middleware> */
    public static function middleware(): array
    {
        return [
            new Middleware('permission:term.edit|academic-session.edit', only: ['index']),
            new Middleware('permission:term.edit', only: ['switchTerm']),
            new Middleware('permission:group-enrol.enrol', only: ['moveStudents']),
        ];
    }

    public function index(TermChange $change)
    {
        $user = auth()->user();
        $canTerm = $user->can('term.edit');
        $canYear = $user->can('academic-session.edit');
        $stale = $change->termsFromAnotherYear();
        $showYear = $canYear && $change->isLastTerm() && ! $stale;

        return view('admin.term-change.index', [
            'change' => $change,
            'year' => $change->year(),
            'term' => $change->term(),
            'next' => $change->nextTerm(),
            'nextYear' => $change->nextYear(),
            'reminder' => $change->reminder(),
            'canTerm' => $canTerm,
            'canYear' => $canYear,
            'canMove' => $user->can('group-enrol.enrol'),
            'showYear' => $showYear,
            'stale' => $stale,
            'termChecks' => $canTerm && ! $stale && $change->nextTerm() ? $change->termChecks() : [],
            'yearChecks' => $showYear ? $change->yearChecks() : [],
            'toMove' => $change->studentsToMove(),
        ]);
    }

    /** Makes the next term current: what is still open was shown and confirmed first. */
    public function switchTerm(Request $request, TermChange $change)
    {
        $next = $change->nextTerm();
        $target = Term::findOrFail($request->integer('term_id'));
        abort_unless($next && $next->is($target), 422, __('Only the term after the current one can be made current here.'));

        Term::whereKeyNot($target->id)->update(['is_current' => false]);
        $target->update(['is_current' => true]);

        return redirect()->route('admin.term-change.index')
            ->with('success', __(':name is now the current term. Now move every class into it.', ['name' => $target->name]));
    }

    /** Every class still on an earlier term, moved into the current one. */
    public function moveStudents(TermChange $change)
    {
        abort_unless($change->year() && $change->term(), 422, __('No current term is set.'));

        try {
            ['created' => $created, 'notMoved' => $notMoved] = $change->moveEveryClass();
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Moving every class into the term failed', ['error' => $e->getMessage()]);

            return back()->with('error', __('Moving the classes failed, and nothing was changed. The details are in the log.'));
        }

        $response = redirect()->route('admin.term-change.index');
        if ($created > 0) {
            $response->with('success', trans_choice('{1} :count student moved into :term.|[2,*] :count students moved into :term.', $created, ['count' => $created, 'term' => $change->term()->name]));
        }
        if ($notMoved !== []) {
            $response->with('warning', trans_choice(':count pupil was not moved and keeps their class: :names.|:count pupils were not moved and keep their class: :names.', count($notMoved), [
                'count' => count($notMoved), 'names' => implode('; ', $notMoved),
            ]));
        }

        return $response;
    }
}
