<?php

namespace App\Models\Concerns;

use App\Support\StockName;

/** Its `name` may be one EduTrust gave: said in the reader's language (App\Support\StockName). */
trait HasStockName
{
    public function getNameAttribute(?string $value): ?string
    {
        return StockName::show($value);
    }

    public function setNameAttribute(?string $value): void
    {
        $this->attributes['name'] = StockName::keep($value);
    }
}
