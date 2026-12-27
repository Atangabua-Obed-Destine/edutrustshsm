<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;

class Student extends Model
{
    use Auditable, BelongsToBranch;

    protected $fillable = [
        'branch_id',
        'student_id', 'batch_id', 'user_id', 'first_name', 'last_name', 'other_names',
        'date_of_birth', 'gender', 'nationality', 'place_of_birth', 'region_of_origin', 'religion',
        'blood_group', 'photo', 'email', 'phone', 'home_address', 'town', 'guardian_id',
        'allergies', 'medical_conditions', 'special_needs',
        'birth_certificate', 'primary_certificate', 'gce_ol_certificate',
        'previous_school', 'previous_class', 'transfer_certificate', 'medical_certificate',
        'status', 'admission_date', 'withdrawal_date', 'withdrawal_reason',
        'destination_school', 'exit_recorded_by',
    ];

    protected function casts(): array
    {
        return [
            'date_of_birth' => 'date',
            'admission_date' => 'date',
            'withdrawal_date' => 'date',
        ];
    }

    /** One more on the roll, new or come back: the school's licence says how many. */
    protected static function booted(): void
    {
        static::saving(function (Student $student) {
            $here = ['active', 'suspended'];
            if (in_array($student->status ?? 'active', $here, true) && ! ($student->exists && in_array($student->getOriginal('status'), $here, true))) {
                app(\App\Services\Licence::class)->roomForOne();
            }
        });
    }

    /**
     * The next matricule for a batch: school code + batch shortcode + a
     * four-digit number (e.g. 5SNPS260012). One rule for the registration
     * form and the bulk import, so a school's numbers all look alike.
     * Two desks registering at once wait for each other (NextNumber).
     */
    public static function nextMatricule(Batch $batch): string
    {
        $prefix = (SchoolSetting::current()?->school_code ?? 'SCH').$batch->shortcode;
        $next = \App\Support\NextNumber::take("matricule:$prefix", fn () => \App\Support\NextNumber::highest(static::withoutGlobalScopes(), 'student_id', $prefix));

        return $prefix.str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }

    public function getFullNameAttribute(): string
    {
        $parts = array_filter([$this->first_name, $this->other_names, $this->last_name]);
        return implode(' ', $parts);
    }

    /**
     * The papers a pupil is asked for, and the level of class that asks for
     * each (null: every class). None of them stops a registration: a GCE
     * certificate comes out months after the results (round 4, P13).
     */
    public const PAPERS = ['birth_certificate' => null, 'primary_certificate' => 'first_cycle', 'gce_ol_certificate' => 'second_cycle'];

    /**
     * The papers by the name the pupil's section gives them: a pupil entering
     * Seconde brings a BEPC, not a GCE. Without a section, by the sections the
     * school has.
     *
     * @return array<string, string> field => label
     */
    public static function paperLabels(?string $system = null): array
    {
        $systems = $system ? [$system] : once(fn () => Form::distinct()->pluck('education_system')->all());
        $french = in_array('french', $systems, true);
        $english = ! $french || in_array('english', $systems, true);

        return [
            'birth_certificate' => __('Birth Certificate'),
            'primary_certificate' => match (true) {
                $english && $french => __('Primary School Certificate or CEP'),
                $french => __('CEP (primary certificate)'),
                default => __('Primary School Certificate'),
            },
            'gce_ol_certificate' => match (true) {
                $english && $french => __('GCE O Level, BEPC or Probatoire'),
                $french => __('BEPC or Probatoire'),
                default => __('GCE O Level Certificate'),
            },
        ];
    }

    /**
     * The papers asked for at the level now worked in: a nursery or primary
     * pupil is not asked for a GCE O Level certificate.
     *
     * @return array<string, string>
     */
    public static function paperLabelsHere(): array
    {
        return \Illuminate\Support\Arr::except(self::paperLabels(), \App\Support\LevelContext::current() === 'nursery_primary' ? ['gce_ol_certificate'] : []);
    }

    /** @return array<string, string> the papers still to bring, field => label */
    public function papersOwed(): array
    {
        if ($this->hasLeft()) {
            return [];
        }
        $form = ($this->openEnrollment ?? $this->nextEnrollment)?->classSection?->form;
        $level = $form?->level;

        return array_filter(self::paperLabels($form?->education_system), fn ($field) => blank($this->$field) && in_array(self::PAPERS[$field], [null, $level], true), ARRAY_FILTER_USE_KEY);
    }

    /** Pupils of the school who still have to bring that paper, or any of them. */
    public function scopeOwingPaper($query, string $paper)
    {
        $papers = array_key_exists($paper, self::PAPERS) ? [$paper => self::PAPERS[$paper]] : self::PAPERS;

        return $query->whereIn('students.status', ['active', 'suspended'])->where(function ($q) use ($papers) {
            foreach ($papers as $field => $level) {
                $q->orWhere(fn ($q) => $q->where(fn ($q) => $q->whereNull('students.'.$field)->orWhere('students.'.$field, ''))
                    ->when($level, fn ($q) => $q->placedIn(fn ($q) => $q->whereHas('classSection.form', fn ($q) => $q->where('level', $level)))));
            }
        });
    }

    /** Whether this pupil has left the school, by any route. */
    public function hasLeft(): bool
    {
        return in_array($this->status, ['graduated', 'withdrawn', 'expelled'], true);
    }

    public function getAgeAttribute(): int
    {
        return $this->date_of_birth->age;
    }

    public function user() { return $this->belongsTo(User::class); }
    public function batch() { return $this->belongsTo(Batch::class); }
    /** The primary guardian — the one the school writes to first. */
    public function guardian() { return $this->belongsTo(Guardian::class); }

    /** Everyone linked to this child, primary or not. */
    public function guardians()
    {
        return $this->belongsToMany(Guardian::class, 'guardian_student')
            ->withPivot(['relationship', 'is_primary', 'can_access_portal'])
            ->withTimestamps();
    }

    public function enrollments()
    {
        return $this->hasMany(StudentEnrollment::class)->orderByDesc('academic_session_id');
    }

    /**
     * The pupil's enrolment in the current school year: their latest of the
     * year, whether or not next year's decision is taken. From June to
     * September a promoted pupil is still this year's pupil, with this year's
     * class and this year's debt (round 4, review of A6). None for a pupil
     * who left, a graduate included: the last enrolment of a year is
     * "completed" only by graduating. Anything that WRITES to it asks
     * closedReason() first.
     */
    public function currentEnrollment()
    {
        return $this->hasOne(StudentEnrollment::class)
            ->whereHas('academicSession', fn ($q) => $q->where('is_current', true))
            ->latestOfYear()
            ->stillHere()
            ->whereIn('student_enrollments.status', ['active', 'promoted', 'repeated']);
    }

    /**
     * The pupil's place, for lists and search: this year's enrolment, or
     * else last year's while they await promotion. Never a later year's.
     */
    public function openEnrollment()
    {
        $current = AcademicSession::current();

        return $this->hasOne(StudentEnrollment::class)->latestOfYear()->stillHere()->where(function ($place) use ($current) {
            if (! $current) {
                return $place->where('student_enrollments.status', 'active');
            }

            return $place
                ->where(fn ($q) => $q->where('student_enrollments.academic_session_id', $current->id)
                    ->whereIn('student_enrollments.status', StudentEnrollment::YEAR_ROLL_STATUSES))
                ->orWhere(fn ($q) => $q->where('student_enrollments.status', 'active')
                    ->whereIn('student_enrollments.academic_session_id', AcademicSession::where('start_date', '<', $current->start_date)->select('id'))
                    ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('student_enrollments as now_in')
                        ->whereColumn('now_in.student_id', 'student_enrollments.student_id')
                        ->where('now_in.academic_session_id', $current->id)
                        ->whereIn('now_in.status', StudentEnrollment::YEAR_ROLL_STATUSES)));
        })->orderByDesc('student_enrollments.id');
    }

    /** The place already made for a coming school year, if any. */
    public function nextEnrollment()
    {
        return $this->hasOne(StudentEnrollment::class)->latestOfYear()
            ->where('student_enrollments.status', 'active')
            ->whereIn('student_enrollments.academic_session_id', AcademicSession::where('start_date', '>', AcademicSession::current()?->start_date ?? '9999-12-31')->select('id'))
            ->orderBy('student_enrollments.id');
    }

    /** The last class they sat in, whatever became of them: for pupils who left. */
    public function lastEnrollment()
    {
        return $this->hasOne(StudentEnrollment::class)->latestOfYear()
            ->orderByDesc(AcademicSession::select('start_date')->whereColumn('academic_sessions.id', 'student_enrollments.academic_session_id')->limit(1));
    }

    /**
     * Pupils whose place matches. A pupil registered for next year only has
     * no place yet this year: found by next year's, or the office would not
     * see them and register them again.
     */
    public function scopePlacedIn($query, \Closure $where)
    {
        return $query->where(fn ($q) => $q->whereHas('openEnrollment', $where)
            ->orWhere(fn ($q) => $q->whereDoesntHave('openEnrollment')->whereHas('nextEnrollment', $where)));
    }

    /**
     * Pupils of the school who are in no class at all: brought back before
     * the class was asked for, or never placed. They used to be on no list,
     * so nobody could find them to place them (round 4).
     */
    public function scopeWithoutPlace($query)
    {
        return $query->whereIn('students.status', ['active', 'suspended'])
            ->whereDoesntHave('openEnrollment')->whereDoesntHave('nextEnrollment');
    }

    /** Whether this pupil has to be put in a class (see scopeWithoutPlace). */
    public function isWithoutPlace(): bool
    {
        return static::whereKey($this->id)->withoutPlace()->exists();
    }

    /**
     * The enrolment a receipt or a credit is written on: this year's; for a
     * pupil who has left, the last one they had; a coming year's only when
     * there is nothing else.
     */
    public function payingEnrollment(): ?StudentEnrollment
    {
        return $this->currentEnrollment()->first()
            ?? $this->openEnrollment()->first()
            ?? $this->hasMany(StudentEnrollment::class)->latestOfYear()
                ->join('academic_sessions as y', 'y.id', '=', 'student_enrollments.academic_session_id')
                ->orderByRaw('CASE WHEN y.start_date <= ? THEN 0 ELSE 1 END', [AcademicSession::current()?->start_date?->toDateString() ?? now()->toDateString()])
                ->orderByDesc('y.start_date')
                ->select('student_enrollments.*')->first();
    }
}
