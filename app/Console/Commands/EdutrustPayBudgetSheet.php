<?php

namespace App\Console\Commands;

use App\Models\EdutrustPayOutbox;
use App\Services\EdutrustPay\BudgetSheetExporter;
use App\Services\EdutrustPay\OutboxService;
use EdutrustPay\Contract\BudgetSheet;

/**
 * Sends each branch's budget sheet as it stood at the end of each month. A month
 * no budget covers is skipped and said so, rather than sent as an empty sheet.
 */
class EdutrustPayBudgetSheet extends EdutrustPayMonths
{
    protected $signature = 'edutrustpay:budget-sheet
        {period? : Calendar month YYYY-MM. Defaults to last month.}
        {--months= : At least the last N complete months. Every month already sent, this school year and the last are looked at too}
        {--branch= : Only this branch id}
        {--to-date : Also the month in progress, up to today, refiled as it changes}
        {--allow-empty : Send a month even when the records it was first made from are gone}
        {--dry-run : Build the sheets without queueing anything}
        {--send : Attempt delivery immediately rather than waiting for the flush}';

    protected $description = 'Queue each branch\'s budget sheet at the end of each month for the EdutrustPay console.';

    /** One for the whole run: the daybook of a month is read once, however many sheets add it up. */
    private ?BudgetSheetExporter $exporter = null;

    public function handle(OutboxService $outbox): int
    {
        $this->exporter = null;

        return parent::handle($outbox);
    }

    protected function kind(): string
    {
        return 'budget_sheet';
    }

    protected function document(int $branchId, string $period): ?array
    {
        return ($this->exporter ??= app(BudgetSheetExporter::class))->document($branchId, $period);
    }

    protected function changed(EdutrustPayOutbox $sent, array $document): bool
    {
        return BudgetSheet::changed($sent->payload, $document);
    }

    protected function errorsIn(array $document): array
    {
        return BudgetSheet::errors($document);
    }

    protected function headings(): array
    {
        return ['Budget', 'Lines'];
    }

    protected function figures(array $document): array
    {
        return [$document['budget']['title'], count($document['lines'])];
    }

    protected function sayNone(): string
    {
        return 'no budget covers';
    }
}
