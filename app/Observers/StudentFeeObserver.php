<?php

namespace App\Observers;

use App\Models\StudentFee;
use App\Services\Accounting\FeeAccrual;

/**
 * Fees on accrual: keep each fee's billing (Dr 411 / Cr fee income) equal to
 * what the fee record says, whenever the fee is created, changed (amount,
 * discount, waiver, fine, category, pupil, a receipt from the old system) or
 * removed. Does nothing while accrual is off. sync() is derived and
 * idempotent, so running it on every save costs a lookup when nothing changed.
 */
class StudentFeeObserver
{
    public function __construct(private FeeAccrual $accrual)
    {
    }

    public function saved(StudentFee $fee): void
    {
        $this->accrual->syncQuietly($fee);
    }

    public function deleted(StudentFee $fee): void
    {
        $this->accrual->syncQuietly((int) $fee->getKey());
    }
}
