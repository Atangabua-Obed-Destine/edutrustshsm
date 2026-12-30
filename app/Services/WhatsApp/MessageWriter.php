<?php

namespace App\Services\WhatsApp;

use App\Models\Guardian;
use App\Models\ParentPaymentSubmission;
use App\Models\Payment;
use App\Models\Student;
use App\Models\User;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppConsent;
use App\Models\WhatsAppMessage;
use App\Support\ScreenAccess;
use App\Support\WhatsAppNumber;
use Illuminate\Support\Collection;

/**
 * The words of a WhatsApp message to a family, and whose phone they are for.
 *
 *   receipt    one payment, and what is left to pay
 *   reminder   everything the family still owes, late parts first
 *   answer     a receipt they sent in was accepted or refused
 *   invite     the link that opens the parent page to them
 *
 * It only writes: nothing here sends. The member of staff reads the message,
 * may change it, and sends it from their own WhatsApp
 * (resources/views/partials/whatsapp-send.blade.php). It needs no agreement
 * beforehand: one person writes to one other, as they always could.
 *
 * Every figure comes from where the screens take it, at the moment the button
 * is pressed.
 */
class MessageWriter
{
    /** Who may open any one of these screens may write this message. */
    public const SCREENS = [
        'receipt' => ['admin.collect-fees.receipt', 'admin.payments.show'],
        'reminder' => ['admin.fee-reports.defaulters', 'admin.collect-fees.index'],
        'answer' => ['admin.parent-payments.show'],
        'invite' => ['admin.parent-portal.invite'],
    ];

    /** Nothing older is worth pointing out before a message is sent again. */
    private const SAID_DAYS = 14;

    public function __construct(protected Family $family)
    {
    }

    public static function allowed(?User $user, string $kind): bool
    {
        return $user && collect(self::SCREENS[$kind] ?? [])->contains(fn (string $screen) => ScreenAccess::may($user, $screen));
    }

    /**
     * @return array{phones: array<string, array>, main: ?Guardian, child: ?Student, rest: ?string, why: ?string, warnings: list<string>}
     *         rest is the message after its greeting, or null when there is
     *         nothing to send, and then why says so
     */
    public function write(string $kind, int $id, string $language): array
    {
        $before = app()->getLocale();
        $made = match ($kind) {
            'receipt' => $this->receipt(Payment::with(['enrollment.student', 'allocations.studentFee.feeCategory', 'allocations.studentFee.enrollment.academicSession'])->findOrFail($id)),
            'reminder' => $this->reminder(Student::findOrFail($id)),
            'answer' => $this->answer(ParentPaymentSubmission::with(['guardian', 'enrollment.student', 'studentFee.feeCategory', 'payment.enrollment.student'])->findOrFail($id)),
            'invite' => $this->invite(Guardian::findOrFail($id)),
        } + ['main' => null, 'child' => null, 'phones' => [], 'why' => null, 'warnings' => [], 'lines' => null];

        // Its reader's language, whatever the office speaks.
        app()->setLocale($language);
        try {
            $made['rest'] = $made['lines'] ? implode("\n", ($made['lines'])()) : null;
        } finally {
            app()->setLocale($before);
        }
        unset($made['lines']);

        return $made;
    }

    /** The school's name in bold, then who is greeted: they change with the phone chosen. */
    public static function greeting(string $name, string $language): string
    {
        return $name !== '' ? __('Hello :name', ['name' => $name], $language) : __('Hello', [], $language);
    }

    public static function head(): string
    {
        return '*'.WhatsAppAccount::school()."*\n\n";
    }

    /** The language they gave with their answer, else the screen's. */
    public static function languageOf(?Guardian $guardian): string
    {
        return WhatsAppConsent::of($guardian)?->language ?? app()->getLocale();
    }

    /** What is kept of a message: never the link that opens a parent's page. */
    public static function forRecord(string $text): string
    {
        return (string) preg_replace('~\S*/parent/claim\S*~', '['.__('link').']', $text);
    }

    /* ---------------------------------------------------------- the phones */

    /**
     * The usable numbers of these parents, the one they agreed to first and
     * the emergency contact last.
     *
     * @param  iterable<Guardian>  $parents
     * @return array<string, array{label: string, name: string, guardian: ?int}>
     */
    private function phones(iterable $parents, ?string $payer = null, ?string $payerPhone = null): array
    {
        $found = [];
        foreach ($parents as $parent) {
            $answer = WhatsAppConsent::of($parent);
            if ($answer?->agreed && $answer->number) {
                $name = WhatsAppConsent::phones($parent)[$answer->number]['name'] ?? '';
                $found[$answer->number] = $this->phone($answer->number, __('gave this number for WhatsApp'), $name ?: $parent->display_name, $parent, 0);
            }
            foreach (WhatsAppConsent::phones($parent) as $number => $whose) {
                $found[$number] ??= $this->phone($number, $whose['who'], $whose['name'], $parent, $whose['who'] === __('Emergency contact') ? 3 : 2);
            }
        }
        // Whoever stood at the counter: an uncle is not on any parent's page.
        foreach (WhatsAppNumber::all($payerPhone) as $number) {
            $found[$number] ??= $this->phone($number, __('who paid'), trim((string) $payer), null, 1);
        }

        return collect($found)->sortBy('rank')->map(fn ($p) => collect($p)->except('rank')->all())->all();
    }

    private function phone(string $number, string $who, string $name, ?Guardian $parent, int $rank): array
    {
        return ['label' => WhatsAppNumber::show($number).' ('.implode(', ', array_filter([$name, $who])).')', 'name' => $name, 'guardian' => $parent?->id, 'rank' => $rank];
    }

    /* ------------------------------------------------------- what was said */

    /** The last time this same message was opened by hand for this same thing. */
    public function before(string $kind, int $id): ?WhatsAppMessage
    {
        return WhatsAppMessage::with('creator')->where('kind', $kind)->where('subject_id', $id)->where('status', WhatsAppMessage::OPENED)->latest('id')->first();
    }

    /** What the school's own number already told this family about it. */
    public function sentByItself(string $kind, int $id, ?Guardian $main): ?WhatsAppMessage
    {
        $gone = WhatsAppMessage::where('direction', 'out')->whereIn('status', [WhatsAppMessage::SENT, WhatsAppMessage::DELIVERED, WhatsAppMessage::READ])->latest('id');
        $payment = $kind === 'answer' ? ParentPaymentSubmission::whereKey($id)->value('payment_id') : $id;

        return match ($kind) {
            'receipt' => $gone->where('kind', 'paid')->where('subject_id', $id)->first(),
            'answer' => $gone->where(fn ($q) => $q->where(fn ($w) => $w->where('kind', 'refused')->where('subject_id', $id))
                ->when($payment, fn ($w) => $w->orWhere(fn ($x) => $x->where('kind', 'paid')->where('subject_id', $payment))))->first(),
            'reminder' => ! $main ? null : $gone->whereIn('kind', ['fee_due', 'fee_late'])->where('person_type', WhatsAppConsent::GUARDIAN)->where('person_id', $main->id)
                ->where('sent_at', '>', now()->subDays(self::SAID_DAYS))->first(),
            default => null,
        };
    }

    /* -------------------------------------------------- a payment received */

    private function receipt(Payment $payment): array
    {
        $child = $payment->enrollment?->student;
        $parents = $child ? $this->family->parents($child) : collect();
        $made = ['child' => $child, 'main' => $parents->first(), 'phones' => $this->phones($parents, $payment->payer_name, $payment->payer_phone)];

        return $payment->isReversed()
            ? $made + ['why' => __('This payment was taken back, so there is no receipt to send.')]
            : $made + ['lines' => fn () => $this->received($payment, $child)];
    }

    /** @return list<string> */
    private function received(Payment $payment, ?Student $child): array
    {
        $lines = [
            ', '.__('we have received your payment. Thank you.'), '',
            __('Amount').': *'.format_currency($payment->amount).'*',
            __('Date').': '.format_date($payment->payment_date),
            __('Paid by').': '.Payment::methodLabel($payment->payment_method),
        ];
        if ($child) {
            $lines[] = __('Child').': '.$child->full_name;
        }
        $year = $payment->enrollment?->academicSession;
        $parts = $payment->allocations->map(fn ($a) => [
            trim(($a->studentFee?->feeCategory?->name ?? __('School fees')).' '.($a->studentFee?->whenFor($year) ? $a->studentFee->enrollment->academicSession->name : '')), (float) $a->amount,
        ])->values();
        if (($over = round((float) $payment->amount - $parts->sum(1), 2)) > 0.5 && $parts->isNotEmpty()) {
            $parts->push([__('Kept as credit'), $over]);
        }
        if ($parts->count() === 1) {
            $lines[] = __('For').': '.$parts[0][0];
        } elseif ($parts->isNotEmpty()) {
            $lines[] = __('For').':';
            foreach ($parts as [$name, $amount]) {
                $lines[] = '- '.$name.': '.format_currency($amount);
            }
        }
        $lines[] = __('Receipt number').': '.$payment->receipt_number;
        if ($child) {
            array_push($lines, '', ...$this->leftToPay($child));
        }

        return [...$lines, '', __('Check this receipt').': '.$payment->verifyUrl()];
    }

    /** @return list<string> */
    private function leftToPay(Student $child): array
    {
        $owed = $this->family->owed($child);
        if ($owed->isEmpty()) {
            return [__('Nothing is left to pay for :name.', ['name' => $child->full_name])];
        }
        $lines = [__('Left to pay').': *'.format_currency($owed->sum('amount')).'*', ...$owed->take(4)->map(fn ($o) => $this->line($o))->all()];

        return $owed->count() > 4 ? [...$lines, __('and :count more', ['count' => $owed->count() - 4])] : $lines;
    }

    private function line(array $o): string
    {
        $when = match (true) {
            ! $o['due'] => '',
            $o['late'] => ' ('.__('was due on :date', ['date' => format_date($o['due'])]).')',
            default => ' ('.__('by :date', ['date' => format_date($o['due'])]).')',
        };

        return '- '.$o['name'].': '.format_currency($o['amount']).$when;
    }

    /* -------------------------------------------------------- what is owed */

    /** All the children of the family in one message: a parent is not to be asked three times. */
    private function reminder(Student $student): array
    {
        $parent = $this->family->recipient($student) ?? $this->family->parents($student)->first();
        $children = $parent ? $this->family->linkedTo($parent) : collect();
        if (! $children->contains('id', $student->id)) {
            $children->prepend($student); // left the school, and still owes
        }
        $owing = $children->map(fn (Student $child) => ['child' => $child, 'owed' => $this->family->owed($child)])->filter(fn ($c) => $c['owed']->isNotEmpty())->values();
        $warnings = $owing->flatMap(fn ($c) => $this->family->reasonsToWait($c['child']))->values()->all();
        if (! in_array($student->status, Family::HERE, true)) {
            $warnings[] = __(':name is not at the school any more.', ['name' => $student->full_name]);
        }
        $made = ['child' => $student, 'main' => $parent, 'phones' => $this->phones(array_filter([$parent])), 'warnings' => $warnings];

        return $owing->isEmpty()
            ? $made + ['why' => __('Nothing is owed, so there is nothing to remind them of.')]
            : $made + ['lines' => fn () => $this->asked($owing, $parent)];
    }

    /** @return list<string> */
    private function asked(Collection $owing, ?Guardian $parent): array
    {
        $lines = [', '.__('this is a reminder about school fees.')];
        foreach ($owing as $one) {
            array_push($lines, '', '*'.$one['child']->full_name.'*', ...$one['owed']->map(fn ($o) => $this->line($o))->all());
        }
        $all = $owing->flatMap(fn ($c) => $c['owed']);
        if ($all->count() > 1) {
            array_push($lines, '', __('Total').': *'.format_currency($all->sum('amount')).'*');
        }

        return [...$lines, '', $parent?->canAccessPortal()
            ? __('If you have already paid, please send your receipt from the parent page or bring it to the school').': '.route('parent.login')
            : __('If you have already paid, please bring your receipt to the school.')];
    }

    /* ------------------------------------ the answer to a receipt sent in */

    private function answer(ParentPaymentSubmission $sent): array
    {
        $child = $sent->enrollment?->student;
        $made = ['child' => $child, 'main' => $sent->guardian, 'phones' => $this->phones(array_filter([$sent->guardian]))];
        if ($sent->isPending()) {
            return $made + ['why' => __('This receipt has not been checked yet. Approve or refuse it first, then send the answer.')];
        }
        if ($sent->status === 'approved' && (! $sent->payment || $sent->payment->isReversed())) {
            return $made + ['why' => __('This payment was taken back, so there is no receipt to send.')];
        }

        return $made + ['lines' => function () use ($sent, $child) {
            $what = __('the payment receipt you sent on :date', ['date' => format_date($sent->created_at)]);
            $accepted = $sent->status === 'approved';
            $lines = [', '.($accepted ? __(':what has been checked and accepted. Thank you.', ['what' => $what]) : __(':what could not be accepted.', ['what' => $what])), '',
                __('Amount').': *'.format_currency($sent->amount).'*'];
            if ($child) {
                $lines[] = __('Child').': '.$child->full_name;
            }
            if ($accepted) {
                $lines[] = __('Receipt number').': '.$sent->payment->receipt_number;

                return $child ? [...$lines, '', ...$this->leftToPay($child)] : $lines;
            }
            if (trim((string) $sent->review_notes) !== '') {
                $lines[] = __('Reason').': '.trim($sent->review_notes);
            }

            return [...$lines, '', __('Please send the right receipt from the parent page, or come to the school').': '.route('parent.login')];
        }];
    }

    /* -------------------------------------------------- the parent's page */

    private function invite(Guardian $guardian): array
    {
        $made = ['main' => $guardian, 'phones' => $this->phones([$guardian])];
        if (! $guardian->inviteIsValid()) {
            return $made + ['why' => __('There is no open invitation. Press "Send Invite Link" first.')];
        }

        return $made + ['lines' => fn () => [
            ', '.__('you can now follow your child at school on your phone: fees and receipts, report cards, attendance and notices.'), '',
            __('Open this link and choose your password').':', route('parent.claim', ['token' => $guardian->invite_token]), '',
            __('The link is for you alone and works until :when. The school never asks for your password.', ['when' => format_date($guardian->invite_expires_at, true)]),
        ]];
    }
}
