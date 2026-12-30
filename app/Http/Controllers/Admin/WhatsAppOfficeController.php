<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Http\Controllers\Controller;
use App\Models\AcademicSession;
use App\Models\Applicant;
use App\Models\ClassSection;
use App\Models\Guardian;
use App\Models\Student;
use App\Models\User;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppBatch;
use App\Models\WhatsAppConsent;
use App\Models\WhatsAppMessage;
use App\Services\WhatsApp\Family;
use App\Services\WhatsApp\Meta;
use App\Services\WhatsApp\Outbox;
use App\Services\WhatsApp\Texts;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The office's side of WhatsApp: the lists to check before they go, what
 * became of every message, what people wrote back, and which parents agreed.
 * The connection and the choices are WhatsAppSettingsController.
 */
class WhatsAppOfficeController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'whatsapp';

    protected static function extraMiddleware(): array
    {
        return [
            static::can('whatsapp.view', ['index', 'batch', 'families']),
            static::can('whatsapp.send', ['letGo', 'drop', 'reply', 'seen', 'record']),
        ];
    }

    public function index(Request $request, Outbox $outbox)
    {
        $account = WhatsAppAccount::current();
        $show = in_array($request->query('show'), ['waiting', 'gone', 'problems', 'hand'], true) ? $request->query('show') : null;
        $word = trim((string) $request->query('q'));

        $messages = WhatsAppMessage::with(['student', 'creator'])->where('direction', 'out')
            ->where('status', '!=', WhatsAppMessage::CHECK)
            ->when($show, fn ($q) => $q->whereIn('status', [
                'waiting' => [WhatsAppMessage::WAITING, WhatsAppMessage::SENDING],
                'gone' => [WhatsAppMessage::SENT, WhatsAppMessage::DELIVERED, WhatsAppMessage::READ],
                'problems' => [WhatsAppMessage::FAILED, WhatsAppMessage::UNSURE, WhatsAppMessage::SKIPPED],
                'hand' => [WhatsAppMessage::OPENED],
            ][$show]))
            ->when($word !== '', fn ($q) => $q->where(fn ($w) => $this->about($w, $word)))
            ->orderByDesc('id')->paginate(30)->withQueryString();
        $replies = WhatsAppMessage::where('direction', 'in')->where('kind', 'reply')->whereNull('seen_at')->orderByDesc('id')->limit(50)->get();
        WhatsAppMessage::withPeople($messages->getCollection()->concat($replies));

        return view('admin.whatsapp.index', [
            'account' => $account,
            'messages' => $messages,
            'show' => $show,
            'word' => $word,
            'lists' => WhatsAppBatch::toCheck()->withCount('messages')->orderBy('id')->get(),
            'replies' => $replies,
            'waiting' => WhatsAppMessage::where('status', WhatsAppMessage::WAITING)->count(),
            'today' => count($outbox->reachedToday()),
            'closed' => $account->ready() ? Outbox::closedNow($account, now()) : null,
            'families' => $this->answers(),
        ]);
    }

    /** Messages to or about somebody of this name, or to this number. */
    private function about(Builder $q, string $word): void
    {
        $like = '%'.addcslashes($word, '%_\\').'%';
        $digits = preg_replace('/\D+/', '', $word);
        $q->whereIn('student_id', $this->named(Student::query(), $like)->select('id'));
        foreach ([WhatsAppConsent::GUARDIAN => $this->parentNamed(Guardian::query(), $like), WhatsAppConsent::APPLICANT => $this->named(Applicant::query(), $like),
            WhatsAppConsent::STAFF => $this->named(User::query(), $like)] as $type => $people) {
            $q->orWhere(fn ($w) => $w->where('person_type', $type)->whereIn('person_id', $people->select('id')));
        }
        if (strlen($digits) >= 6) {
            $q->orWhere('number', 'like', '%'.ltrim($digits, '0').'%');
        }
    }

    private function named(Builder $q, string $like): Builder
    {
        $full = DB::getDriverName() === 'sqlite' ? "first_name || ' ' || last_name" : "CONCAT(first_name, ' ', last_name)";
        $back = DB::getDriverName() === 'sqlite' ? "last_name || ' ' || first_name" : "CONCAT(last_name, ' ', first_name)";

        return $q->where(fn ($w) => $w->whereRaw("{$full} like ?", [$like])->orWhereRaw("{$back} like ?", [$like]));
    }

    private function parentNamed(Builder $q, string $like): Builder
    {
        return $q->where(fn ($w) => collect(['guardian_name', 'father_name', 'mother_name', 'emergency_contact_name'])
            ->each(fn ($box) => $w->orWhere($box, 'like', $like)));
    }

    /* ------------------------------------------------- the lists to check */

    /** One list, message by message, before it goes. */
    public function batch(WhatsAppBatch $list)
    {
        $messages = $list->messages()->with('student')->orderBy('id')->get();
        WhatsAppMessage::withPeople($messages);

        return view('admin.whatsapp.batch', ['batch' => $list->load('decider'), 'account' => WhatsAppAccount::current(), 'messages' => $messages]);
    }

    public function letGo(Request $request, WhatsAppBatch $list)
    {
        $in = $request->validate(['messages' => ['required', 'array', 'min:1'], 'messages.*' => ['integer']],
            ['messages.required' => __('Tick at least one person, or drop the whole list.')]);
        $by = $request->user()->id;

        $n = DB::transaction(function () use ($list, $in, $by) {
            // Two people pressing at once: the second finds it done.
            if (! $this->decide($list, WhatsAppBatch::SENT, $by)) {
                return null;
            }
            $n = $list->messages()->where('status', WhatsAppMessage::CHECK)->whereIn('id', $in['messages'])
                ->update(['status' => WhatsAppMessage::WAITING, 'created_by' => $by]);
            $list->messages()->where('status', WhatsAppMessage::CHECK)->update(['status' => WhatsAppMessage::SKIPPED, 'error' => __('Unticked by the office.')]);

            return $n;
        });
        if ($n === null) {
            return redirect()->route('admin.whatsapp.index')->with('error', __('Somebody has already decided about this list.'));
        }
        $account = WhatsAppAccount::current();
        $why = $account->ready() ? Outbox::closedNow($account, now()) : ($account->trouble() ?? __('WhatsApp is switched off.'));

        return redirect()->route('admin.whatsapp.index')->with('success',
            trans_choice('{1} 1 message is on its way.|[2,*] :count messages are on their way, one after the other.', $n, ['count' => $n]).($why ? ' '.$why : ''));
    }

    public function drop(Request $request, WhatsAppBatch $list)
    {
        $done = DB::transaction(function () use ($list, $request) {
            $mine = $this->decide($list, WhatsAppBatch::DROPPED, $request->user()->id);
            if ($mine) {
                $list->messages()->where('status', WhatsAppMessage::CHECK)->update(['status' => WhatsAppMessage::SKIPPED, 'error' => __('The office dropped the list.')]);
            }

            return $mine;
        });

        return redirect()->route('admin.whatsapp.index')
            ->with($done ? 'success' : 'error', $done ? __('Nobody on this list will be written to.') : __('Somebody has already decided about this list.'));
    }

    private function decide(WhatsAppBatch $list, string $what, int $by): bool
    {
        return WhatsAppBatch::whereKey($list->id)->where('status', WhatsAppBatch::CHECK)
            ->update(['status' => $what, 'decided_by' => $by, 'decided_at' => now()]) === 1;
    }

    /* -------------------------------------------------- what people wrote */

    /** An answer in the office's own words, from the school's number; WhatsApp allows it for a day. */
    public function reply(Request $request, WhatsAppMessage $message)
    {
        abort_unless($message->direction === 'in', 404);
        $text = trim($request->validate(['text' => ['required', 'string', 'max:1000']])['text']);
        $back = redirect()->to(route('admin.whatsapp.index').'#replies');
        $account = WhatsAppAccount::current();
        if (! $account->ready()) {
            return $back->withInput()->with('error', $account->trouble() ?? __('WhatsApp is switched off.'));
        }
        if (! $message->sent_at || $message->sent_at->lte(now()->subDay())) {
            return $back->withInput()->with('error', __('More than a day has passed since they wrote, so WhatsApp does not allow an answer any more.'));
        }
        // Two people answering at once, or one pressing twice: one answer goes.
        if (! WhatsAppMessage::whereKey($message->id)->whereNull('seen_at')->update(['seen_at' => now()])) {
            return $back->with('error', __('Somebody has already dealt with this message.'));
        }

        $answer = WhatsAppAccount::practice()
            ? ['ok' => true, 'json' => [], 'code' => null, 'words' => __('Practice system: nothing was really sent.'), 'what' => null]
            : (new Meta($account))->sendText($message->number, $text);
        WhatsAppMessage::create([
            'direction' => 'out', 'kind' => 'text', 'subject_id' => $message->id, 'person_type' => $message->person_type, 'person_id' => $message->person_id,
            'student_id' => $message->student_id, 'number' => $message->number, 'body' => $text, 'created_by' => $request->user()->id,
        ] + self::became($answer));
        if ($answer['ok']) {
            return $back->with('success', __('Your answer was sent.'));
        }
        if ($answer['what'] !== 'unsure') {
            WhatsAppMessage::whereKey($message->id)->update(['seen_at' => null]);
        }

        return $back->withInput()->with('error', $answer['words']);
    }

    /** What to write down of Meta's answer to one message sent by a person. */
    public static function became(array $answer): array
    {
        return [
            'status' => $answer['ok'] ? WhatsAppMessage::SENT : ($answer['what'] === 'unsure' ? WhatsAppMessage::UNSURE : WhatsAppMessage::FAILED),
            'sent_at' => $answer['ok'] ? now() : null, 'wamid' => $answer['json']['messages'][0]['id'] ?? null,
            'error_code' => $answer['code'], 'error' => $answer['words'],
        ];
    }

    /** A reply was read and dealt with. */
    public function seen(WhatsAppMessage $message)
    {
        abort_unless($message->direction === 'in', 404);
        $message->update(['seen_at' => now()]);

        return redirect()->to(route('admin.whatsapp.index').'#replies');
    }

    /* ---------------------------------------------------- who agreed */

    /** Parents with a child in the school, and what each answered. */
    public function families(Request $request)
    {
        $show = in_array($request->query('show'), ['yes', 'no', 'all'], true) ? $request->query('show') : 'open';
        $word = trim((string) $request->query('q'));
        $class = (int) $request->query('class');
        $like = '%'.addcslashes($word, '%_\\').'%';

        $parents = $this->here()
            ->when($show !== 'all', fn ($q) => $show === 'open' ? $q->whereNotIn('id', $this->answered()) : $q->whereIn('id', $this->answered()->where('agreed', $show === 'yes')))
            ->when($word !== '', fn ($q) => $q->where(fn ($w) => $this->parentNamed($w, $like)->orWhereHas('students', fn ($s) => $this->named($s, $like))))
            ->when($class, fn ($q) => $q->whereHas('students.enrollments', fn ($e) => $e->where('class_section_id', $class)->where('academic_session_id', AcademicSession::current()?->id)))
            ->with(['students' => fn ($q) => $q->whereIn('students.status', Family::HERE)->orderBy('first_name')])
            ->orderByRaw("COALESCE(NULLIF(guardian_name, ''), NULLIF(father_name, ''), NULLIF(mother_name, ''), NULLIF(emergency_contact_name, ''))")
            ->orderBy('id')->paginate(40)->withQueryString();
        $answers = WhatsAppConsent::with('recorder')->where('person_type', WhatsAppConsent::GUARDIAN)->whereIn('person_id', $parents->pluck('id'))->get()->keyBy('person_id');

        return view('admin.whatsapp.families', [
            'parents' => $parents, 'answers' => $answers, 'show' => $show, 'word' => $word, 'class' => $class, 'counts' => $this->answers(),
            'classes' => ClassSection::whereIn('id', DB::table('student_enrollments')->where('academic_session_id', AcademicSession::current()?->id)->select('class_section_id'))->orderBy('name')->get(['id', 'name']),
        ]);
    }

    /** What parents said at the desk or on paper. */
    public function record(Request $request)
    {
        $in = $request->validate([
            'people' => ['required', 'array', 'min:1', 'max:200'], 'people.*' => ['integer'],
            'numbers' => ['nullable', 'array'], 'numbers.*' => ['nullable', 'string', 'max:20'],
            'languages' => ['nullable', 'array'], 'languages.*' => ['nullable', 'in:en,fr'],
            'answer' => ['required', 'in:yes,no'],
            'heard' => ['required_if:answer,yes', 'nullable', 'accepted'],
        ], [
            'people.required' => __('Tick the parents who answered.'),
            'heard.required_if' => __('Only write down what the parent said: tick that you have their answer.'),
        ]);
        $yes = $in['answer'] === 'yes';
        $done = 0;
        $without = [];
        foreach (Guardian::whereIn('id', $in['people'])->get() as $parent) {
            $theirs = WhatsAppConsent::numbers($parent);
            $chosen = (string) ($in['numbers'][$parent->id] ?? '');
            // Only a number on their record, or the one they gave themselves.
            $number = $chosen !== '' && (isset($theirs[$chosen]) || $chosen === WhatsAppConsent::of($parent)?->number) ? $chosen : (string) array_key_first($theirs);
            if ($yes && $number === '') {
                $without[] = WhatsAppConsent::name($parent);

                continue;
            }
            WhatsAppConsent::answer($parent, $yes, 'office', $yes ? $number : null, $in['languages'][$parent->id] ?? null, $request->user()->id);
            $done++;
        }

        return back()
            ->with($done ? 'success' : 'info', trans_choice('{0} No answer was written down.|{1} 1 answer was written down.|[2,*] :count answers were written down.', $done, ['count' => $done]))
            ->with($without ? 'error' : '_none', __('No mobile number that WhatsApp can use: :names. Correct the number on the parent\'s page first.', ['names' => implode(', ', $without)]));
    }

    /** Parents entitled to see a child who is in the school. */
    private function here(): Builder
    {
        return Guardian::where(fn ($q) => $q
            ->whereHas('students', fn ($s) => $s->whereIn('students.status', Family::HERE)->where('guardian_student.can_access_portal', true))
            // Records from before parents were linked have only the main contact.
            ->orWhereIn('id', Student::whereIn('status', Family::HERE)->whereDoesntHave('guardians')->whereNotNull('guardian_id')->select('guardian_id')));
    }

    private function answered(): Builder
    {
        return WhatsAppConsent::where('person_type', WhatsAppConsent::GUARDIAN)->select('person_id');
    }

    /** @return array{all: int, yes: int, no: int, open: int} */
    private function answers(): array
    {
        $all = $this->here()->count();
        $yes = $this->here()->whereIn('id', $this->answered()->where('agreed', true))->count();
        $no = $this->here()->whereIn('id', $this->answered()->where('agreed', false))->count();

        return ['all' => $all, 'yes' => $yes, 'no' => $no, 'open' => $all - $yes - $no];
    }
}
