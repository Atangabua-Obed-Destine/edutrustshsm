<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\EdutrustPayOutbox;
use App\Models\EdutrustPaySetting;
use App\Services\EdutrustPay\ConnectionCheck;
use App\Services\EdutrustPay\ConsoleAnswer;
use App\Services\EdutrustPay\OutboxService;
use App\Services\EdutrustPay\ReceiptsTypedAgain;
use App\Services\EdutrustPay\ReportParts;
use App\Services\EdutrustPay\RunLog;
use App\Services\EdutrustPay\SchedulerPulse;
use App\Services\EdutrustPay\SettingsResolver;
use EdutrustPay\Contract\ContractVersion;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;

/**
 * The EdutrustPay connection settings screen.
 *
 * WHAT THIS SCREEN IS FOR: a bursar receives three values from the body's
 * operator — an institution reference, a key id and a secret — and needs to put
 * them somewhere. Before this existed, that meant editing .env and running an
 * artisan command, which is not something to ask of the person who actually
 * holds the credentials.
 *
 * WHAT IT DELIBERATELY DOES NOT DO:
 *
 *   - It never writes .env. That would need the web user to have write access
 *     to a file holding every secret the application owns.
 *   - It never displays a saved secret. Leaving it blank keeps the existing one;
 *     the only way to learn it is to have been given it.
 *   - It cannot create an institution on the platform. Credentials are minted by
 *     the body's operator, not requested from here — otherwise EdutrustPay would
 *     have to trust whatever a school told it about its own identity.
 */
class EdutrustPayController extends Controller
{
    /*
     * Authorisation is asserted in each method with abort_unless, which is this
     * codebase's own convention (see PrivateFileController) and is required in
     * Laravel 12, where $this->middleware() no longer exists on the base
     * controller.
     *
     * Credentials decide whose figures reach the body, so seeing them, changing
     * them and testing them are three separate permissions.
     */

    public function index(SettingsResolver $resolver)
    {
        abort_unless(auth()->user()->can('edutrustpay-reporting.view'), 403);

        $branches = Branch::orderBy('name')->get();

        $settings = EdutrustPaySetting::whereIn('branch_id', $branches->pluck('id'))->get()->keyBy('branch_id');
        // What would go matters before anything is connected, too.
        $reporting = $resolver->configuredBranchIds() ?: $branches->where('is_active', true)->pluck('id')->all();

        // Receipts typed again are looked for once here, not for every figure.
        ReceiptsTypedAgain::keep();

        try {
            $parts = collect($reporting)->mapWithKeys(fn ($id) => [(int) $id => ReportParts::forPage((int) $id)])->all();
        } finally {
            ReceiptsTypedAgain::forget();
        }

        return view('admin.edutrustpay.index', [
            'branches' => $branches,
            'settings' => $settings,
            // Shows whether each branch is currently resolving from the database
            // or still from .env, so nobody wonders why a saved value is ignored.
            'resolved' => $branches->mapWithKeys(fn ($b) => [$b->id => $resolver->forBranch((int) $b->id)]),
            'parts' => $parts,
            'contractVersion' => ContractVersion::CURRENT,

            // Is it sending? The scheduler, the queue and what the console answered.
            'reporting' => $resolver->configured()->isNotEmpty(),
            'scheduler' => SchedulerPulse::reporting(),
            'schedulerSetup' => SchedulerPulse::setup(),
            'sending' => $branches->mapWithKeys(fn ($b) => [$b->id => $this->sendingFor((int) $b->id)]),
        ]);
    }

    /**
     * What one branch has sent, what is waiting and what the console refused.
     */
    private function sendingFor(int $branchId): array
    {
        return [
            'lastDelivered' => EdutrustPayOutbox::where('branch_id', $branchId)->where('status', EdutrustPayOutbox::DELIVERED)->max('delivered_at'),
            'waiting' => EdutrustPayOutbox::where('branch_id', $branchId)->where('status', EdutrustPayOutbox::PENDING)->count(),
            // Why they wait, when something did answer.
            'answered' => EdutrustPayOutbox::where('branch_id', $branchId)->where('status', EdutrustPayOutbox::PENDING)
                ->whereNotNull('last_status_code')->latest('updated_at')->first(OutboxService::LIST_COLUMNS),
            'problems' => app(OutboxService::class)->problems($branchId),
            // How the three jobs that prepare the reports last went.
            'runs' => RunLog::forPage($branchId),
            'recent' => EdutrustPayOutbox::where('branch_id', $branchId)->orderByDesc('updated_at')->orderByDesc('id')->limit(6)->get(OutboxService::LIST_COLUMNS),
        ];
    }

    /**
     * Send everything now: the same jobs the scheduler runs each night, for
     * every branch that reports, run on request, with what each one said.
     *
     * For checking that reporting works without waiting for 03:00, and for
     * pushing a month out at once after a correction. It does not replace the
     * scheduler: nothing goes out again until someone presses this again, or
     * the scheduler is set up.
     */
    public function sendNow(SettingsResolver $resolver, OutboxService $outbox)
    {
        abort_unless(auth()->user()->can('edutrustpay-reporting.test'), 403);

        if ($resolver->configured()->isEmpty()) {
            return back()->with('error', __('Nothing was sent: no branch is switched on for reporting. Fill in a branch’s connection, tick “Send reports for this branch” and save.'));
        }

        @set_time_limit(600);
        $started = now();

        // Someone pressing this wants everything tried now, not after the
        // back-off wait. Items the console refused are tried once more too,
        // unless a later version of the same month has already gone through.
        EdutrustPayOutbox::where('status', EdutrustPayOutbox::PENDING)->update(['next_attempt_at' => null]);
        $outbox->retryProblems();

        // The same months as at night: this month, this school year, the last
        // one, and every month already sent.
        $steps = [
            [__('Monthly reports'), 'edutrustpay:report', RunLog::NIGHTLY],
            [__('Daybooks'), 'edutrustpay:daybook', RunLog::NIGHTLY],
            [__('Budget sheets'), 'edutrustpay:budget-sheet', RunLog::NIGHTLY],
            [__('Check-in'), 'edutrustpay:heartbeat', []],
            [__('Delivery to the console'), 'edutrustpay:flush', []],
        ];

        $results = [];

        foreach ($steps as [$label, $command, $arguments]) {
            try {
                $code = Artisan::call($command, $arguments);
                $output = Artisan::output();
            } catch (\Throwable $e) {
                $code = 1;
                $output = \App\Support\Refusal::says($e);
            }

            $results[] = [
                'label' => $label,
                'ok' => $code === 0,
                'output' => mb_substr(trim(preg_replace('/\e\[[\d;]*m/', '', (string) $output)), -4000),
            ];
        }

        $delivered = EdutrustPayOutbox::where('status', EdutrustPayOutbox::DELIVERED)->where('delivered_at', '>=', $started)->count();
        $waiting = EdutrustPayOutbox::where('status', EdutrustPayOutbox::PENDING)->orderBy('id')->get(OutboxService::LIST_COLUMNS);
        $problems = $outbox->problems();

        // The delivery job itself succeeds when it merely defers; say plainly
        // that nothing got through.
        if ($waiting->isNotEmpty() || $problems->isNotEmpty()) {
            $results[array_key_last($results)]['ok'] = false;
        }

        $stepFailed = collect($results)->contains('ok', false);

        if ($waiting->isNotEmpty()) {
            // The first was tried; the rest may have been left for later because of it.
            $answered = $waiting->firstWhere('last_status_code', '!==', null);
            $message = ($answered
                ? __('Not everything was received by the console: :count item(s) are waiting here.', ['count' => $waiting->count()])
                : __('The console could not be reached: :count item(s) are waiting here.', ['count' => $waiting->count()])).' '.self::explain($answered ?? $waiting->first());
        } elseif ($problems->isNotEmpty()) {
            $message = __('The console refused :count item(s):', ['count' => $problems->count()]).' '.self::explain($problems->first());
        } elseif ($stepFailed) {
            $message = __('Something could not be prepared. The reason is below, in each branch’s part of this page. Everything else was sent.');
        } else {
            $message = __('Done. :count item(s) delivered to the console. Months that had not changed since they were last sent were not sent again; the console already has them.', ['count' => $delivered]);
        }

        $ok = $waiting->isEmpty() && $problems->isEmpty() && ! $stepFailed;

        return redirect()->to(route('admin.edutrustpay.index').'#sending')
            ->with($ok ? 'success' : 'error', $message)
            ->with('etp_run', ['ok' => $ok, 'steps' => $results]);
    }

    public static function kindLabel(?string $kind): string
    {
        return match ($kind) {
            'report' => __('Monthly report'),
            'daybook' => __('Daybook'),
            'budget_sheet' => __('Budget sheet'),
            'heartbeat' => __('Check-in'),
            default => say_code($kind, ''),
        };
    }

    /**
     * What the console said about an item, in a sentence.
     */
    public static function explain($item): string
    {
        if ($item->status === EdutrustPayOutbox::DELIVERED) {
            return __('Received by the console.');
        }

        if ($item->last_status_code === null) {
            return match (true) {
                $item->last_response === null => __('Not tried yet.'),
                $item->status !== EdutrustPayOutbox::FAILED => __('No answer from the console (no internet, or the console address is wrong). It stays here and is tried again on the next delivery, so nothing is lost.'),
                str_starts_with($item->last_response, OutboxService::NO_KEY) => __('Not sent: this branch’s connection was not complete. Fill it in below, tick “Send reports for this branch” and save. It then goes in the night, or at once with “Send reports now”.'),
                // Given up by a version that counted these tries.
                default => __('No answer from the console after many tries (no internet, or the console address is wrong). It goes again in the night, or at once with “Send reports now”.'),
            };
        }

        $answer = new ConsoleAnswer((int) $item->last_status_code, (string) $item->last_response);

        if ($answer->switchedOff()) {
            return $answer->whyNothingIsTaken();
        }

        // The console's own words: its message, else its list of errors,
        // else just the error code.
        $decoded = json_decode((string) $item->last_response, true);
        $said = null;

        if (is_array($decoded)) {
            $said = $decoded['message'] ?? null;

            if (! $said && ! empty($decoded['errors'])) {
                $said = implode(' ', array_slice(\Illuminate\Support\Arr::flatten((array) $decoded['errors']), 0, 3));
            }

            $said = $said ?: ($decoded['error'] ?? null);

            if (($decoded['error'] ?? null) === 'unsupported_contract_version') {
                $said .= ' '.__('The console is older than this school’s system: ask whoever runs the console to update it, then send again.');
            }
        }

        if ((int) $item->last_status_code === 401) {
            $said = __('The key id or secret is wrong, or the key was replaced on the console.');
        }

        if ((int) $item->last_status_code === 429) {
            return __('Too much was sent to the console in one minute. The rest stays here and goes with the next deliveries, so nothing is lost.');
        }

        if ($answer->isSomethingElse()) {
            return ConsoleAnswer::notTheConsole().' '.__('It stays here and is tried again, so nothing is lost.');
        }

        // The console always answers in JSON. A web page means something else
        // answered: the address is wrong, or points at another website.
        if (! is_array($decoded) && str_contains(substr(ltrim((string) $item->last_response), 0, 200), '<')) {
            $address = app(SettingsResolver::class)->forBranch((int) $item->branch_id)['endpoint'] ?? __('the console address');

            return 'HTTP '.$item->last_status_code.': '.(in_array((int) $item->last_status_code, [404, 405], true)
                ? __('Nothing at :address answers as the EdutrustPay console: another website replied. Check this branch’s Console address below. It must be the console’s own address, such as https://edutrustpay.innovakickstarter.com, with nothing after it, and the key must have been issued on that same console.', ['address' => $address])
                : __(':address answered with a web page instead of the EdutrustPay console. Check this branch’s Console address below.', ['address' => $address]));
        }

        return 'HTTP '.$item->last_status_code.': '.mb_substr((string) ($said ?: $item->last_response), 0, 300);
    }

    public function update(Request $request, Branch $branch)
    {
        abort_unless(auth()->user()->can('edutrustpay-reporting.edit'), 403);

        $data = $request->validate([
            'enabled' => ['boolean'],
            'endpoint' => ['required_with:key_id', 'nullable', 'url', 'max:191'],
            'institution_ref' => ['nullable', 'string', 'max:64'],
            'key_id' => ['nullable', 'string', 'max:64'],
            // Blank means "leave the stored one alone" — see below.
            'secret' => ['nullable', 'string', 'min:16', 'max:191'],
        ], [], [
            'institution_ref' => __('institution reference'),
            'key_id' => __('key id'),
        ]);

        $setting = EdutrustPaySetting::firstOrNew(['branch_id' => $branch->id]);

        $setting->fill([
            'enabled' => $request->boolean('enabled'),
            'endpoint' => $data['endpoint'] ?? null,
            'institution_ref' => $data['institution_ref'] ?? null,
            'key_id' => $data['key_id'] ?? null,
            'updated_by' => $request->user()->id,
        ]);

        /*
         * A blank secret field means "keep what is stored", not "erase it".
         *
         * The field is always blank on load, because a saved secret is never
         * displayed. Treating blank as an instruction to clear would wipe a
         * working credential every time somebody corrected a typo in the
         * endpoint — and the school would go silent without anyone touching the
         * thing that matters.
         */
        if (filled($data['secret'] ?? null)) {
            $setting->secret_ciphertext = $data['secret'];

            // A new secret invalidates whatever the last test proved.
            $setting->last_tested_at = null;
            $setting->last_test_ok = null;
            $setting->last_test_message = null;
        }

        $setting->save();

        AuditLog::log('edutrustpay.settings_updated', EdutrustPaySetting::class, $setting->id, null, [
            'branch_id' => $branch->id,
            'enabled' => $setting->enabled,
            'endpoint' => $setting->endpoint,
            'key_id' => $setting->key_id,
            // Never the secret itself, only that it changed.
            'secret_changed' => filled($data['secret'] ?? null),
        ]);

        return redirect()
            ->route('admin.edutrustpay.index')
            ->with('success', __('Settings saved for :branch. Use “Test connection” to confirm the credentials work.', ['branch' => $branch->name]));
    }

    /**
     * Prove the credentials work, from here, now.
     *
     * This is the check that catches the most likely real failure, which is a
     * key rotated on the platform and never updated here. Nothing else notices
     * until month end, when the reports start bouncing. It also says which
     * school the key belongs to (ConnectionCheck).
     */
    public function test(Request $request, Branch $branch, SettingsResolver $resolver)
    {
        abort_unless(auth()->user()->can('edutrustpay-reporting.test'), 403);

        $settings = $resolver->forBranch((int) $branch->id);

        if ($settings === null) {
            return back()->with('error', __('Nothing to test yet — :branch has no endpoint, reference, key id and secret.', ['branch' => $branch->name]));
        }

        $answer = ConnectionCheck::run($settings, ConnectionCheck::FROM_THE_PAGE);

        return $this->recordTest($branch, $answer['ok'], $answer['message']);
    }

    private function recordTest(Branch $branch, bool $ok, string $message)
    {
        EdutrustPaySetting::where('branch_id', $branch->id)->update([
            'last_tested_at' => now(),
            'last_test_ok' => $ok,
            'last_test_message' => mb_substr($message, 0, 500),
        ]);

        AuditLog::log('edutrustpay.connection_tested', EdutrustPaySetting::class, null, null, [
            'branch_id' => $branch->id,
            'ok' => $ok,
        ]);

        return back()->with($ok ? 'success' : 'error', $message);
    }
}
