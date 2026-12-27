<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppConsent;
use App\Models\WhatsAppMessage;
use App\Services\WhatsApp\MessageWriter;
use App\Services\WhatsApp\Texts;
use App\Support\ScreenAccess;
use Illuminate\Http\Request;

/**
 * "Send on WhatsApp": the message about to be read by a family, and the note
 * that it was opened. The sending itself is done by the member of staff, in
 * their own WhatsApp. Who may is asked here, by the kind of message.
 */
class WhatsAppSendController extends Controller
{
    public function __construct(protected MessageWriter $writer)
    {
    }

    public function show(Request $request, string $kind, int $id)
    {
        $this->allow($request, $kind);
        $language = $request->query('language');
        $made = $this->writer->write($kind, $id, in_array($language, Texts::LANGUAGES, true) ? $language : app()->getLocale());
        // The first time the window opens, in the language the parent chose.
        if ($language === null && ($theirs = MessageWriter::languageOf($made['main'])) !== app()->getLocale()) {
            $language = $theirs;
            $made = $this->writer->write($kind, $id, $theirs);
        }
        $language ??= app()->getLocale();
        $before = $this->writer->before($kind, $id);
        $auto = $this->writer->sentByItself($kind, $id, $made['main']);

        return response()->json([
            'name' => WhatsAppConsent::name($made['main']) ?: (string) $made['child']?->full_name,
            'numbers' => collect($made['phones'])->map(fn ($p, $number) => [
                'value' => (string) $number, 'label' => $p['label'], 'hello' => MessageWriter::greeting($p['name'], $language),
            ])->values(),
            'hello' => MessageWriter::greeting(WhatsAppConsent::name($made['main']), $language),
            'head' => MessageWriter::head(),
            'rest' => $made['rest'],
            'language' => $language,
            'edit_url' => $made['main'] && ScreenAccess::may($request->user(), 'admin.parent-portal.show') ? route('admin.parent-portal.show', $made['main']) : null,
            'why' => $made['why'],
            'warnings' => $made['warnings'],
            'before' => $before ? __('Opened in WhatsApp on :date by :name.', [
                'date' => format_date($before->created_at, true), 'name' => $before->creator?->full_name ?: __('Unknown'),
            ]) : null,
            'auto' => $auto ? __('The system already sent ":what" on :date (:state).', [
                'what' => Texts::label($auto->kind), 'date' => format_date($auto->sent_at, true), 'state' => mb_strtolower($auto->statusLabel()),
            ]) : null,
            // A practice system never writes to anybody: its numbers are made
            // up, and one of them could be somebody's.
            'practice' => WhatsAppAccount::practice(),
        ])->header('Cache-Control', 'no-store');
    }

    /** They pressed "Open WhatsApp": kept, so a colleague sees it was done. */
    public function opened(Request $request, string $kind, int $id)
    {
        $this->allow($request, $kind);
        $in = $request->validate(['number' => ['required', 'string', 'max:20'], 'text' => ['required', 'string', 'max:4000'], 'language' => ['nullable', 'in:en,fr']]);
        $made = $this->writer->write($kind, $id, $in['language'] ?? app()->getLocale());
        $phone = $made['phones'][$in['number']] ?? null;
        abort_unless($phone !== null, 422);

        WhatsAppMessage::create([
            'direction' => 'out', 'kind' => $kind, 'subject_id' => $id, 'person_type' => $phone['guardian'] ? WhatsAppConsent::GUARDIAN : null,
            'person_id' => $phone['guardian'], 'student_id' => $made['child']?->id, 'language' => $in['language'] ?? null, 'number' => $in['number'],
            'body' => MessageWriter::forRecord($in['text']), 'status' => WhatsAppMessage::OPENED, 'created_by' => $request->user()->id,
        ]);

        return response()->json(['ok' => true]);
    }

    private function allow(Request $request, string $kind): void
    {
        abort_unless(isset(MessageWriter::SCREENS[$kind]), 404);
        abort_unless(MessageWriter::allowed($request->user(), $kind), 403);
    }
}
