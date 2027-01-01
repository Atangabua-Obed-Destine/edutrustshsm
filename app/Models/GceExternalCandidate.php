<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;

/**
 * Somebody from outside who registers for the GCE at a school that is an
 * approved centre. Not a pupil: kept apart from students on purpose, so no
 * class list, pupil count, fee, report card, parent message or statistic can
 * ever take them in. The same person may come back in later years.
 */
class GceExternalCandidate extends Model
{
    use Auditable, BelongsToBranch;

    /** The papers a centre asks an outside candidate for. key => shown */
    public const DOCUMENTS = [
        'birth_certificate' => 'Birth certificate',
        'id_card' => 'National identity card (copy)',
        'photos' => 'Passport photos',
        'prior_results' => 'Earlier GCE result slips',
        'form_g3' => 'Form G3, franked',
    ];

    protected $fillable = [
        'branch_id', 'last_name', 'first_name', 'other_names', 'gender', 'date_of_birth',
        'place_of_birth', 'id_card_number', 'phone', 'photo', 'documents', 'notes', 'created_by',
    ];

    protected function casts(): array
    {
        return ['date_of_birth' => 'date', 'documents' => 'array'];
    }

    /** An ID card number as it is kept and compared: no spaces, dots or dashes, capitals. */
    public static function cleanIdCard(?string $number): ?string
    {
        $clean = strtoupper((string) preg_replace('/[\s.\-\/]+/u', '', (string) $number));

        return $clean === '' ? null : $clean;
    }

    public function entries() { return $this->hasMany(GceCandidate::class); }
    public function priorResults() { return $this->hasMany(GcePriorResult::class)->orderBy('exam_year')->orderBy('subject'); }

    public function getFullNameAttribute(): string
    {
        return trim($this->last_name.' '.$this->first_name.' '.($this->other_names ?? ''));
    }

    /** @return array<int, string> the keys of the papers not yet brought */
    public function missingDocuments(): array
    {
        $have = array_keys(array_filter((array) $this->documents));

        return array_values(array_diff(array_keys(self::DOCUMENTS), $have));
    }

    /**
     * Someone already on file: the same identity card, or the same names and
     * date of birth. Offered rather than creating the person twice.
     */
    public static function sameAs(?string $idCard, ?string $lastName, ?string $firstName, ?string $born, ?int $except = null): ?self
    {
        $idCard = (string) self::cleanIdCard($idCard);

        return static::query()
            ->when($except, fn ($q) => $q->whereKeyNot($except))
            ->where(function ($q) use ($idCard, $lastName, $firstName, $born) {
                if ($idCard !== '') {
                    $q->orWhere('id_card_number', $idCard);
                }
                if ($lastName && $firstName && $born) {
                    $q->orWhere(fn ($w) => $w->whereRaw('LOWER(last_name) = ?', [mb_strtolower(trim($lastName))])
                        ->whereRaw('LOWER(first_name) = ?', [mb_strtolower(trim($firstName))])
                        ->whereDate('date_of_birth', $born));
                }
            })
            ->when($idCard === '' && ! ($lastName && $firstName && $born), fn ($q) => $q->whereRaw('1 = 0'))
            ->first();
    }
}
