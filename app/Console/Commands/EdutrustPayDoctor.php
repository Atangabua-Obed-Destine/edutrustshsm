<?php

namespace App\Console\Commands;

use App\Models\Branch;
use App\Models\EdutrustPayOutbox;
use App\Models\EdutrustPaySetting;
use App\Services\EdutrustPay\BudgetSheetExporter;
use App\Services\EdutrustPay\DaybookExporter;
use App\Services\EdutrustPay\PeriodReportBuilder;
use App\Services\EdutrustPay\SchedulerPulse;
use App\Services\EdutrustPay\SettingsResolver;
use App\Support\Refusal;
use App\Support\WindowsInstaller;
use Carbon\Carbon;
use EdutrustPay\Contract\Canonical;
use EdutrustPay\Contract\Capability;
use EdutrustPay\Contract\ContractVersion;
use EdutrustPay\Contract\Signer;
use EdutrustPay\Contract\Validator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

/**
 * Says, in plain words, whether this school will report to its body's console,
 * before anyone waits for month end to find out it does not.
 *
 * Mirrors paxhitestbed's edutrustpay:doctor, checked in the order things fail
 * in practice at a school:
 *
 *   1. The contract itself: the shared package re-signs its published vectors
 *      here, so a serialisation drift reads as one line, not as a key problem.
 *   2. The settings: switched on, endpoint, reference, key id and secret (the
 *      secret is never printed), and where they came from.
 *   3. What the month's report, daybook and budget sheet would hold, as counts.
 *   4. The scheduler: nothing goes out on its own without it, and nothing fails
 *      loudly either. The setup line for this computer is printed when it is off.
 *   5. The outbox: what is waiting, what was refused, when each kind last got through.
 *   6. The endpoint and the credentials, last, because the network is the one
 *      thing at a school that fixes itself by waiting (skipped with --offline).
 *
 * Exits non-zero when something blocks reporting. A warning ("!") is worth
 * reading but does not stop the reports.
 */
class EdutrustPayDoctor extends Command
{
    protected $signature = 'edutrustpay:doctor
        {period? : Month to test against, YYYY-MM. Defaults to last month.}
        {--branch= : Only this branch id}
        {--offline : Do not contact the console (no reachability or credential check)}';

    protected $description = 'Say whether this school will report to EdutrustPay, and what blocks it.';

    /** Seconds to wait for the console. Short: a school line is slow or dead, rarely in between. */
    private const TIMEOUT = 8;

    private int $problems = 0;

    public function handle(SettingsResolver $resolver, PeriodReportBuilder $builder, Validator $validator): int
    {
        $period = (string) ($this->argument('period') ?: Carbon::now()->subMonthNoOverflow()->format('Y-m'));

        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period)) {
            $this->error('The month must be written YYYY-MM, for example 2026-11.');

            return self::FAILURE;
        }

        $this->line('<options=bold>EdutrustPay check</> for '.$period.' (contract v'.ContractVersion::CURRENT.')');
        $this->newLine();

        $this->checkContractVectors();
        $this->checkCapabilities();

        $branches = $this->branches();

        if ($branches->isEmpty()) {
            $this->problem('School', 'No branch found in the database. Create the school first (edutrust:install).');
        }

        $reporting = [];

        foreach ($branches as $branch) {
            $this->newLine();
            $this->line('<options=bold>'.$branch->name.'</> (branch '.$branch->id.')');

            $settings = $this->checkSettings($resolver, (int) $branch->id);

            if ($settings !== null) {
                $this->checkContents($builder, $validator, (int) $branch->id, $period);
                $reporting[] = $settings;
            }

            $this->checkOutbox((int) $branch->id);
        }

        $this->newLine();
        $this->checkScheduler();

        foreach ($reporting as $settings) {
            if ($this->option('offline')) {
                $this->note('Console not contacted (--offline).');
                break;
            }
            $this->checkEndpoint($settings);
        }

        $this->newLine();

        if ($this->problems === 0) {
            $this->info('All checks passed. This school will report.');

            return self::SUCCESS;
        }

        $this->error($this->problems.' problem(s) found. This school will not report correctly until they are fixed.');

        return self::FAILURE;
    }

    /**
     * @return \Illuminate\Support\Collection<int, Branch>
     */
    private function branches()
    {
        return Branch::query()
            ->when($this->option('branch'), fn ($q) => $q->whereKey((int) $this->option('branch')))
            ->orderBy('id')
            ->get();
    }

    /** Re-sign the published fixtures here and compare with their pinned signatures. */
    private function checkContractVectors(): void
    {
        // Beside the package's own code, wherever composer put it.
        $dir = dirname((new \ReflectionClass(Canonical::class))->getFileName(), 2).'/fixtures';

        if (! is_file($dir.'/index.json')) {
            $this->problem('Contract', 'The reporting-contract package is not installed (composer install).');

            return;
        }

        $index = json_decode((string) file_get_contents($dir.'/index.json'), true) ?: [];
        $drifted = [];

        foreach (array_keys($index) as $name) {
            $fixture = json_decode((string) @file_get_contents($dir.'/'.$name.'.json'), true);

            if (! is_array($fixture) || ! isset($fixture['canonical_json'], $fixture['signing'])) {
                $drifted[] = $name;

                continue;
            }

            // From the decoded payload, so this really exercises this codebase's serialisation.
            $again = Canonical::encode(Canonical::decode($fixture['canonical_json']));

            if (Signer::signRaw($again, $fixture['signing']['timestamp'], $fixture['signing']['secret']) !== $fixture['signing']['signature']) {
                $drifted[] = $name;
            }
        }

        $drifted === []
            ? $this->ok('Contract', count($index).' published examples sign the same here')
            : $this->problem('Contract', 'Serialisation has drifted, every report would be refused as a bad signature: '.implode(', ', $drifted));
    }

    private function checkCapabilities(): void
    {
        $declared = (array) config('edutrustpay.capabilities', []);
        $unknown = array_diff($declared, Capability::all());

        if ($unknown !== []) {
            $this->problem('Capabilities', 'Not known to the contract: '.implode(', ', $unknown));

            return;
        }

        $this->ok('Capabilities', 'sends '.(implode(', ', $declared) ?: 'nothing'));
        $this->note('does not send: '.(implode(', ', array_diff(Capability::all(), $declared)) ?: 'nothing'));
    }

    /**
     * @return array<string, mixed>|null the settings when this branch reports
     */
    private function checkSettings(SettingsResolver $resolver, int $branchId): ?array
    {
        $settings = $resolver->forBranch($branchId);

        if ($settings === null) {
            $row = EdutrustPaySetting::where('branch_id', $branchId)->first();

            if ($row?->secretIsLocked()) {
                // A restored backup or a moved school: the secret was saved with another APP_KEY.
                $this->problem('Settings', 'A secret is saved, but this computer\'s APP_KEY cannot open it (the database came from another computer, or APP_KEY changed). Copy APP_KEY from the old .env, or paste the secret again under System Settings, EdutrustPay Reporting.');
            } elseif ($row) {
                $missing = collect(['endpoint' => 'console address', 'institution_ref' => 'institution reference', 'key_id' => 'key id'])
                    ->filter(fn ($label, $field) => blank($row->{$field}))
                    ->values()
                    ->when(! $row->hasSecret(), fn ($list) => $list->push('secret'));
                $this->problem('Settings', 'Incomplete, missing: '.$missing->implode(', ').'. Fill them in under System Settings, EdutrustPay Reporting.');
            } else {
                $this->problem('Settings', 'No console address, institution reference, key id and secret. Paste them under System Settings, EdutrustPay Reporting.');
            }

            return null;
        }

        $from = $settings['source'] === 'env' ? 'the .env file' : 'the settings screen';

        if (! $settings['enabled']) {
            $this->problem('Switched on', 'No. Settings are present (from '.$from.') but "Send reports for this branch" is off, so nothing is sent.');
        } else {
            $this->ok('Switched on', 'yes (settings from '.$from.')');
        }

        $endpoint = trim($settings['endpoint']);

        if ($endpoint === '') {
            $this->problem('Endpoint', 'No console address.');
        } elseif (! filter_var($endpoint, FILTER_VALIDATE_URL)) {
            $this->problem('Endpoint', $endpoint.' is not a web address.');
        } elseif (! str_starts_with(strtolower($endpoint), 'https://')) {
            $this->caution('Endpoint', $endpoint.' is not https: the reports would cross the internet unprotected.');
        } else {
            $this->ok('Endpoint', $endpoint);
        }

        $this->ok('Institution', $settings['institution_ref']);
        $this->ok('Credentials', 'key id '.$settings['key_id'].', secret present (not shown)');

        return $settings['enabled'] && $endpoint !== '' && filter_var($endpoint, FILTER_VALIDATE_URL) ? $settings : null;
    }

    /** Builds the month here and says what it would hold, counts only. Nothing is queued. */
    private function checkContents(PeriodReportBuilder $builder, Validator $validator, int $branchId, string $period): void
    {
        try {
            $payload = $builder->build($branchId, $period);
        } catch (\Throwable $e) {
            $this->problem('Report', 'Could not be built for '.$period.': '.Refusal::says($e));

            return;
        }

        $result = $validator->validate($payload);

        if (! $result['valid']) {
            $this->problem('Report', 'Built but not valid: '.implode('; ', $result['errors']));

            return;
        }

        $operational = $payload['operational'] ?? [];
        $parts = [];

        if (isset($operational['enrolment'])) {
            $parts[] = $operational['enrolment'].' enrolled';
        }
        if (isset($operational['students']['total'])) {
            $parts[] = $operational['students']['total'].' students in '.count($operational['students']['by_class'] ?? []).' classes';
        }
        if (isset($operational['staff']['total'])) {
            $parts[] = $operational['staff']['total'].' staff';
        }
        if (isset($operational['fees_charged']['rows'])) {
            $parts[] = count($operational['fees_charged']['rows']).' fee lines charged';
        }
        if (isset($operational['fees']['rows'])) {
            $parts[] = count($operational['fees']['rows']).' fee position lines';
        }

        $this->ok('Report', sprintf(
            '%s, %s, sends %s (%d bytes)',
            $payload['status'],
            $parts === [] ? 'no figures yet' : implode(', ', $parts),
            implode(', ', $payload['capabilities']),
            strlen(Canonical::encode($payload))
        ));

        foreach ($result['warnings'] as $warning) {
            $this->note('the console will note ['.$warning['code'].'] '.$warning['message']);
        }

        try {
            $daybook = app(DaybookExporter::class)->document($branchId, $period);
            $this->ok('Daybook', count($daybook['lines'] ?? []).' money lines in '.$period);
        } catch (\Throwable $e) {
            $this->problem('Daybook', 'Could not be built for '.$period.': '.Refusal::says($e));
        }

        try {
            $sheet = app(BudgetSheetExporter::class)->document($branchId, $period);
            $sheet === null
                ? $this->note('Budget sheet: no budget covers '.$period.', so none is sent.')
                : $this->ok('Budget sheet', count($sheet['lines'] ?? []).' budget lines');
        } catch (\Throwable $e) {
            $this->problem('Budget sheet', 'Could not be built for '.$period.': '.Refusal::says($e));
        }
    }

    private function checkOutbox(int $branchId): void
    {
        $mine = fn () => EdutrustPayOutbox::query()->where('branch_id', $branchId);

        $waiting = $mine()->where('status', EdutrustPayOutbox::PENDING)->count();
        $failed = $mine()->where('status', EdutrustPayOutbox::FAILED)->count();
        $oldest = $mine()->where('status', EdutrustPayOutbox::PENDING)->min('created_at');

        if ($failed > 0) {
            $last = $mine()->where('status', EdutrustPayOutbox::FAILED)->latest('updated_at')->first();
            $this->problem('Outbox', sprintf(
                '%d refused and not retried (latest: %s %s, HTTP %s: %s). Fix the cause, then press "Send reports now".',
                $failed,
                $last->kind,
                $last->period ?? '',
                $last->last_status_code ?? 'none',
                mb_substr(trim((string) $last->last_response), 0, 160)
            ));
        } elseif ($waiting > 0 && $oldest && Carbon::parse($oldest)->lt(now()->subDays(2))) {
            $this->caution('Outbox', $waiting.' waiting, the oldest since '.Carbon::parse($oldest)->format('Y-m-d H:i').'. The console has not been reached for two days.');
        } else {
            $this->ok('Outbox', $waiting.' waiting, 0 refused');
        }

        $sent = $mine()->where('status', EdutrustPayOutbox::DELIVERED)
            ->selectRaw('kind, max(delivered_at) as last_sent')
            ->groupBy('kind')
            ->pluck('last_sent', 'kind');

        if ($sent->isEmpty()) {
            $this->note('Nothing has reached the console from this school yet.');

            return;
        }

        foreach (['report', 'daybook', 'budget_sheet', 'heartbeat'] as $kind) {
            $this->note(sprintf('last %-12s %s', str_replace('_', ' ', $kind), $sent[$kind] ?? 'never'));
        }
    }

    private function checkScheduler(): void
    {
        $state = SchedulerPulse::state();
        $seen = SchedulerPulse::lastSeen();

        if ($state === 'running') {
            $this->ok('Scheduler', 'running, last seen '.$seen->diffForHumans());

            return;
        }

        $this->problem('Scheduler', $state === 'never'
            ? 'has never run on this computer, so nothing is built or sent on its own.'
            : 'stopped: last seen '.$seen->copy()->setTimezone(config('app.timezone'))->format('Y-m-d H:i').'. Reports wait until it runs again.');

        $setup = SchedulerPulse::setup();

        if (WindowsInstaller::folder() !== null) {
            $this->note('Set up by the Windows installer. Run it again, as administrator, to put its task right:');
            $this->note('  '.$setup['command']);
        }

        $this->note('To run it every minute on Windows, in Command Prompt opened as administrator:');
        $this->note('  '.SchedulerPulse::windowsCommand());

        if (! $setup['windows']) {
            $this->note('On Linux, in the web server user\'s crontab:');
            $this->note('  '.$setup['command']);
        }
    }

    /**
     * Is the console there, and does it accept this key? A signed heartbeat
     * answers both; it carries no figures and tells the console the school is alive.
     *
     * @param  array<string, mixed>  $settings
     */
    private function checkEndpoint(array $settings): void
    {
        $endpoint = rtrim((string) $settings['endpoint'], '/');

        try {
            $contract = Http::timeout(self::TIMEOUT)->connectTimeout(self::TIMEOUT)->acceptJson()->get($endpoint.'/api/v1/contract');
        } catch (\Throwable $e) {
            // An outbox exists precisely because a school's line is not always up.
            $this->caution('Console', 'unreachable right now. Reports queue here and are sent when the line is back. Check this computer reaches the internet: '.mb_substr($e->getMessage(), 0, 160));

            return;
        }

        if ($contract->successful() && ($remote = (string) $contract->json('contract_version')) !== '') {
            // A console newer than the school is normal: what counts is that it still takes this school's version.
            $accepted = in_array(ContractVersion::CURRENT, (array) $contract->json('supported_versions', [$remote]), true);
            match (true) {
                $remote === ContractVersion::CURRENT => $this->ok('Console', 'reachable, speaks contract v'.$remote),
                $accepted => $this->ok('Console', 'reachable, takes this school\'s contract v'.ContractVersion::CURRENT.' (it speaks up to v'.$remote.')'),
                default => $this->caution('Console', 'speaks contract v'.$remote.' and no longer takes v'.ContractVersion::CURRENT.', which this school builds. Update EduTrust.'),
            };
        } else {
            $this->caution('Console', 'answered HTTP '.$contract->status().' at '.$endpoint.'/api/v1/contract. Is the address right?');
        }

        $body = json_encode(['note' => 'Check from edutrustpay:doctor.']);
        $timestamp = gmdate('Y-m-d\TH:i:s\Z');

        try {
            $response = Http::withHeaders([
                'X-Edutrust-Key-Id' => $settings['key_id'],
                'X-Edutrust-Timestamp' => $timestamp,
                'X-Edutrust-Signature' => Signer::signRaw($body, $timestamp, $settings['secret']),
                'Accept' => 'application/json',
            ])->withBody($body, 'application/json')
                ->timeout(self::TIMEOUT)
                ->connectTimeout(self::TIMEOUT)
                ->post($endpoint.'/api/v1/heartbeat');
        } catch (\Throwable $e) {
            $this->caution('Key', 'could not be checked: the console did not answer.');

            return;
        }

        if ($response->successful()) {
            $this->ok('Key', 'accepted by the console; a heartbeat was recorded');

            return;
        }

        if ($response->status() === 401) {
            // The console answers an unknown key and a bad signature the same way, on purpose.
            $this->problem('Key', 'REFUSED (401). The key id or secret is wrong, or was rotated or revoked. Ask the body for new ones and paste them under System Settings, EdutrustPay Reporting. Key id now: '.$settings['key_id']);

            return;
        }

        if ($response->status() === 403) {
            $this->problem('Key', 'REFUSED (403). The console knows this key but does not accept reports from it (institution suspended?). Ask the body.');

            return;
        }

        $this->caution('Key', 'unexpected answer HTTP '.$response->status().': '.mb_substr((string) $response->body(), 0, 160));
    }

    private function ok(string $label, string $message): void
    {
        $this->line(sprintf('  <fg=green>OK</> <options=bold>%-14s</> %s', $label, $message));
    }

    private function caution(string $label, string $message): void
    {
        $this->line(sprintf('  <fg=yellow>!!</> <options=bold>%-14s</> %s', $label, $message));
    }

    private function problem(string $label, string $message): void
    {
        $this->problems++;
        $this->line(sprintf('  <fg=red>NO</> <options=bold>%-14s</> %s', $label, $message));
    }

    private function note(string $message): void
    {
        $this->line('       '.$message);
    }
}
