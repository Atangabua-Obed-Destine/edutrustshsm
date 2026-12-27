<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A message on WhatsApp, to or from a parent, an applicant or a member of
 * staff.
 *
 * Two ways it goes. A member of staff sends it from their own WhatsApp: the
 * system opens it there and that is all it can know, so the status stays
 * "opened". Or the school's own number sends it: then it waits in the line
 * (Outbox) and Meta says what became of it.
 */
class WhatsAppMessage extends Model
{
    protected $table = 'whatsapp_messages';

    public const OPENED = 'opened';       // by hand, in somebody's own WhatsApp

    public const CHECK = 'check';         // on a list an office has not let go yet

    public const WAITING = 'waiting';     // in the line

    public const SENDING = 'sending';     // handed to Meta this moment

    public const SENT = 'sent';

    public const DELIVERED = 'delivered';

    public const READ = 'read';

    public const FAILED = 'failed';

    public const SKIPPED = 'skipped';     // no longer true or no longer wanted, so not sent

    public const UNSURE = 'unsure';       // Meta did not answer: never sent again by itself

    public const RECEIVED = 'received';

    /** Left for them, as far as anybody knows. */
    public const GONE = [self::SENDING, self::SENT, self::DELIVERED, self::READ, self::UNSURE];

    /** How far along a message is; Meta's news may arrive in any order. */
    public const RANK = [self::SENDING => 0, self::UNSURE => 0, self::SENT => 1, self::DELIVERED => 2, self::READ => 3];

    protected $fillable = [
        'direction', 'kind', 'subject_id', 'person_type', 'person_id', 'student_id', 'batch_id', 'once', 'about', 'language', 'number', 'body',
        'template', 'wamid', 'status', 'tries', 'error_code', 'error', 'send_after', 'sent_at', 'delivered_at', 'read_at', 'seen_at', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'about' => 'array', 'send_after' => 'datetime', 'sent_at' => 'datetime',
            'delivered_at' => 'datetime', 'read_at' => 'datetime', 'seen_at' => 'datetime',
        ];
    }

    public function student()
    {
        return $this->belongsTo(Student::class);
    }

    public function batch()
    {
        return $this->belongsTo(WhatsAppBatch::class, 'batch_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Whoever it goes to or came from. Read once: a page lists many. */
    public function person(): Guardian|Applicant|User|null
    {
        if (! $this->relationLoaded('person')) {
            $this->setRelation('person', WhatsAppConsent::locate($this->person_type, $this->person_id));
        }

        return $this->getRelation('person');
    }

    /** The people of many messages in three questions instead of one each. */
    public static function withPeople(iterable $messages): void
    {
        foreach (collect($messages)->groupBy('person_type') as $type => $some) {
            $people = isset(WhatsAppConsent::PEOPLE[$type]) ? WhatsAppConsent::PEOPLE[$type]::whereIn('id', $some->pluck('person_id'))->get()->keyBy('id') : collect();
            $some->each(fn (self $m) => $m->setRelation('person', $people->get($m->person_id)));
        }
    }

    public function personName(): string
    {
        return WhatsAppConsent::name($this->person()) ?: (string) $this->student?->full_name;
    }

    /** In plain words, for the list of messages. */
    public function statusLabel(): string
    {
        return match ($this->status) {
            self::OPENED => __('Opened by hand'),
            self::CHECK => __('To check'),
            self::WAITING => __('Waiting to go'),
            self::SENDING => __('Going now'),
            self::SENT => __('Sent'),
            self::DELIVERED => __('Arrived'),
            self::READ => __('Read by them'),
            self::FAILED => __('Not sent'),
            self::SKIPPED => __('Left out'),
            self::UNSURE => __('Not certain it went'),
            default => __('Received'),
        };
    }
}
