<?php

namespace Tests\Feature\Admin;

use App\Models\Branch;
use App\Models\EdutrustPayOutbox;
use App\Models\EdutrustPaySetting;
use App\Services\EdutrustPay\SchedulerPulse;
use EdutrustPay\Contract\ContractVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * edutrustpay:doctor says whether the school will report, and exits non-zero
 * when something blocks it, without ever printing the secret.
 */
class EdutrustPayDoctorTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'a-test-secret-of-sufficient-length';

    private Branch $branch;

    /** @var array<string, ?string> what this computer's own marks held */
    private array $marksWere = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-11-07 10:00:00');
        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'ST JEROME', 'is_active' => true]);

        foreach ([SchedulerPulse::path(), SchedulerPulse::tasksPath()] as $file) {
            $this->marksWere[$file] = is_file($file) ? (string) file_get_contents($file) : null;
            @unlink($file);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->marksWere as $file => $held) {
            $held === null ? @unlink($file) : file_put_contents($file, $held);
        }

        parent::tearDown();
    }

    private function configure(bool $enabled = true): void
    {
        EdutrustPaySetting::create([
            'branch_id' => $this->branch->id,
            'enabled' => $enabled,
            'endpoint' => 'https://console.example.test',
            'institution_ref' => '11111111-1111-4111-8111-111111111111',
            'key_id' => 'etp_test',
            'secret_ciphertext' => self::SECRET,
        ]);
    }

    /** A scheduler run at the (faked) present: SchedulerPulse::beat() writes the real clock. */
    private function beat(): void
    {
        file_put_contents(SchedulerPulse::path(), (string) now()->timestamp);
    }

    /** @return array{0: int, 1: string} */
    private function doctor(string $arguments = ''): array
    {
        $code = Artisan::call(trim('edutrustpay:doctor '.$arguments));

        return [$code, Artisan::output()];
    }

    private function fakeConsole(int $heartbeat = 202): void
    {
        Http::fake([
            '*/api/v1/contract' => Http::response(['contract_version' => ContractVersion::CURRENT]),
            '*/api/v1/heartbeat' => Http::response(['status' => 'ok'], $heartbeat),
        ]);
    }

    public function test_a_newer_console_that_still_takes_this_version_is_not_a_reason_to_update(): void
    {
        $this->configure();
        $this->beat();
        Http::fake([
            '*/api/v1/contract' => Http::response(['contract_version' => '9.9', 'supported_versions' => [ContractVersion::CURRENT, '9.9']]),
            '*/api/v1/heartbeat' => Http::response(['status' => 'ok'], 202),
        ]);

        [$code, $out] = $this->doctor('2026-10');

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString("takes this school's contract v".ContractVersion::CURRENT.' (it speaks up to v9.9)', $out);
        $this->assertStringNotContainsString('Update EduTrust', $out);
    }

    public function test_a_console_that_no_longer_takes_this_version_says_update(): void
    {
        $this->configure();
        $this->beat();
        Http::fake([
            '*/api/v1/contract' => Http::response(['contract_version' => '9.9', 'supported_versions' => ['9.9']]),
            '*/api/v1/heartbeat' => Http::response(['status' => 'ok'], 202),
        ]);
        [, $out] = $this->doctor('2026-10');

        $this->assertStringContainsString('no longer takes v'.ContractVersion::CURRENT, $out);
    }

    public function test_a_school_ready_to_report_passes(): void
    {
        $this->configure();
        $this->beat();
        $this->fakeConsole();

        [$code, $out] = $this->doctor('2026-10');

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('All checks passed', $out);
        $this->assertStringContainsString('https://console.example.test', $out);
        $this->assertStringContainsString('11111111-1111-4111-8111-111111111111', $out);
        $this->assertStringContainsString('key id etp_test, secret present (not shown)', $out);
        $this->assertStringContainsString('reachable, speaks contract v'.ContractVersion::CURRENT, $out);
        $this->assertStringContainsString('accepted by the console', $out);
        $this->assertStringContainsString('Daybook', $out);
        $this->assertStringNotContainsString(self::SECRET, $out);

        // The heartbeat is signed with the stored key, and nothing is queued.
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/api/v1/heartbeat')
            && $r->header('X-Edutrust-Key-Id')[0] === 'etp_test'
            && str_starts_with($r->header('X-Edutrust-Signature')[0], 'sha256='));
        $this->assertSame(0, EdutrustPayOutbox::count());
    }

    public function test_no_settings_blocks_reporting(): void
    {
        $this->beat();
        Http::fake();

        [$code, $out] = $this->doctor('--offline');

        $this->assertSame(1, $code);
        $this->assertStringContainsString('No console address, institution reference, key id and secret', $out);
        Http::assertNothingSent();
    }

    public function test_a_secret_saved_with_another_app_key_is_named(): void
    {
        $this->configure();
        $this->beat();
        // As after restoring a backup made on a computer with another APP_KEY.
        EdutrustPaySetting::query()->update(['secret_ciphertext' => \Illuminate\Support\Facades\DB::raw("'eyJpdiI6Im5vdC1vdXJzIn0='")]);

        [$code, $out] = $this->doctor('--offline');

        $this->assertSame(1, $code);
        $this->assertStringContainsString("this computer's APP_KEY cannot open it", $out);
    }

    public function test_switched_off_blocks_reporting(): void
    {
        $this->configure(enabled: false);
        $this->beat();
        Http::fake();

        [$code, $out] = $this->doctor('--offline');

        $this->assertSame(1, $code);
        $this->assertStringContainsString('"Send reports for this branch" is off', $out);
    }

    public function test_a_scheduler_that_never_ran_blocks_and_prints_the_task_command(): void
    {
        $this->configure();
        Http::fake();

        [$code, $out] = $this->doctor('2026-10 --offline');

        $this->assertSame(1, $code);
        $this->assertStringContainsString('has never run on this computer', $out);
        $this->assertStringContainsString('schtasks /Create /F /SC MINUTE /MO 1 /RU SYSTEM', $out);
        $this->assertStringContainsString('artisan\" schedule:run', $out);
        $this->assertStringContainsString('Console not contacted (--offline)', $out);
        Http::assertNothingSent();
    }

    public function test_a_stopped_scheduler_says_when_it_was_last_seen(): void
    {
        $this->configure();
        $this->beat();
        $this->travel(2)->hours();

        [$code, $out] = $this->doctor('--offline');

        $this->assertSame(1, $code);
        $this->assertStringContainsString('stopped: last seen 2026-11-07 10:00', $out);
    }

    public function test_a_refused_key_blocks_reporting(): void
    {
        $this->configure();
        $this->beat();
        $this->fakeConsole(heartbeat: 401);

        [$code, $out] = $this->doctor();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('The key id or secret is wrong', $out);
        $this->assertStringNotContainsString(self::SECRET, $out);
    }

    public function test_an_unreachable_console_is_a_warning_not_a_block(): void
    {
        $this->configure();
        $this->beat();
        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('Could not resolve host'));

        [$code, $out] = $this->doctor();

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('unreachable right now', $out);
    }

    public function test_the_outbox_is_counted_and_a_refused_item_blocks(): void
    {
        $this->configure();
        $this->beat();

        $row = fn (array $over) => EdutrustPayOutbox::create(array_merge([
            'branch_id' => $this->branch->id, 'kind' => 'report', 'period' => '2026-09', 'sequence' => 1,
            'payload' => '{}', 'payload_hash' => str_repeat('a', 64), 'status' => EdutrustPayOutbox::DELIVERED,
            'attempts' => 1, 'delivered_at' => now()->subDay(),
        ], $over));

        $row([]);
        $row(['kind' => 'daybook']);
        $row(['period' => '2026-10', 'status' => EdutrustPayOutbox::PENDING, 'delivered_at' => null]);

        [$code, $out] = $this->doctor('--offline');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('1 waiting, 0 refused', $out);
        $this->assertMatchesRegularExpression('/last report\s+2026-11-06 10:00/', $out);
        $this->assertMatchesRegularExpression('/last heartbeat\s+never/', $out);

        $row(['kind' => 'heartbeat', 'period' => null, 'status' => EdutrustPayOutbox::FAILED, 'delivered_at' => null,
            'last_status_code' => 422, 'last_response' => 'unsupported contract version']);

        [$code, $out] = $this->doctor('--offline');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('1 refused and not retried', $out);
        $this->assertStringContainsString('unsupported contract version', $out);
    }

    public function test_a_badly_written_month_is_refused(): void
    {
        [$code, $out] = $this->doctor('2026-13');

        $this->assertSame(1, $code);
        $this->assertStringContainsString('YYYY-MM', $out);
    }
}
