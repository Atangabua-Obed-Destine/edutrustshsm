<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * One list of messages of the same kind: this morning's fee reminders, the
 * families whose report cards are out. Status "check" waits for an office to
 * look at it; nothing on it goes before that.
 */
class WhatsAppBatch extends Model
{
    protected $table = 'whatsapp_batches';

    public const CHECK = 'check';

    public const SENT = 'sent';       // let go: its messages leave one after the other

    public const DROPPED = 'dropped';

    /** A list nobody looked at is out of date after this many days. */
    public const KEEP_DAYS = 3;

    protected $fillable = ['kind', 'about', 'title', 'status', 'left_out', 'decided_by', 'decided_at'];

    protected function casts(): array
    {
        return ['left_out' => 'array', 'decided_at' => 'datetime'];
    }

    public function messages()
    {
        return $this->hasMany(WhatsAppMessage::class, 'batch_id');
    }

    public function decider()
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function scopeToCheck(Builder $query): Builder
    {
        return $query->where('status', self::CHECK);
    }
}
