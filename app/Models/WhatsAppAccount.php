<?php

namespace App\Models;

use App\Services\WhatsApp\Texts;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The school's own WhatsApp number at Meta, and what it is used for. One row:
 * use current().
 *
 * Off until somebody connects it and switches it on, and every kind of message
 * is off until somebody chooses it.
 */
class WhatsAppAccount extends Model
{
    protected $table = 'whatsapp_accounts';

    public const OFF = 'off';

    public const CHECK = 'check'; // a list an office looks at before it goes

    public const AUTO = 'auto';   // goes by itself

    public const DEFAULTS = [
        'ask' => false,            // ask parents, applicants and teachers on their own page whether they agree
        'days_before' => [7, 1],   // fee reminders before the date
        'late_every' => 14,        // days between two reminders of late fees
        'late_times' => 3,         // and no more than this many
        'deadline_days' => [3, 1], // marks deadline reminders
        'from' => '08:00',         // messages leave between these hours only
        'until' => '19:00',
        'sunday' => false,
    ];

    protected $fillable = [
        'enabled', 'phone_number_id', 'waba_id', 'access_token', 'app_secret', 'verify_token', 'home', 'display_number', 'verified_name',
        'quality', 'limit_tier', 'modes', 'settings', 'templates', 'problem_code', 'problem', 'checked_at', 'webhook_verified_at',
        'last_webhook_at', 'planned_on', 'updated_by',
    ];

    /** Never in JSON, a log or an error page. */
    protected $hidden = ['access_token', 'app_secret', 'verify_token'];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'access_token' => 'encrypted',
            'app_secret' => 'encrypted',
            'modes' => 'array',
            'settings' => 'array',
            'templates' => 'array',
            'checked_at' => 'datetime',
            'webhook_verified_at' => 'datetime',
            'last_webhook_at' => 'datetime',
            'planned_on' => 'date',
        ];
    }

    public static function current(): self
    {
        return static::query()->orderBy('id')->first()
            ?? static::create(['enabled' => false, 'verify_token' => Str::random(40), 'modes' => [], 'settings' => [], 'templates' => []]);
    }

    /** The school's name as it stands in the sentences of a message or a question. */
    public static function school(): string
    {
        return trim((string) SchoolSetting::current()?->school_name) ?: (string) config('app.name');
    }

    /** Are people asked on their own page whether they agree? Never the reason a page does not open. */
    public static function asks(): bool
    {
        return (bool) rescue(fn () => static::query()->orderBy('id')->first()?->setting('ask'), false, false);
    }

    /** Everything Meta needs to know who is writing. */
    public function connected(): bool
    {
        return filled($this->phone_number_id) && filled($this->waba_id) && filled($this->token());
    }

    /** May messages leave now? A practice system only pretends. */
    public function ready(): bool
    {
        return $this->enabled && $this->trouble() === null && (self::practice() || $this->connected());
    }

    /** What keeps every message back until a person puts it right, in plain words. */
    public function trouble(): ?string
    {
        return match (true) {
            self::practice() => null,
            filled($this->problem_code) => $this->problem ?: __('WhatsApp refused it (error :code).', ['code' => $this->problem_code]),
            $this->connected() && $this->home !== self::home() => __('This is a copy of the system, or it was moved to another place, so it writes to nobody. If this is the school\'s own system now, press "Check the connection".'),
            default => null,
        };
    }

    /**
     * This installation: its folder and its database. The keys lie in the
     * database, and a copy of it is made for every backup tried out and every
     * test: none of those may write to the families.
     */
    public static function home(): string
    {
        // Windows writes the drive letter now as C:, now as c:.
        return hash('sha256', mb_strtolower(str_replace('\\', '/', base_path()).'|'.gethostname().'|'.DB::connection()->getDatabaseName()));
    }

    public static function practice(): bool
    {
        return (bool) config('whatsapp.practice');
    }

    /** The token, or null when it was saved under another key (a database copied to another server). */
    public function token(): ?string
    {
        return $this->secret('access_token');
    }

    public function appSecret(): ?string
    {
        return $this->secret('app_secret');
    }

    private function secret(string $key): ?string
    {
        try {
            return $this->{$key} ?: null;
        } catch (DecryptException) {
            return null;
        }
    }

    public function mode(string $kind): string
    {
        $mode = $this->modes[$kind] ?? self::OFF;

        return in_array($mode, Texts::modes($kind), true) ? $mode : self::OFF;
    }

    /** Would a message of this kind really be prepared? */
    public function uses(string $kind): bool
    {
        return $this->ready() && $this->mode($kind) !== self::OFF && $this->languageFor($kind) !== null;
    }

    public function setting(string $key): mixed
    {
        return ($this->settings ?? [])[$key] ?? self::DEFAULTS[$key];
    }

    /** @return array{name: string, status: ?string, category: ?string, reason: ?string} */
    public function template(string $kind, string $language): array
    {
        return ($this->templates[$kind][$language] ?? []) + ['name' => Texts::name($kind), 'status' => null, 'category' => null, 'reason' => null];
    }

    /** Meta accepted the words of this kind in this language, exactly as they are written now. */
    public function approved(string $kind, string $language): bool
    {
        $t = $this->template($kind, $language);

        return self::practice() || ($t['name'] === Texts::name($kind) && $t['status'] === 'APPROVED');
    }

    /** The language this kind can go in: the one wanted, else the other one, else none yet. */
    public function languageFor(string $kind, string $wanted = 'en'): ?string
    {
        return collect([$wanted, ...Texts::LANGUAGES])->first(fn ($l) => $this->approved($kind, $l));
    }

    public function setTemplate(string $kind, string $language, array $what): void
    {
        $all = $this->templates ?? [];
        $all[$kind][$language] = $what + $this->template($kind, $language);
        $this->templates = $all;
    }

    /** Different people who may be written to in 24 hours, as Meta counts them. */
    public function dailyLimit(): int
    {
        if (preg_match('/UNLIMITED/i', (string) $this->limit_tier)) {
            return PHP_INT_MAX;
        }
        if (preg_match('/^TIER_(\d+)(K?)$/i', (string) $this->limit_tier, $m)) {
            return (int) $m[1] * ($m[2] ? 1000 : 1);
        }

        return 250;
    }

    /** Sending stops for everybody, until someone checks the connection again. */
    public function stop(string $code, string $why): void
    {
        $this->forceFill(['problem_code' => mb_substr($code, 0, 20), 'problem' => mb_substr($why, 0, 500)])->save();
        Log::warning('WhatsApp sending stopped', ['code' => $code]);
    }
}
