<?php

namespace App\Console\Commands;

use App\Models\Branch;
use App\Models\EdutrustPayRun;
use App\Services\EdutrustPay\BudgetSheetExporter;
use App\Services\EdutrustPay\CannotSend;
use App\Services\EdutrustPay\ConnectionCheck;
use App\Services\EdutrustPay\DaybookExporter;
use App\Services\EdutrustPay\OutboxService;
use App\Services\EdutrustPay\PeriodReportBuilder;
use App\Services\EdutrustPay\ReportParts;
use App\Services\EdutrustPay\RunLog;
use App\Services\EdutrustPay\SchedulerPulse;
use App\Services\EdutrustPay\SettingsResolver;
use App\Support\Refusal;
use Carbon\Carbon;
use EdutrustPay\Contract\BudgetSheet;
use EdutrustPay\Contract\Canonical;
use EdutrustPay\Contract\ContractVersion;
use EdutrustPay\Contract\Daybook;
use EdutrustPay\Contract\Signer;
use EdutrustPay\Contract\Validator;
use Illuminate\Console\Command;
use Throwable;

/**
 * Checks that this school can report, before anyone waits for a month end to
 * find out that it cannot.
 *
 * In the order things fail in practice: the signature itself, the settings and
 * the key, whether anything sends on its own, then every part of the report,
 * the daybook and the budget sheet, each really built for a month. Nothing is
 * queued and no figure leaves: the console only receives a check-in, which is
 * the one way to know whether a key still works.
 */
class EdutrustPayDoctor extends Command
{
    protected $signature = 'edutrustpay:doctor
        {period? : Month to try, YYYY-MM. Defaults to last month}
        {--offline : Do not contact the console}';

    protected $description = 'Check that this school can report: the key, the connection, the scheduler and each part of the report. Sends no report.';

    private int $problems = 0;

    public function handle(SettingsResolver $resolver, OutboxService $outbox): int
    {
        // The same command object may run twice in one process.
        $this->problems = 0;
        $period = $this->argument('period') ?: Carbon::now()->startOfMonth()->subMonth()->format('Y-m');

        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period)) {
            $this->error("$period is not a month. Write it as YYYY-MM, for example 2026-09.");

            return self::FAILURE;
        }

        $this->line('<options=bold>EdutrustPay reporting check</>, contract '.ContractVersion::CURRENT);
        $this->checkContract();
        $this->checkSignatures();
        $this->checkScheduler();

        $settings = Branch::orderBy('id')->get()->mapWithKeys(fn (Branch $b) => [$b->id => [$b, $resolver->forBranch((int) $b->id)]]);

        if ($settings->every(fn (array $s) => $s[1] === null)) {
            $this->bad('Settings', 'no branch has a console address, an institution reference, a key id and a secret. Fill them in under Settings, EdutrustPay Reporting.');
        }

        foreach ($settings as $branchId => [$branch, $found]) {
            $this->newLine();
            $this->line("<options=bold>{$branch->name}</>");

            if ($found === null) {
                $this->note('not connected to a console: nothing is sent for it.');

                continue;
            }

            $this->good('Settings', 'complete, from '.($found['source'] === 'env' ? 'the .env file' : 'the settings page').'. Console: '.$found['endpoint']);

            if (! $found['enabled']) {
                $this->warnOf('Settings', 'sending is switched off for this branch. Tick "Send reports for this branch" to start.');
            }

            if (! $this->option('offline')) {
                $this->checkConnection($found);
            }

            $this->checkReport((int) $branchId, $period);
            $this->checkDaybook((int) $branchId, $period);
            $this->checkBudgetSheet((int) $branchId, $period);
            $this->checkLastRuns((int) $branchId, $outbox);
        }

        $this->newLine();

        if ($this->problems > 0) {
            $this->error($this->problems.' problem(s) to put right.');

            return self::FAILURE;
        }

        $this->info('All good. Nothing was queued or sent'.($this->option('offline') ? '.' : ', apart from a check-in.'));

        return self::SUCCESS;
    }

    /**
     * Composer links the contract that comes with this system into vendor. Where
     * the folder was once copied from another computer it is no link, and an
     * update leaves the old one in place.
     */
    private function checkContract(): void
    {
        $came = preg_match("/CURRENT = '([\d.]+)'/", (string) @file_get_contents(base_path('packages/reporting-contract/src/ContractVersion.php')), $found) ? $found[1] : null;

        if ($came !== null && $came !== ContractVersion::CURRENT) {
            $this->bad('Contract', "this update came with contract $came, and ".ContractVersion::CURRENT.' is still in use. Delete the folder vendor/edutrustpay and run composer install again.');
        }
    }

    /**
     * Sign the contract's published examples here. If the way this computer
     * writes a document has drifted by one byte, every report is refused as a
     * bad signature, and everybody looks for a fault in the key.
     */
    private function checkSignatures(): void
    {
        $folder = base_path('packages/reporting-contract/fixtures');
        $names = array_keys((array) json_decode((string) @file_get_contents($folder.'/index.json'), true));
        $signed = 0;
        $wrong = [];

        foreach ($names as $name) {
            $example = json_decode((string) @file_get_contents("$folder/$name.json"), true);

            if (! isset($example['canonical_json'], $example['signing']['signature'])) {
                continue;
            }

            $signed++;
            $again = Canonical::encode(Canonical::decode($example['canonical_json']));

            if (Signer::signRaw($again, $example['signing']['timestamp'], $example['signing']['secret']) !== $example['signing']['signature']) {
                $wrong[] = $name;
            }
        }

        match (true) {
            $signed === 0 => $this->bad('Signature', 'the examples of the reporting contract are missing (packages/reporting-contract/fixtures).'),
            $wrong !== [] => $this->bad('Signature', 'this computer signs differently from the console: '.implode(', ', $wrong).'. Update both to the same version.'),
            default => $this->good('Signature', $signed.' published examples give the same signature here.'),
        };
    }

    private function checkScheduler(): void
    {
        $sending = SchedulerPulse::reporting();

        if ($sending['state'] === 'running') {
            $this->good('Scheduler', ($sending['by'] === 'tasks' ? 'each reporting job is started by its own task' : 'running').', last seen '.$sending['seen']->diffForHumans().'.');

            return;
        }

        [$what, $after] = $sending['by'] === 'tasks' ? ['the hourly delivery', 'an hour'] : ['the scheduler', 'a minute'];

        $this->bad('Scheduler', match ($sending['state']) {
            'once' => "not known yet: $what was started ".$sending['seen']->diffForHumans().", perhaps by hand. If this computer starts it by itself, check again in $after. If not, reports only go when someone sends them. ",
            'stopped' => 'it stopped: last seen '.$sending['seen']->diffForHumans().'. Reports only go when someone presses "Send reports now". ',
            default => 'nothing on this computer starts the reports. Reports only go when someone presses "Send reports now". ',
        }.'To start it once and for all:');
        $this->note(SchedulerPulse::setup()['command']);
    }

    private function checkConnection(array $settings): void
    {
        $answer = ConnectionCheck::run($settings, ConnectionCheck::FROM_THE_DOCTOR);

        match (true) {
            $answer['ok'] => $this->good('Key', $answer['message']),
            // The outbox exists because the internet here comes and goes.
            ! $answer['reached'] => $this->warnOf('Connection', $answer['message']),
            default => $this->bad('Key', $answer['message']),
        };
    }

    private function checkReport(int $branchId, string $period): void
    {
        try {
            $builder = app(PeriodReportBuilder::class);
            $report = $builder->build($branchId, $period);
            $errors = app(Validator::class)->validate($report)['errors'];
        } catch (Throwable $e) {
            $this->bad('Monthly report', "$period could not be built: ".Refusal::says($e));

            return;
        }

        $errors === []
            ? $this->good('Monthly report', "$period builds and follows the console's rules. In it:")
            : $this->bad('Monthly report', "$period does not follow the console's rules: ".implode('; ', array_slice($errors, 0, 3)));

        $leftOut = $builder->leftOut();

        foreach (ReportParts::ALL as $part) {
            $this->line(isset($leftOut[$part])
                ? '      <fg=gray>-</> '.ReportParts::label($part).': <fg=gray>not sent.</> '.$leftOut[$part]
                : '      <fg=green>+</> '.ReportParts::label($part));
        }
    }

    private function checkDaybook(int $branchId, string $period): void
    {
        try {
            $daybook = app(DaybookExporter::class)->document($branchId, $period);
            $errors = Daybook::errors($daybook);
        } catch (Throwable $e) {
            $this->bad('Daybook', "$period could not be built: ".Refusal::says($e));

            return;
        }

        $errors === []
            ? $this->good('Daybook', $period.': '.count($daybook['lines']).' line(s), '.$daybook['money_in'].' in and '.$daybook['money_out'].' out.')
            : $this->bad('Daybook', "$period does not follow the console's rules: ".implode('; ', array_slice($errors, 0, 3)));
    }

    private function checkBudgetSheet(int $branchId, string $period): void
    {
        try {
            $sheet = app(BudgetSheetExporter::class)->document($branchId, $period);
            $errors = $sheet === null ? [] : BudgetSheet::errors($sheet);
        } catch (CannotSend $e) {
            $this->warnOf('Budget sheet', $e->getMessage());

            return;
        } catch (Throwable $e) {
            $this->bad('Budget sheet', "$period could not be built: ".Refusal::says($e));

            return;
        }

        match (true) {
            $sheet === null => $this->warnOf('Budget sheet', "no school budget covers $period, so none is sent."),
            $errors !== [] => $this->bad('Budget sheet', "$period does not follow the console's rules: ".implode('; ', array_slice($errors, 0, 3))),
            default => $this->good('Budget sheet', $period.': '.count($sheet['lines']).' line(s) of "'.$sheet['budget']['title'].'".'),
        };
    }

    /** What the last nights did, and what the console refused. */
    private function checkLastRuns(int $branchId, OutboxService $outbox): void
    {
        foreach (EdutrustPayRun::where('branch_id', $branchId)->where('ok', false)->get() as $run) {
            $this->bad('Last run', RunLog::JOBS[$run->job].' has not worked since '.($run->failed_since ?? $run->updated_at)->format('d/m/Y H:i').'. '.RunLog::inWords($run));
        }

        $refused = $outbox->problems($branchId);

        $refused->isEmpty()
            ? $this->good('Deliveries', 'nothing is refused by the console.')
            : $this->bad('Deliveries', $refused->count().' item(s) refused by the console. The settings page says why.');
    }

    private function good(string $label, string $message): void
    {
        $this->line(sprintf('  <fg=green>✓</> <options=bold>%-15s</> %s', $label, $message));
    }

    private function warnOf(string $label, string $message): void
    {
        $this->line(sprintf('  <fg=yellow>!</> <options=bold>%-15s</> %s', $label, $message));
    }

    private function bad(string $label, string $message): void
    {
        $this->problems++;
        $this->line(sprintf('  <fg=red>✗</> <options=bold>%-15s</> %s', $label, $message));
    }

    private function note(string $message): void
    {
        $this->line('      '.$message);
    }
}
