<?php

namespace App\Services\WhatsApp;

use App\Models\AdmissionApplication;
use App\Models\Applicant;
use App\Models\Guardian;
use App\Models\ParentPaymentSubmission;
use App\Models\Payment;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppConsent;
use App\Models\WhatsAppMessage;
use Illuminate\Support\Facades\Log;

/**
 * Something happened to one family: a payment came in, a receipt was refused,
 * an application was decided, report cards were published. Noted while the
 * page works, looked at once it has gone back to the browser: a payment is
 * never slower or in danger because of WhatsApp, and one that was undone in
 * the same breath tells nobody.
 *
 * Only what people do on the pages counts; imports and repairs from the
 * command line are silent, and so is money brought over from before.
 */
class News
{
    /** Time to notice a mistake and put it right before the message goes. */
    public const WAIT_MINUTES = 5;

    /** A payment typed in this long after it was made is no news to the family. */
    public const PAYMENT_DAYS = 7;

    /** What an applicant is waiting to hear about. */
    public const DECISIONS = ['accepted', 'rejected'];

    /** @var array<string, array{0: string, 1: array}> */
    protected array $noted = [];

    protected bool $hooked = false;

    public function payment(Payment $payment): void
    {
        if (! in_array($payment->payment_method, Payment::NON_CASH_METHODS, true)) {
            $this->note('paid:'.$payment->id, 'paid', ['id' => (int) $payment->id]);
        }
    }

    public function refused(ParentPaymentSubmission $submission): void
    {
        $this->note('refused:'.$submission->id, 'turnedDown', ['id' => (int) $submission->id]);
    }

    public function application(AdmissionApplication $application): void
    {
        if (in_array($application->status, self::DECISIONS, true)) {
            $this->note('application:'.$application->id, 'decided', ['id' => (int) $application->id]);
        }
    }

    /** @param  iterable<int>  $termResultIds  the cards that were opened to the families just now */
    public function results(iterable $termResultIds): void
    {
        $ids = array_map('intval', [...$termResultIds]);
        if ($ids !== []) {
            $before = $this->noted['results'][1]['ids'] ?? [];
            $this->note('results', 'cardsOut', ['ids' => array_values(array_unique([...$before, ...$ids]))]);
        }
    }

    protected function note(string $key, string $what, array $with): void
    {
        $this->noted[$key] = [$what, $with];
        if (! $this->hooked && ! app()->runningInConsole()) {
            $this->hooked = true;
            app()->terminating(fn () => $this->tell());
        }
    }

    /** @return int messages prepared */
    public function tell(): int
    {
        $noted = $this->noted;
        $this->noted = [];
        $n = 0;
        foreach ($noted as [$what, $with]) {
            try {
                $n += (int) $this->{$what}($with);
            } catch (\Throwable $e) {
                Log::warning('WhatsApp news could not be prepared', ['what' => $what, 'id' => $with['id'] ?? null, 'error' => $e->getMessage(), 'at' => basename($e->getFile()).':'.$e->getLine()]);
            }
        }

        return $n;
    }

    protected function paid(array $with): bool
    {
        if (! WhatsAppAccount::current()->uses('paid')) {
            return false;
        }
        $payment = Payment::with('enrollment.student')->find($with['id']);
        $child = $payment?->enrollment?->student;
        if (! $payment || $payment->isReversed() || ! $child || $payment->payment_date?->lt(today()->subDays(self::PAYMENT_DAYS))) {
            return false;
        }
        // Whoever sent the receipt in hears about it, else whoever the school writes to.
        $sender = ParentPaymentSubmission::where('payment_id', $payment->id)->first()?->guardian;
        $parent = $sender && WhatsAppConsent::of($sender)?->agreed ? $sender : app(Family::class)->recipient($child);

        return $parent && $this->prepare('paid', $parent, ['subject' => $payment->id, 'student' => $child->id, 'once' => 'paid:'.$payment->id]);
    }

    protected function turnedDown(array $with): bool
    {
        if (! WhatsAppAccount::current()->uses('refused')) {
            return false;
        }
        $row = ParentPaymentSubmission::with(['guardian', 'enrollment'])->where('status', 'rejected')->find($with['id']);

        return $row?->guardian && $this->prepare('refused', $row->guardian, ['subject' => $row->id, 'student' => $row->enrollment?->student_id, 'once' => 'refused:'.$row->id]);
    }

    protected function decided(array $with): bool
    {
        if (! WhatsAppAccount::current()->uses('application')) {
            return false;
        }
        $application = AdmissionApplication::with('applicant')->find($with['id']);

        // Accepted, refused and accepted again is three times news, on three days.
        return $application?->applicant && in_array($application->status, self::DECISIONS, true) && $this->prepare('application', $application->applicant, [
            'subject' => $application->id, 'about' => ['status' => $application->status],
            'once' => "application:{$application->id}:{$application->status}:".today()->toDateString(),
        ]);
    }

    protected function cardsOut(array $with): int
    {
        return app(Planner::class)->results($with['ids']);
    }

    protected function prepare(string $kind, Guardian|Applicant $person, array $m): bool
    {
        return app(Outbox::class)->prepare($kind, $person, $m + ['after' => now()->addMinutes(self::WAIT_MINUTES)]) instanceof WhatsAppMessage;
    }
}
