<?php

use App\Services\DepreciationService;
use Illuminate\Database\Migrations\Migration;

/**
 * Assets registered before months were marked have pending rows dated before
 * the first fiscal year: "Post due" refused them once a month, for ever, and
 * the asset's opening entry carried none of that earlier depreciation. Mark
 * them as charged in the old books. Posted rows are not touched. Data only.
 */
return new class extends Migration
{
    public function up(): void
    {
        DepreciationService::reflagBeforeBooks();
    }

    public function down(): void
    {
        // The marks follow from the fiscal years; nothing to undo.
    }
};
