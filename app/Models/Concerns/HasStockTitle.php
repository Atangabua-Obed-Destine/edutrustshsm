<?php

namespace App\Models\Concerns;

use App\Support\StockName;

/** Its `title` may be one EduTrust gave: said in the reader's language (App\Support\StockName). */
trait HasStockTitle
{
    public function getTitleAttribute(?string $value): ?string
    {
        return StockName::show($value);
    }

    public function setTitleAttribute(?string $value): void
    {
        $this->attributes['title'] = StockName::keep($value);
    }
}
