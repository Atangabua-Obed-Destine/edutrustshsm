<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Support\CheckCode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * One certificate or record handed out, in the school's register: its serial,
 * its check code, and what it said. Never edited; a reprint is a new entry.
 */
class IssuedDocument extends Model
{
    use BelongsToBranch;

    public const LEAVING_CERTIFICATE = 'leaving_certificate';
    public const CUMULATIVE_RECORD = 'cumulative_record';
    public const TRANSCRIPT = 'transcript';
    public const REPORT_CARD = 'report_card';

    /** Serial prefix per kind of paper. */
    public const PREFIX = [
        self::LEAVING_CERTIFICATE => 'LC',
        self::CUMULATIVE_RECORD => 'CR',
        self::TRANSCRIPT => 'TR',
        self::REPORT_CARD => 'RC',
    ];

    protected $fillable = ['branch_id', 'type', 'student_id', 'term_result_id', 'serial', 'verify_code', 'details', 'issued_by', 'issued_at'];

    protected function casts(): array
    {
        return ['details' => 'array', 'issued_at' => 'datetime'];
    }

    public static function typeLabel(string $type): string
    {
        return match ($type) {
            self::LEAVING_CERTIFICATE => __('Leaving Certificate'),
            self::CUMULATIVE_RECORD => __('Cumulative Record'),
            self::TRANSCRIPT => __('Transcript'),
            self::REPORT_CARD => __('Report card'),
            default => ucfirst(str_replace('_', ' ', $type)),
        };
    }

    /**
     * Enter a paper in the register as it is printed.
     *
     * The serial runs per kind of paper per calendar year: LC-2027-0001,
     * LC-2027-0002… Two people printing at once cannot get the same
     * number (NextNumber).
     *
     * @param  array<string, string|null>  $details  what the paper says, label => value
     * @param  array<string, mixed>  $more  columns of its own (a report card's term_result_id)
     */
    public static function issue(string $type, Student $student, array $details, array $more = []): self
    {
        return DB::transaction(function () use ($type, $student, $details, $more) {
            $prefix = (self::PREFIX[$type] ?? 'DOC').'-'.now()->year.'-';
            $next = \App\Support\NextNumber::take("document:$prefix", fn () => \App\Support\NextNumber::highest(static::withoutBranchScope(), 'serial', $prefix));

            return static::create([
                'branch_id' => $student->branch_id,
                'type' => $type,
                'student_id' => $student->id,
                'serial' => $prefix.str_pad((string) $next, 4, '0', STR_PAD_LEFT),
                'verify_code' => CheckCode::generate(fn (string $code) => static::withoutBranchScope()->where('verify_code', $code)->exists()),
                'details' => array_filter($details, fn ($v) => $v !== null && $v !== ''),
                'issued_by' => auth()->guard('web')->id(), // a parent printing a card is no one in staff
                'issued_at' => now(),
            ] + $more);
        });
    }

    /**
     * A report card's entry: made the first time the card is drawn, the same
     * on every reprint, so printing a class twice does not fill the register.
     */
    public static function forCard(TermResult $result): self
    {
        $find = fn () => static::withoutBranchScope()->where('term_result_id', $result->id)->first();
        if ($found = $find()) {
            return $found;
        }
        $enrollment = $result->enrollment;
        try {
            return static::issue(self::REPORT_CARD, $enrollment->student, [
                __('Student') => $enrollment->student->full_name,
                __('Matricule') => $enrollment->student->student_id,
                __('Class') => $enrollment->classSection?->name,
                __('Term') => $result->term?->name,
                __('Academic Year') => $enrollment->academicSession?->name,
            ], ['term_result_id' => $result->id]);
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            return $find(); // printed at the same moment elsewhere
        }
    }

    public function verifyUrl(): string
    {
        return route('document.verify', $this->verify_code);
    }

    public function verifyCodeForPrint(): string
    {
        return CheckCode::forPrint($this->verify_code);
    }

    public function student()
    {
        return $this->belongsTo(Student::class);
    }

    public function termResult()
    {
        return $this->belongsTo(TermResult::class);
    }

    public function issuedBy()
    {
        return $this->belongsTo(User::class, 'issued_by');
    }
}
