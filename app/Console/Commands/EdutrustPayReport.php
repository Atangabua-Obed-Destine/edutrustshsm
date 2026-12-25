<?php

namespace App\Console\Commands;

use App\Models\Branch;
use App\Models\EdutrustPayOutbox;
use App\Services\EdutrustPay\PeriodReportBuilder;
use App\Services\EdutrustPay\RefilingRule;
use App\Services\EdutrustPay\ReportParts;
use EdutrustPay\Contract\Money;
use EdutrustPay\Contract\Validator;

/**
 * Builds each branch's monthly report and queues it for delivery.
 *
 * One report per branch, because a branch is a separate school with its own
 * credentials on the platform. Reporting them together would combine separate
 * schools' money into a figure that describes neither.
 */
class EdutrustPayReport extends EdutrustPayMonths
{
    protected $signature = 'edutrustpay:report
        {period? : Calendar month YYYY-MM. Defaults to last month.}
        {--branch= : Only this branch id}
        {--months= : At least the last N complete months. Every month already sent, this school year and the last are looked at too}
        {--sequence= : Force a sequence. Normally worked out: unchanged months are skipped, changed ones refiled}
        {--status= : Force provisional or final}
        {--to-date : Also the month in progress, up to today, filed provisional and refiled as it changes}
        {--allow-empty : Send a month even when the records it was first made from are gone}
        {--dry-run : Build and show the figures without queueing}
        {--send : Attempt delivery immediately}';

    protected $description = 'Build the monthly EdutrustPay report for each branch and queue it.';

    /** @var array<int, array{string, string, array<string, string>}> branch, last month built, part => why not */
    private array $missing = [];

    protected function kind(): string
    {
        return 'report';
    }

    protected function document(int $branchId, string $period): ?array
    {
        $builder = app(PeriodReportBuilder::class);
        $report = $builder->build($branchId, $period, 1, $this->option('status') ?: null);
        $this->missing[$branchId] = [Branch::find($branchId)->name, $period, $builder->leftOut()];

        return $report;
    }

    protected function changed(EdutrustPayOutbox $sent, array $document): bool
    {
        if (RefilingRule::applies($sent->payload, $document, $sent->built_with)) {
            return true;
        }

        // Compared in full once under these rules, and found the same.
        if ($sent->built_with !== PeriodReportBuilder::RULES && ! $this->option('dry-run')) {
            $sent->update(['built_with' => PeriodReportBuilder::RULES]);
        }

        return false;
    }

    protected function errorsIn(array $document): array
    {
        return app(Validator::class)->validate($document)['errors'];
    }

    protected function headings(): array
    {
        return ['Status', 'Students', 'Billed', 'Collected', 'Rate', 'Income', 'Spending'];
    }

    protected function figures(array $document): array
    {
        $fees = $document['operational'] ?? [];
        $books = $document['financial'] ?? [];

        return [
            $document['status'],
            $fees['enrolment'] ?? '—',
            isset($fees['expected_fees']) ? $this->amount($fees['expected_fees']) : '—',
            isset($fees['collected']) ? $this->amount($fees['collected']) : '—',
            isset($fees['collection_rate']) ? round((float) $fees['collection_rate'] * 100).'%' : '—',
            isset($books['income_by_group']) ? $this->total($books['income_by_group']) : '—',
            isset($books['expenditure_by_group']) ? $this->total($books['expenditure_by_group']) : '—',
        ];
    }

    protected function afterwards(): void
    {
        $this->reportWhatIsMissing($this->missing);
        // The hourly delivery runs this again for the next branch, in one process.
        $this->missing = [];
    }

    private function amount(string $value): string
    {
        return number_format((float) Money::of($value)->value(), 0, '.', ' ');
    }

    /** @param  object  $groups  group => Money, as the contract's builder keeps them */
    private function total(object $groups): string
    {
        return $this->amount(Money::sum(array_values((array) $groups))->value());
    }

    /**
     * Say plainly what is not being reported and why, for the last month built.
     *
     * Somebody looking at the console will see "doesn't send this" against these
     * and should be able to find out why from this end without guessing.
     *
     * @param  array<int, array{string, string, array<string, string>}>  $missing  branch, month, part => reason
     */
    private function reportWhatIsMissing(array $missing): void
    {
        foreach ($missing as [$branch, $period, $parts]) {
            if ($parts === []) {
                continue;
            }

            $this->newLine();
            $this->line("<comment>Not in {$branch}'s report for $period:</comment> the console shows \"doesn't send this\", never zero.");

            foreach ($parts as $part => $why) {
                $this->line('  '.ReportParts::label($part).': '.$why);
            }
        }
    }
}
