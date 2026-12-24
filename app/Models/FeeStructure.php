<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use Illuminate\Database\Eloquent\Model;

class FeeStructure extends Model
{
    use Auditable, BelongsToBranch;

    protected $fillable = [
        'branch_id',
        'academic_session_id', 'fee_category_id', 'form_id',
        'stream_id', 'amount', 'instalments',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'instalments' => 'array',
        ];
    }

    public function academicSession()
    {
        return $this->belongsTo(AcademicSession::class);
    }

    public function feeCategory()
    {
        return $this->belongsTo(FeeCategory::class);
    }

    public function form()
    {
        return $this->belongsTo(Form::class);
    }

    public function stream()
    {
        return $this->belongsTo(Stream::class);
    }

    /**
     * The bills made from this price: the pupils of the class this year, less
     * those whose stream has a price of its own.
     */
    public function billedFees()
    {
        $ownPrice = static::where('academic_session_id', $this->academic_session_id)->where('form_id', $this->form_id)
            ->where('fee_category_id', $this->fee_category_id)->whereNotNull('stream_id')->pluck('stream_id');

        return StudentFee::where('fee_category_id', $this->fee_category_id)
            ->whereHas('enrollment', fn ($q) => $q
                ->where('academic_session_id', $this->academic_session_id)
                ->whereIn('student_enrollments.status', StudentEnrollment::YEAR_ROLL_STATUSES)
                ->whereHas('classSection', fn ($c) => $c->where('form_id', $this->form_id))
                ->when($this->stream_id,
                    fn ($q) => $q->where('stream_id', $this->stream_id),
                    fn ($q) => $q->where(fn ($q) => $q->whereNull('stream_id')->orWhereNotIn('stream_id', $ownPrice))));
    }

    /**
     * The prices the class was billed that are not this one, and to how many
     * pupils. A price that changed, or one agreed with a family.
     *
     * @return \Illuminate\Support\Collection<int, array{price: float, pupils: int}>
     */
    public function billedAnotherPrice()
    {
        return $this->billedAt()->reject(fn ($row) => $row['price'] === (float) $this->amount)->values();
    }

    /** @return \Illuminate\Support\Collection<int, array{price: float, pupils: int}> */
    public function billedAt()
    {
        return $this->billedFees()->toBase()->selectRaw('original_amount as price, COUNT(*) as pupils')
            ->groupBy('original_amount')->orderByDesc('pupils')->get()
            ->map(fn ($row) => ['price' => (float) $row->price, 'pupils' => (int) $row->pupils]);
    }

    /** @return list<float> what this price was, now and before each change */
    public function pricesItHad(): array
    {
        return AuditLog::where('model_type', static::class)->where('model_id', $this->id)->where('action', 'updated')->get()
            ->map(fn (AuditLog $log) => $log->old_values['amount'] ?? null)->reject(fn ($price) => $price === null)
            ->push($this->amount)->map(fn ($price) => (float) $price)->unique()->values()->all();
    }

    public function breakdowns()
    {
        return $this->hasMany(FeeBreakdown::class)->orderBy('sort_order');
    }
}
