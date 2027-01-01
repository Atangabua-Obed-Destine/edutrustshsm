<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\GceExternalCandidate;
use App\Models\GcePriorResult;
use App\Models\GceRegistrationSession;
use App\Services\GceRegistrationService;
use App\Support\Refusal;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Outside candidates at a school that is an approved GCE centre: their own
 * record, never a pupil's. The same person can come back in a later year; the
 * form offers the record already on file rather than making them twice.
 */
class GceExternalCandidateController extends Controller implements HasMiddleware
{
    public function __construct(private GceRegistrationService $registration) {}

    /** @return array<int, Middleware> */
    public static function middleware(): array
    {
        return [
            new Middleware('permission:gce-external.view|gce-external.enter', only: ['index', 'show']),
            new Middleware('permission:gce-external.enter', only: ['create', 'store', 'edit', 'update', 'destroy', 'addResult', 'removeResult', 'enter']),
        ];
    }

    public function index(Request $request)
    {
        $term = trim((string) $request->input('q'));

        return view('admin.gce.external.index', [
            'people' => GceExternalCandidate::query()
                ->withCount('entries')
                ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w
                    ->where('last_name', 'like', "%{$term}%")->orWhere('first_name', 'like', "%{$term}%")
                    ->orWhere('id_card_number', 'like', "%{$term}%")->orWhere('phone', 'like', "%{$term}%")))
                ->orderBy('last_name')->orderBy('first_name')
                ->paginate(30)->withQueryString(),
            'term' => $term,
        ]);
    }

    public function show(GceExternalCandidate $external)
    {
        $external->load(['priorResults', 'entries.registrationSession', 'entries.subjects']);

        return view('admin.gce.external.show', [
            'person' => $external,
            'boardSubjects' => \App\Models\GceSubject::active()->orderBy('name')->get(['name', 'level']),
            'series' => GceRegistrationSession::where('status', 'open')
                ->whereNotIn('id', $external->entries->pluck('gce_registration_session_id'))
                ->orderByDesc('exam_year')->orderBy('level')->get(),
        ]);
    }

    public function create()
    {
        return view('admin.gce.external.form', ['person' => new GceExternalCandidate]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);

        // The same person on file already: offered, not made twice.
        if (! $request->boolean('confirm_new')
            && ($same = GceExternalCandidate::sameAs($data['id_card_number'] ?? null, $data['last_name'], $data['first_name'], $data['date_of_birth']))) {
            return back()->withInput()->with('same_person', $same->id)->with('warning', __(':name is already on file (born :date). Open that record, or tick "This is a different person" to add a new one.', [
                'name' => $same->full_name, 'date' => format_date($same->date_of_birth),
            ]));
        }

        $person = GceExternalCandidate::create($data + ['created_by' => auth()->id()]);
        $this->keepPhoto($request, $person);

        return redirect()->route('admin.gce.external.show', $person)
            ->with('success', __(':name added. Add earlier results if any, then enter them for a series.', ['name' => $person->full_name]));
    }

    public function edit(GceExternalCandidate $external)
    {
        return view('admin.gce.external.form', ['person' => $external]);
    }

    public function update(Request $request, GceExternalCandidate $external)
    {
        $data = $this->validated($request, $external);
        if ($data['id_card_number'] ?? null) {
            $same = GceExternalCandidate::sameAs($data['id_card_number'], null, null, null, $external->id);
            if ($same) {
                return back()->withInput()->with('error', __('That ID card number belongs to :name.', ['name' => $same->full_name]));
            }
        }
        $external->update($data);
        $this->keepPhoto($request, $external);

        return redirect()->route('admin.gce.external.show', $external)->with('success', __('Saved.'));
    }

    public function destroy(GceExternalCandidate $external)
    {
        // An entry, its receipts and its certificate name this person.
        if ($external->entries()->exists()) {
            return back()->with('error', __(':name has GCE entries, so the record is kept. Withdraw an entry instead.', ['name' => $external->full_name]));
        }
        $external->delete();
        if ($external->photo) {
            Storage::disk('local')->delete($external->photo);
        }

        return redirect()->route('admin.gce.external.index')->with('success', __('Removed.'));
    }

    public function addResult(Request $request, GceExternalCandidate $external)
    {
        $data = $request->validate([
            'exam_year' => ['required', 'integer', 'min:1970', 'max:'.now()->year],
            'level' => ['required', Rule::in(['o_level', 'a_level'])],
            'subject' => ['required', 'string', 'max:150'],
            'grade' => ['required', 'string', 'max:5'],
        ]);
        $external->priorResults()->create(['grade' => strtoupper(trim($data['grade'])), 'subject' => trim($data['subject'])] + $data);

        return back()->with('success', __('Result added.'));
    }

    public function removeResult(GceExternalCandidate $external, GcePriorResult $result)
    {
        abort_unless((int) $result->gce_external_candidate_id === (int) $external->id, 404);
        $result->delete();

        return back()->with('success', __('Removed.'));
    }

    /** Enter the person for a series: subjects checked by the same rules as the school's own pupils. */
    public function enter(Request $request, GceRegistrationSession $session)
    {
        $data = $request->validate([
            'gce_external_candidate_id' => ['required', 'integer', Rule::exists('gce_external_candidates', 'id')],
            'gce_subject_ids' => ['required', 'array', 'min:1'],
            'gce_subject_ids.*' => ['required', 'exists:gce_subjects,id'],
            'override_reason' => ['nullable', 'string', 'max:1000'],
            'o_level_equivalent' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $candidate = $this->registration->register(
                $session, GceExternalCandidate::findOrFail($data['gce_external_candidate_id']), $data['gce_subject_ids'], null, $data
            );
        } catch (RuntimeException $e) {
            return back()->withInput()->with('error', Refusal::says($e));
        }

        return redirect()->route('admin.gce.candidates.edit', $candidate)
            ->with('success', __('Entered :name as candidate :number.', ['name' => $candidate->person_name, 'number' => $candidate->candidate_number]));
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?GceExternalCandidate $person = null): array
    {
        $data = $request->validate([
            'last_name' => ['required', 'string', 'max:100'],
            'first_name' => ['required', 'string', 'max:100'],
            'other_names' => ['nullable', 'string', 'max:100'],
            'gender' => ['required', Rule::in(['male', 'female'])],
            'date_of_birth' => ['required', 'date', 'before:today'],
            'place_of_birth' => ['nullable', 'string', 'max:120'],
            'id_card_number' => ['nullable', 'string', 'max:40'],
            'phone' => ['nullable', 'string', 'max:30'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'documents' => ['nullable', 'array'],
            'documents.*' => [Rule::in(array_keys(GceExternalCandidate::DOCUMENTS))],
            'photo_file' => ['nullable', 'image', 'max:2048'],
        ]);
        unset($data['photo_file']);
        $data['id_card_number'] = GceExternalCandidate::cleanIdCard($data['id_card_number'] ?? null);
        $data['documents'] = array_fill_keys($data['documents'] ?? [], true);

        return $data;
    }

    private function keepPhoto(Request $request, GceExternalCandidate $person): void
    {
        if (! $request->hasFile('photo_file')) {
            return;
        }
        $old = $person->photo;
        $person->update(['photo' => $request->file('photo_file')->store('gce-external', 'local')]);
        if ($old) {
            Storage::disk('local')->delete($old);
        }
    }
}
