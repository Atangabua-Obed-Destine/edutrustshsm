<?php

namespace App\Services;

use App\Exceptions\LicenceRefusal;
use App\Models\AuditLog;
use App\Models\Student;
use App\Support\Licence\Book;
use App\Support\Licence\Code;
use App\Support\LevelContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Whether this school may work, until when, and for how many pupils.
 *
 * The answer is worked out from the signed list and the codes that were
 * entered, never read from a column: what is written into the tables by hand
 * opens nothing. It takes a few thousandths of a second, once per request.
 *
 * A school year runs from 1 June, when it is prepared, to 31 August of the
 * next year, whatever dates the school gives its sessions.
 */
class Licence
{
    public const TRIAL = 'trial';

    public const LICENSED = 'licensed';

    public const GRACE = 'grace';

    public const OVER = 'over';

    /** No list can be loaded yet, because EduTrust holds no key of EdutrustPay: nothing is asked. */
    public const WAITING = 'waiting';

    /** Stands for the first day until there is one: the trial begins when a list could be loaded. */
    public const NOT_BEGUN = '9999-12-31';

    /** @var array<string, mixed>|null */
    private ?array $now = null;

    /** Tests of everything else work without a licence. */
    public static function counts(): bool
    {
        return ! (app()->runningInConsole() && app()->runningUnitTests()) || (bool) config('licence.in_tests');
    }

    /** The dates as this system wrote them: a trial made longer by hand is no trial. */
    public static function mark(string $started, string $seen): string
    {
        return hash_hmac('sha256', $started.'|'.$seen, 'edutrust-licence-days');
    }

    /**
     * @return array{state: string, until: ?CarbonImmutable, stops: ?CarbonImmutable, left: int, pupils: ?int, year: ?string, items: list<string>, apart: list<string>,
     *     book: ?Book, codes: list<array<string, mixed>>, clock: bool, today: CarbonImmutable, trouble: ?string}
     */
    public function now(): array
    {
        return $this->now ??= $this->workOut();
    }

    public function forget(): void
    {
        $this->now = null;
    }

    private function workOut(): array
    {
        $today = CarbonImmutable::today();
        $free = ['state' => self::LICENSED, 'until' => null, 'stops' => null, 'left' => 9999, 'pupils' => null, 'year' => null, 'items' => [], 'apart' => [], 'book' => null, 'codes' => [], 'clock' => false, 'today' => $today, 'trouble' => null];
        // Fetched, but the update has not run yet: the school goes on working.
        if (! self::counts() || ! Schema::hasTable('licence_state')) {
            return $free;
        }

        $row = DB::table('licence_state')->orderBy('id')->first();
        $started = $row ? substr((string) $row->started_on, 0, 10) : null;
        $seen = $row ? substr((string) $row->seen_on, 0, 10) : null;
        $true = $row && hash_equals(self::mark($started, $seen), (string) $row->mark);
        // A computer whose clock was put back, or whose battery is dead, is
        // still on the latest day it has known.
        $clock = $true && CarbonImmutable::parse($seen)->gt($today->addDay());
        if ($clock) {
            $today = CarbonImmutable::parse($seen);
        }
        if ($true && $started === self::NOT_BEGUN) {
            if (! $row->book && ! $this->keys()) {
                return ['state' => self::WAITING] + $free;
            }
            $started = $today->toDateString();
        }

        $trouble = null;
        $book = null;
        if ($row?->book) {
            try {
                $book = Book::open($row->book, $this->keys());
            } catch (RuntimeException $e) {
                $trouble = $e->getMessage();
            }
        }

        $codes = [];
        foreach ($book ? DB::table('licence_codes')->leftJoin('users', 'users.id', '=', 'licence_codes.entered_by')->orderBy('licence_codes.id')
            ->get(['licence_codes.code', 'licence_codes.entered_at', 'users.first_name', 'users.last_name']) : [] as $one) {
            if ($opens = $book->read($one->code)) {
                $codes[] = $opens + ['code' => $one->code, 'at' => $one->entered_at, 'by' => trim($one->first_name.' '.$one->last_name)];
            }
        }

        $spans = collect($codes)->where('kind', 'year')->map(fn (array $c) => $c + ['from' => self::opens($c['year']), 'to' => self::ends($c['year'], $c['part'])])->values();
        $here = $spans->filter(fn ($c) => $c['from']->lte($today) && $c['to']->gte($today));
        $answer = ['codes' => $codes, 'book' => $book, 'clock' => $clock, 'today' => $today, 'trouble' => $trouble, 'apart' => array_values($book?->head['apart'] ?? [])] + $free;

        if ($here->isNotEmpty()) {
            $until = $here->max('to');
            // Next year's code entered early carries on where this one ends.
            foreach ($spans->sortBy('from') as $next) {
                if ($next['from']->lte($until->addDay()) && $next['to']->gt($until)) {
                    $until = $next['to'];
                }
            }
            $year = $here->max('year');

            return ['state' => self::LICENSED, 'until' => $until, 'stops' => $until->addDays((int) config('licence.grace_days')), 'left' => (int) $today->diffInDays($until),
                'pupils' => $this->size($here), 'year' => self::yearName($year), 'items' => $this->items($codes, $here->pluck('year')->all())] + $answer;
        }

        $trialEnds = $true ? CarbonImmutable::parse($started)->addDays((int) config('licence.trial_days')) : null;
        if ($trialEnds?->gte($today)) {
            return ['state' => self::TRIAL, 'until' => $trialEnds, 'stops' => $trialEnds, 'left' => (int) $today->diffInDays($trialEnds), 'items' => array_keys((array) config('licence.items'))] + $answer;
        }

        $last = $spans->filter(fn ($c) => $c['to']->lt($today));
        if ($last->isNotEmpty()) {
            $until = $last->max('to');
            $stops = $until->addDays((int) config('licence.grace_days'));
            $of = $last->filter(fn ($c) => $c['to']->eq($until));

            return ['state' => $stops->gte($today) ? self::GRACE : self::OVER, 'until' => $until, 'stops' => $stops, 'left' => max(0, (int) $today->diffInDays($stops)),
                'pupils' => $this->size($of), 'year' => self::yearName($of->max('year')), 'items' => $this->items($codes, $of->pluck('year')->all())] + $answer;
        }

        return ['state' => self::OVER, 'until' => $trialEnds, 'stops' => $trialEnds, 'left' => 0] + $answer;
    }

    public static function opens(int $year): CarbonImmutable
    {
        return CarbonImmutable::create($year, 6, 1);
    }

    public static function ends(int $year, int $part): CarbonImmutable
    {
        return CarbonImmutable::parse(($part === 1 ? $year : $year + 1).'-'.Book::PARTS[$part]);
    }

    public static function yearName(int $year): string
    {
        return $year.'/'.($year + 1);
    }

    /** The school year a day belongs to: June is already the next one. */
    public static function yearOf(CarbonImmutable $day): int
    {
        return $day->month >= 6 ? $day->year : $day->year - 1;
    }

    /** The most pupils any of these codes was given for; null is any number. */
    private function size($codes): ?int
    {
        return $codes->contains('size', 0) ? null : (int) $codes->max('size');
    }

    /** @return list<string> */
    private function items(array $codes, array $years): array
    {
        return collect($codes)->where('kind', 'item')->whereIn('year', $years)->pluck('item')->unique()->values()->all();
    }

    /** @return list<string> */
    private function keys(): array
    {
        $keys = config('licence.keys');

        return is_array($keys) ? $keys : array_map('file_get_contents', glob($keys.'/*.pem') ?: []);
    }

    /* ------------------------------------------------------ what is allowed */

    /** Signing in and reading go on; nothing can be added or changed. */
    public function readOnly(): bool
    {
        return $this->now()['state'] === self::OVER;
    }

    /** Whether a part of the system sold apart may be worked with. */
    public function has(string $item): bool
    {
        $now = $this->now();

        return ! in_array($item, $now['apart'], true) || in_array($item, $now['items'], true);
    }

    /** For what the system does by itself: neither without a licence, nor for a part that is not in it. */
    public static function allows(?string $item = null): bool
    {
        $licence = app(self::class);
        $licence->forget();

        return ! $licence->readOnly() && ($item === null || $licence->has($item));
    }

    /** The most pupils the school may have on its roll, or null for any number. */
    public function most(): ?int
    {
        $paid = $this->now()['pupils'];

        return $paid === null ? null : $paid + max((int) config('licence.over_least'), intdiv($paid * (int) config('licence.over_percent'), 100));
    }

    /** One more pupil on the roll: refused when the licence is full. Those already there are never touched. */
    public function roomForOne(): void
    {
        $most = $this->most();
        if ($most !== null && self::onRoll()->count() >= $most) {
            throw new LicenceRefusal(__('The licence is for :paid pupils and :here are on the roll already. Ask EduTrust for a code for more pupils, enter it on the Licence page, then try again.',
                ['paid' => $this->now()['pupils'], 'here' => self::onRoll()->count()]));
        }
    }

    public static function onRoll()
    {
        return Student::withoutGlobalScopes()->whereIn('students.status', ['active', 'suspended']);
    }

    /* ----------------------------------------------------- what is done here */

    /** The latest day this system has known, once a day. */
    public function seeToday(): void
    {
        if (! self::counts()) {
            return;
        }
        $row = DB::table('licence_state')->orderBy('id')->first();
        if (! $row) {
            return;
        }
        [$started, $seen, $today] = [substr((string) $row->started_on, 0, 10), substr((string) $row->seen_on, 0, 10), now()->toDateString()];
        $begins = $started === self::NOT_BEGUN && $this->keys();
        if (($begins || $seen < $today) && hash_equals(self::mark($started, $seen), (string) $row->mark)) {
            $this->setDay($row->id, $begins ? max($seen, $today) : $started, max($seen, $today));
            $this->forget();
        }
    }

    private function setDay(int $id, string $started, string $day): void
    {
        DB::table('licence_state')->where('id', $id)->update(['started_on' => $started, 'seen_on' => $day, 'mark' => self::mark($started, $day), 'updated_at' => now()]);
    }

    /** @throws RuntimeException when the file is not a list for this system */
    public function load(string $text): Book
    {
        $book = Book::open($text, $this->keys());
        $had = $this->now()['book'];
        if ($had && $had->head['school'] !== $book->head['school'] && DB::table('licence_codes')->exists()) {
            throw new RuntimeException(__('This list belongs to another school (:name).', ['name' => $book->school()]));
        }
        $id = DB::table('licence_state')->orderBy('id')->value('id');
        if (! $id) {
            // The row was lost: the school keeps what its codes open, and has no new trial.
            $id = DB::table('licence_state')->insertGetId(['started_on' => '2000-01-01', 'seen_on' => now()->toDateString(), 'mark' => self::mark('2000-01-01', now()->toDateString()), 'created_at' => now()]);
        }
        DB::table('licence_state')->where('id', $id)->update(['book' => trim($text), 'book_loaded_at' => now(), 'updated_at' => now()]);
        $this->seeToday();
        AuditLog::log('licence_list_loaded', 'Licence', null, null, ['school' => $book->school()]);
        $this->forget();

        return $book;
    }

    /**
     * Enter a code. Answers with what it opened, in words.
     *
     * @throws LicenceRefusal
     */
    public function enter(?string $typed, ?int $by): string
    {
        $now = $this->now();
        $code = Code::tidy($typed);
        if (! $now['book']) {
            throw new LicenceRefusal($now['trouble'] ?? __('The list of codes of this school is not loaded yet. Load it first, below.'));
        }
        if (! $code) {
            throw new LicenceRefusal(__('A code has 16 letters and figures, like 7K2M-9QXD-4T8R-BW3H. Check what was typed.'));
        }
        if (! $opens = $now['book']->read($code)) {
            throw new LicenceRefusal(__('This is not a code of this school. Check each letter, or ask EduTrust again.'));
        }
        if (DB::table('licence_codes')->where('code', $code)->exists()) {
            throw new LicenceRefusal(__('This code was already used here. Each code works once.'));
        }
        if ($opens['kind'] === 'year' && self::ends($opens['year'], $opens['part'])->lt(CarbonImmutable::today())) {
            throw new LicenceRefusal(__('This code is for :year, which is over. Ask EduTrust for the code of this year.', ['year' => self::yearName($opens['year'])]));
        }

        DB::transaction(function () use ($code, $by, $opens) {
            DB::table('licence_codes')->insert(['code' => $code, 'entered_by' => $by, 'entered_at' => now()]);
            // Every code comes from somebody who knows what day it is: a clock
            // that once ran ahead is forgiven here.
            if (in_array($opens['kind'], ['year', 'clock'], true) && ($row = DB::table('licence_state')->orderBy('id')->first())) {
                $this->setDay($row->id, substr((string) $row->started_on, 0, 10), now()->toDateString());
            }
            AuditLog::log('licence_code_entered', 'Licence', null, null, ['code' => '…'.substr($code, -4), 'opens' => $this->inWords($opens)]);
        });
        $this->forget();

        return $this->inWords($opens);
    }

    /** What a code opens, as the page and the audit log say it. */
    public function inWords(array $opens): string
    {
        return match ($opens['kind']) {
            'year' => __(':year until :date, for :pupils', ['year' => self::yearName($opens['year']), 'date' => self::ends($opens['year'], $opens['part'])->translatedFormat('j F Y'),
                'pupils' => $opens['size'] === 0 ? __('any number of pupils') : trans_choice('{1} 1 pupil|[2,*] :count pupils', $opens['size'], ['count' => $opens['size']])]),
            'item' => __(':item for :year', ['item' => __(config('licence.items.'.$opens['item'].'.name') ?? Str::headline($opens['item'])), 'year' => self::yearName($opens['year'])]),
            default => __('The date of this computer is accepted again'),
        };
    }

    /**
     * Pupils at each level, for the bill and for the photograph sent to
     * EduTrust: those on the roll now, and who came and left lately.
     *
     * @return array{levels: array<string, int>, unplaced: int, total: int, came: int, left: int, deleted: int}
     */
    public function roll(): array
    {
        $rows = self::onRoll()->leftJoin('student_enrollments as e', fn ($j) => $j->on('e.student_id', '=', 'students.id')
            ->whereRaw('e.id = (select max(l.id) from student_enrollments l where l.student_id = students.id)'))
            ->leftJoin('class_sections as c', 'c.id', '=', 'e.class_section_id')->leftJoin('forms as f', 'f.id', '=', 'c.form_id')
            ->groupBy('f.school_level')->selectRaw('f.school_level as level, count(*) as n')->toBase()->pluck('n', 'level');
        $month = now()->subDays(30);
        $levels = ['nursery_primary' => (int) ($rows['nursery_primary'] ?? 0), 'secondary' => (int) ($rows['secondary'] ?? 0)];
        $unplaced = (int) ($rows[''] ?? 0);
        // Not in a class yet, in a school with one level: there is no doubt which.
        if (count($runs = LevelContext::options()) === 1) {
            $levels[$runs[0]] += $unplaced;
            $unplaced = 0;
        }

        return [
            'levels' => $levels,
            'unplaced' => $unplaced,
            'total' => (int) $rows->sum(),
            'came' => Student::withoutGlobalScopes()->where('created_at', '>=', $month)->count(),
            'left' => Student::withoutGlobalScopes()->whereIn('status', ['withdrawn', 'expelled', 'graduated'])->where('withdrawal_date', '>=', $month->toDateString())->count(),
            'deleted' => AuditLog::where('action', 'deleted')->where('model_type', Student::class)->where('created_at', '>=', $month)->count(),
        ];
    }

    /**
     * Six letters under the figures of the page, so that the photograph of a
     * page somebody rewrote does not pass at EdutrustPay.
     */
    public function check(array $roll): ?string
    {
        if (! $book = $this->now()['book']) {
            return null;
        }

        return self::seal((string) $book->head['word'], now()->toDateString(), $roll['levels']['nursery_primary'], $roll['levels']['secondary'], $roll['unplaced']);
    }

    public static function seal(string $word, string $day, int $primary, int $secondary, int $unplaced): string
    {
        $raw = hash_hmac('sha256', implode('|', [$day, $primary, $secondary, $unplaced]), $word, true);

        return implode('', array_map(fn (string $byte) => Code::LETTERS[ord($byte) % 32], str_split(substr($raw, 0, 6))));
    }

    /** FCFA for one pupil and one year at each level. */
    public function rates(): array
    {
        return array_map('intval', ($this->now()['book']?->head['rates'] ?? []) + (array) config('licence.rates'));
    }

    /** The name on the licence, when the school now calls itself something else. */
    public function otherName(?string $school): ?string
    {
        $book = $this->now()['book'];
        $plain = fn (?string $name) => preg_replace('/[^a-z0-9]/', '', Str::lower(Str::ascii((string) $name)));

        return $book && filled($school) && $plain($book->school()) !== $plain($school) ? $book->school() : null;
    }
}
