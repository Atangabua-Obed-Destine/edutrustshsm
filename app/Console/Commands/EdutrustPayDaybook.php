<?php

namespace App\Console\Commands;

use App\Models\EdutrustPayOutbox;
use App\Services\EdutrustPay\DaybookExporter;
use EdutrustPay\Contract\Daybook;

/**
 * Sends each branch's daybook to the console, separately from the monthly report
 * so that a large daybook failing can never hold the report back.
 *
 * Unchanged months are skipped, and a month that has changed is filed again at the
 * next sequence, where the console keeps both versions.
 */
class EdutrustPayDaybook extends EdutrustPayMonths
{
    protected $signature = 'edutrustpay:daybook
        {period? : Calendar month YYYY-MM. Defaults to last month.}
        {--months= : At least the last N complete months. Every month already sent, this school year and the last are looked at too}
        {--branch= : Only this branch id}
        {--to-date : Also the month in progress, up to today, filed provisional and refiled as it changes}
        {--allow-empty : Send a month even when the records it was first made from are gone}
        {--dry-run : Build and count the lines without queueing anything}
        {--send : Attempt delivery immediately rather than waiting for the flush}';

    protected $description = 'Queue each branch\'s daybook for the EdutrustPay console. These lines name people.';

    protected function kind(): string
    {
        return 'daybook';
    }

    protected function document(int $branchId, string $period): ?array
    {
        return app(DaybookExporter::class)->document($branchId, $period);
    }

    protected function changed(EdutrustPayOutbox $sent, array $document): bool
    {
        return Daybook::changed($sent->payload, $document);
    }

    protected function errorsIn(array $document): array
    {
        return Daybook::errors($document);
    }

    protected function headings(): array
    {
        return ['Lines', 'Money in', 'Money out'];
    }

    protected function figures(array $document): array
    {
        return [count($document['lines']), $document['money_in'], $document['money_out']];
    }
}
