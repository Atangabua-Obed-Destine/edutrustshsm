<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\JournalEntry;
use App\Models\PaymentAccount;
use App\Models\PaymentAccountTransaction;
use App\Services\Accounting\Concerns\Previews;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\MessageBag;
use Illuminate\Support\Str;
use Illuminate\Support\ViewErrorBag;
use Symfony\Component\HttpFoundation\Response;

/**
 * The review dialog for any action that moves money in the books
 * (paxhitestbed parity, 2026-11-25).
 *
 * The form's own request is replayed against its own route, as the same user
 * with the same permissions, inside a database transaction that is always
 * rolled back. What it wrote to the ledger and to the cash and bank accounts
 * is read back before the rollback and shown, with any refusal or warning the
 * action gave. So the review is the real rule, not a copy of it, and cannot
 * drift from what confirming does.
 *
 * Nothing leaves the dry run:
 *   - the database: one transaction, rolled back, whatever the action did;
 *   - mail, notifications, queued jobs and outbound HTTP: faked for the
 *     replay, then the real ones are put back;
 *   - files: every storage disk points at a throwaway folder for the replay,
 *     so an attachment is not kept and a delete removes nothing real; the
 *     folder is removed afterwards;
 *   - the session: put back exactly as it was, flash messages included, so
 *     what the action would have said never shows on the next screen;
 *   - the request: the container's request is the dialog's own again.
 *
 * Only the routes in config('review.routes') can be dry-run.
 */
class ReviewController extends Controller
{
    use Previews;

    /** What the replay changed that a "new rows" query cannot see. */
    private static ?array $seen = null;

    /** The event dispatcher the watchers were registered on. */
    private static ?int $watching = null;

    public function dryRun(Request $request)
    {
        $p = $this->blankPreview();

        [$route, $method, $uri] = $this->target($request);
        $routes = (array) config('review.routes', []);

        if (! $route || ! array_key_exists((string) $route->getName(), $routes)) {
            $p['ok'] = false;
            $p['problems'][] = __('This action cannot be reviewed here.');

            return $this->previewResponse($p);
        }

        $p['summary'][] = [__('Action'), __($routes[$route->getName()])];

        $fields = Arr::except($request->input(), ['_review_target', '_review_method', '_method', 'reviewed']);
        $fields['reviewed'] = 1;
        if ($method !== 'POST') {
            // Sent the way the browser sends it: a POST spoofing its method.
            $fields['_method'] = $method;
        }

        $this->replay($request, $uri, $fields, $p);
        $paidBy = $fields['payment_method'] ?? $fields['method'] ?? null;
        if (is_string($paidBy) && is_numeric($fields['payment_account_id'] ?? null)
            && ($why = \App\Support\MoneyPlace::doubt($paidBy, $fields['payment_account_id']))) {
            $p['warnings'][] = $why;
        }

        $p['problems'] = array_values(array_unique($p['problems']));
        if ($p['problems']) {
            $p['ok'] = false;
            $p['entries'] = [];
            $p['effects'] = [];
        } elseif (! $p['entries']) {
            $p['notes'][] = __('This posts nothing to the ledger.');
        }
        $p['notes'][] = __('Nothing has been saved yet: this is what confirming will do.');

        return $this->previewResponse($p);
    }

    /**
     * The route the form posts to.
     *
     * @return array{0: ?Route, 1: string, 2: string}
     */
    private function target(Request $request): array
    {
        $method = strtoupper((string) ($request->input('_review_method') ?: 'POST'));
        $target = (string) $request->input('_review_target', '');
        $path = (string) (parse_url($target, PHP_URL_PATH) ?: '');
        $query = (string) (parse_url($target, PHP_URL_QUERY) ?: '');

        // Under a sub-folder install the app's own base path comes first.
        $base = rtrim($request->getBaseUrl(), '/');
        if ($base !== '' && str_starts_with($path, $base)) {
            $path = substr($path, strlen($base));
        }
        $path = '/'.ltrim($path, '/');

        // Only an action can post; a page is never reviewed.
        if ($target === '' || ! in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return [null, $method, ''];
        }

        try {
            $route = app('router')->getRoutes()->match(Request::create($path, $method));
        } catch (\Throwable) {
            $route = null;
        }

        return [$route, $method, $request->getBaseUrl().$path.($query !== '' ? '?'.$query : '')];
    }

    /** Run the form's request for real, read what it did, and undo it. */
    private function replay(Request $request, string $uri, array $fields, array &$p): void
    {
        $session = $request->session();
        $sessionBefore = $session->all();
        $sessionId = $session->getId();

        // Whatever the page already carried is not the action's answer.
        $session->forget(['error', 'success', 'warning', 'info', 'errors', 'payroll_bulk_result']);

        $mail = Mail::getFacadeRoot();
        $notifications = Notification::getFacadeRoot();
        $queue = Queue::getFacadeRoot();
        $http = clone Http::getFacadeRoot();
        $mailFake = Mail::fake();
        Notification::fake();
        Queue::fake();
        Http::fake();

        [$disks, $scratch] = $this->isolateStorage();

        $this->watch();
        self::$seen = ['changed' => [], 'deleted' => [], 'removed' => []];

        $lastEntry = (int) JournalEntry::withoutGlobalScopes()->withTrashed()->max('id');
        $lastMovement = (int) PaymentAccountTransaction::withoutGlobalScopes()->max('id');

        $level = DB::transactionLevel();
        DB::beginTransaction();

        try {
            $server = $request->server->all();
            // The action answers as it would to the browser's own submit.
            unset($server['HTTP_X_REQUESTED_WITH'], $server['CONTENT_LENGTH']);
            $server['HTTP_ACCEPT'] = 'text/html,application/xhtml+xml';

            $sub = Request::create($uri, 'POST', $fields, $request->cookies->all(), $request->allFiles(), $server);
            $sub->headers->set('referer', (string) $request->headers->get('referer', url('/')));
            $sub->setLaravelSession($session);

            $response = app(HttpKernel::class)->handle($sub);
            $this->putRequestBack($request);

            if (DB::transactionLevel() <= $level) {
                // The action closed the dry run's own transaction. Say so
                // loudly: what it wrote may not have been undone.
                Log::critical('Review dry run lost its transaction', ['uri' => $uri, 'user' => $request->user()?->id]);
                $p['problems'][] = __('The check could not be run.');

                return;
            }

            $this->readAnswer($response, $session, $p);
            $this->readLedger($lastEntry, $p);
            $this->readMovements($lastMovement, $p);

            $sent = $this->countMail($mailFake);
            if ($sent > 0) {
                $p['notes'][] = trans_choice(':count email will be sent when you confirm.|:count emails will be sent when you confirm.', $sent, ['count' => $sent]);
            }
            if ($scratch && File::isDirectory($scratch) && File::allFiles($scratch)) {
                $p['notes'][] = __('The attached file is kept only when you confirm.');
            }
        } catch (\Throwable $e) {
            report($e);
            $p['problems'][] = \App\Support\Refusal::says($e) ?: __('The check could not be run.');
        } finally {
            while (DB::transactionLevel() > $level) {
                DB::rollBack();
            }
            self::$seen = null;

            $this->putRequestBack($request);
            $this->restoreStorage($disks, $scratch);

            Mail::swap($mail);
            Notification::swap($notifications);
            Queue::swap($queue);
            Http::swap($http);

            $session->flush();
            $session->put($sessionBefore);
            if ($session->getId() !== $sessionId) {
                $session->setId($sessionId);
            }
            $request->setLaravelSession($session);
        }
    }

    private function putRequestBack(Request $request): void
    {
        app()->instance('request', $request);
        Facade::clearResolvedInstance('request');
    }

    /** Refusals, warnings and the success message, as the screen would show them. */
    private function readAnswer(Response $response, $session, array &$p): void
    {
        $status = $response->getStatusCode();
        if ($status >= 400) {
            $p['problems'][] = match (true) {
                $status === 403 => __('You are not allowed to do this.'),
                $status === 404 => __('What this form acts on no longer exists. Reload the page.'),
                $status === 419 => __('The page has expired. Reload it and try again.'),
                $status >= 500 => __('The action failed with an error (:status).', ['status' => $status]),
                default => __('The action was refused (:status).', ['status' => $status]),
            };
        }

        $errors = $session->get('errors');
        $bags = $errors instanceof ViewErrorBag ? $errors->getBags() : ($errors instanceof MessageBag ? [$errors] : []);
        foreach ($bags as $bag) {
            foreach ($bag->all() as $message) {
                $p['problems'][] = $message;
            }
        }

        foreach (['error' => 'problems', 'warning' => 'warnings'] as $key => $into) {
            foreach ((array) $session->get($key, []) as $message) {
                if (is_string($message) && trim($message) !== '') {
                    $p[$into][] = trim(strip_tags($message));
                }
            }
        }

        // Bulk payroll does each person apart and lists who was left out.
        foreach ((array) data_get($session->get('payroll_bulk_result'), 'skipped', []) as $skipped) {
            $p['warnings'][] = __('Not done: :item', ['item' => $skipped]);
        }

        foreach (['success', 'info'] as $key) {
            $message = $session->get($key);
            if (is_string($message) && trim($message) !== '') {
                $p['notes'][] = __('It would report: :message', ['message' => trim(strip_tags($message))]);
            }
        }
    }

    /** Every journal entry the action wrote, posted, un-posted or deleted. */
    private function readLedger(int $lastEntry, array &$p): void
    {
        $new = JournalEntry::withoutGlobalScopes()->withTrashed()->with('lines')
            ->where('id', '>', $lastEntry)->orderBy('id')->get();

        foreach ($new as $entry) {
            if ($entry->trashed()) {
                continue;
            }
            $p['entries'][] = $this->describeEntry($entry, $entry->is_posted
                ? __('Ledger entry to be posted')
                : __('Draft entry to be written (not posted)'));
        }

        foreach (self::$seen['changed'] as $id => $change) {
            if ($id <= $lastEntry && ! isset(self::$seen['deleted'][$id])) {
                $entry = JournalEntry::withoutGlobalScopes()->withTrashed()->with('lines')->find($id);
                if (! $entry) {
                    continue;
                }
                if ($change === 'posted') {
                    $p['entries'][] = $this->describeEntry($entry, __('Entry to be posted'));
                } elseif ($change === 'unposted') {
                    $p['entries'][] = $this->describeEntry($entry, __('Entry to be taken out of the ledger'));
                } else {
                    $p['notes'][] = __('Entry :number will be marked as reversed.', ['number' => $entry->entry_number]);
                }
            }
        }

        foreach (self::$seen['deleted'] as $id => $_) {
            if ($id > $lastEntry) {
                continue;
            }
            $entry = JournalEntry::withoutGlobalScopes()->withTrashed()->with('lines')->find($id);
            if ($entry) {
                $p['entries'][] = $this->describeEntry($entry, __('Entry to be deleted'));
            }
        }
    }

    /** Money in and out of the cash boxes and bank accounts. */
    private function readMovements(int $lastMovement, array &$p): void
    {
        $rows = [];
        $titles = fn (array $ids) => PaymentAccount::withoutGlobalScopes()->whereIn('id', $ids)->pluck('title', 'id');

        $new = PaymentAccountTransaction::withoutGlobalScopes()->where('id', '>', $lastMovement)->orderBy('id')->get();
        $removed = collect(self::$seen['removed'])->filter(fn ($t) => (int) $t['id'] <= $lastMovement);
        $names = $titles($new->pluck('payment_account_id')->merge($removed->pluck('payment_account_id'))->unique()->all());

        foreach ($new as $t) {
            $in = $t->transaction_type === 'credit';
            $rows[] = [
                $names[$t->payment_account_id] ?? '#'.$t->payment_account_id,
                $t->shown_title ?: ($t->description ?: ''),
                $in ? format_amount($t->amount) : '',
                $in ? '' : format_amount($t->amount),
            ];
        }
        foreach ($removed as $t) {
            // Undoing money that came in takes it out again, and the other way.
            $wasIn = $t['transaction_type'] === 'credit';
            $rows[] = [
                $names[$t['payment_account_id']] ?? '#'.$t['payment_account_id'],
                __('Undone: :what', ['what' => $t['title'] ?: ($t['description'] ?: '#'.$t['id'])]),
                $wasIn ? '' : format_amount($t['amount']),
                $wasIn ? format_amount($t['amount']) : '',
            ];
        }

        if ($rows) {
            $p['effects'][] = [
                'title' => __('Cash and bank accounts'),
                'headers' => [__('Account'), __('Description'), __('Money in'), __('Money out')],
                'rows' => $rows,
            ];
        }
    }

    /**
     * Watch the changes a "rows after this id" query cannot see: an existing
     * entry posted or un-posted, an entry deleted, a cash movement undone.
     * Registered once per event dispatcher, and silent outside a dry run.
     */
    private function watch(): void
    {
        $dispatcher = JournalEntry::getEventDispatcher();
        if (! $dispatcher || self::$watching === spl_object_id($dispatcher)) {
            return;
        }
        self::$watching = spl_object_id($dispatcher);

        JournalEntry::updated(function (JournalEntry $entry) {
            if (self::$seen === null) {
                return;
            }
            if ($entry->wasChanged('is_posted')) {
                self::$seen['changed'][$entry->id] = $entry->is_posted ? 'posted' : 'unposted';
            } elseif ($entry->wasChanged('is_reversed') && $entry->is_reversed && ! isset(self::$seen['changed'][$entry->id])) {
                self::$seen['changed'][$entry->id] = 'reversed';
            }
        });
        JournalEntry::deleted(function (JournalEntry $entry) {
            if (self::$seen !== null) {
                self::$seen['deleted'][$entry->id] = true;
            }
        });
        PaymentAccountTransaction::deleted(function (PaymentAccountTransaction $t) {
            if (self::$seen !== null) {
                self::$seen['removed'][] = Arr::only($t->getAttributes(), ['id', 'payment_account_id', 'transaction_type', 'amount', 'title', 'description']);
            }
        });
    }

    /**
     * Point every storage disk at a throwaway folder for the replay.
     *
     * @return array{0: array<string, mixed>, 1: ?string} the disks to put back, and the folder
     */
    private function isolateStorage(): array
    {
        $scratch = rtrim(sys_get_temp_dir(), '/\\').DIRECTORY_SEPARATOR.'edutrust-review-'.Str::random(16);
        $disks = [];

        foreach (array_keys((array) config('filesystems.disks', [])) as $name) {
            try {
                $disks[$name] = Storage::disk($name);
            } catch (\Throwable) {
                $disks[$name] = null;
            }
            Storage::set($name, Storage::build(['driver' => 'local', 'root' => $scratch.DIRECTORY_SEPARATOR.$name, 'throw' => false]));
        }

        return [$disks, $scratch];
    }

    private function restoreStorage(array $disks, ?string $scratch): void
    {
        foreach ($disks as $name => $disk) {
            $disk ? Storage::set($name, $disk) : Storage::forgetDisk($name);
        }
        if ($scratch && File::isDirectory($scratch)) {
            File::deleteDirectory($scratch);
        }
    }

    private function countMail($fake): int
    {
        try {
            return (int) (fn () => count($this->mailables) + count($this->queuedMailables))->call($fake);
        } catch (\Throwable) {
            return 0;
        }
    }

    protected function previewResponse(array $p)
    {
        return response()->view('admin.accounting.partials.preview', ['p' => $p]);
    }
}
