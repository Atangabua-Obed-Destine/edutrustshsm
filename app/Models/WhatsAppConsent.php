<?php

namespace App\Models;

use App\Support\WhatsAppNumber;
use Illuminate\Database\Eloquent\Model;

/**
 * What one person answered when asked whether the school may write to them on
 * WhatsApp, at which number, and in which language. No row: never asked, or no
 * answer, so no automatic message.
 *
 * The number is kept with the answer: a family has two or three phones on
 * file, and it is one person who said yes, for one of them.
 */
class WhatsAppConsent extends Model
{
    protected $table = 'whatsapp_consents';

    public const GUARDIAN = 'guardian';

    public const APPLICANT = 'applicant';

    public const STAFF = 'staff';

    /** The kinds of people and where they are kept. */
    public const PEOPLE = [self::GUARDIAN => Guardian::class, self::APPLICANT => Applicant::class, self::STAFF => User::class];

    /** The phone boxes of each, the likeliest first. An emergency contact is a neighbour as often as a parent. */
    private const BOXES = [
        self::GUARDIAN => ['guardian_phone', 'father_phone', 'mother_phone', 'emergency_contact_phone'],
        self::APPLICANT => ['phone'],
        self::STAFF => ['phone'],
    ];

    protected $fillable = ['person_type', 'person_id', 'agreed', 'number', 'language', 'how', 'recorded_by', 'answered_at'];

    protected function casts(): array
    {
        return ['agreed' => 'boolean', 'answered_at' => 'datetime'];
    }

    public function recorder()
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function person(): Guardian|Applicant|User|null
    {
        return self::locate($this->person_type, $this->person_id);
    }

    public static function locate(?string $type, ?int $id): Guardian|Applicant|User|null
    {
        return isset(self::PEOPLE[$type]) && $id ? self::PEOPLE[$type]::find($id) : null;
    }

    public static function type(Guardian|Applicant|User $person): string
    {
        return match (true) {
            $person instanceof Guardian => self::GUARDIAN,
            $person instanceof Applicant => self::APPLICANT,
            default => self::STAFF,
        };
    }

    public static function name(Guardian|Applicant|User|null $person): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) ($person instanceof Guardian ? $person->display_name : $person?->full_name)));
    }

    public static function of(Guardian|Applicant|User|null $person): ?self
    {
        return $person ? static::where('person_type', self::type($person))->where('person_id', $person->id)->first() : null;
    }

    /**
     * The numbers on file that WhatsApp can use, with whose each is.
     *
     * @return array<string, string> number => whose it is, in words ('' for one's own)
     */
    public static function numbers(Guardian|Applicant|User|null $person): array
    {
        return array_map(fn (array $phone) => $person instanceof Guardian ? implode(', ', array_filter([$phone['who'], $phone['name']])) : '', self::phones($person));
    }

    /**
     * The same numbers, with who answers each of them and by what name.
     *
     * @return array<string, array{who: string, name: string}>
     */
    public static function phones(Guardian|Applicant|User|null $person): array
    {
        $found = [];
        foreach ($person ? self::BOXES[self::type($person)] : [] as $box) {
            foreach (WhatsAppNumber::all($person->{$box}) as $number) {
                $found[$number] ??= $person instanceof Guardian ? self::whose($person, $box) : ['who' => '', 'name' => self::name($person)];
            }
        }

        return $found;
    }

    private static function whose(Guardian $guardian, string $box): array
    {
        [$who, $name] = match ($box) {
            'father_phone' => [__('Father'), $guardian->father_name],
            'mother_phone' => [__('Mother'), $guardian->mother_name],
            'emergency_contact_phone' => [__('Emergency contact'), $guardian->emergency_contact_name],
            default => [__('Guardian'), $guardian->guardian_name],
        };

        return ['who' => $who, 'name' => trim((string) $name)];
    }

    public static function answer(Guardian|Applicant|User $person, bool $agreed, string $how, ?string $number = null, ?string $language = null, ?int $by = null): self
    {
        $row = static::firstOrNew(['person_type' => self::type($person), 'person_id' => $person->id]);
        $language ??= $row->language ?? app()->getLocale();
        $row->fill([
            'agreed' => $agreed, 'how' => $how, 'recorded_by' => $by, 'answered_at' => now(),
            'number' => $number ?? $row->number ?? ((string) array_key_first(self::numbers($person)) ?: null),
            'language' => in_array($language, ['en', 'fr'], true) ? $language : 'en',
        ])->save();

        return $row;
    }

    /**
     * Two records of one parent became one: their latest answer counts, and
     * what was written to either is written to the one that stays.
     */
    public static function join(Guardian $keeper, Guardian $other): void
    {
        WhatsAppMessage::where('person_type', self::GUARDIAN)->where('person_id', $other->id)->update(['person_id' => $keeper->id]);
        [$kept, $moved] = [self::of($keeper), self::of($other)];
        if ($moved && $kept) {
            if ($moved->answered_at?->gt($kept->answered_at)) {
                $kept->update($moved->only(['agreed', 'number', 'language', 'how', 'recorded_by', 'answered_at']));
            }
            $moved->delete();
        } else {
            $moved?->update(['person_id' => $keeper->id]);
        }
    }

    /**
     * A phone box was corrected. A yes given for the old number goes with the
     * person to the new one; a number that is no longer theirs is not written
     * to again, whoever has it now. A number they typed themselves stays.
     */
    public static function follow(Guardian|Applicant|User $person): void
    {
        $changed = array_values(array_filter(self::BOXES[self::type($person)], fn ($box) => $person->wasChanged($box)));
        if ($changed === [] || ! ($row = self::of($person)) || ! $row->number || isset(self::numbers($person)[$row->number])) {
            return;
        }
        foreach ($changed as $box) {
            if (in_array($row->number, WhatsAppNumber::all($person->getPrevious()[$box] ?? null), true)) {
                $row->update(['number' => WhatsAppNumber::all($person->{$box})[0] ?? null]);

                return;
            }
        }
    }
}
