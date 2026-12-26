<?php

namespace App\Services\Activity\Tasks;

use App\Models\SchoolSetting;
use Illuminate\Support\Facades\Log;

/**
 * The quick tasks a person gets in their activity bubble, with what the page
 * needs to run them (public/activity/activity-tasks.js): addresses and words.
 *
 * Each is offered only to who may do it, by the right of the screen it saves
 * through. Every one ends on a check screen that is ticked before anything is
 * saved.
 */
class Tasks
{
    /** @return array<string, array<string, mixed>> key => {title, sub, icon, color, url: {...}} */
    public static function for(string $portal, $person): array
    {
        $tasks = [];

        try {
            if ($portal === 'staff' && ReceivePayment::available($person)) {
                $tasks['payment'] = [
                    'title' => __('Receive a fee payment'), 'sub' => __('Who, how much, check, save'), 'icon' => 'cash', 'color' => '#0e7490',
                    'url' => [
                        'students' => route('admin.activity.task.payment.students'),
                        'student' => route('admin.activity.task.payment.student', ['student' => '__ID__']),
                        'spread' => route('admin.activity.task.payment.spread'),
                        'save' => route('admin.activity.task.payment.save'),
                    ],
                ];
            }
            if ($portal === 'staff' && CheckReceipts::available($person)) {
                $tasks['receipts'] = [
                    'title' => __('Check parents\' receipts'), 'sub' => __('One by one, the receipt beside the figures'), 'icon' => 'receipt', 'color' => '#15803d',
                    'url' => [
                        'list' => route('admin.activity.task.receipts'),
                        'one' => route('admin.activity.task.receipt', ['submission' => '__ID__']),
                        'approve' => route('admin.activity.task.receipt.approve', ['submission' => '__ID__']),
                        'reject' => route('admin.activity.task.receipt.reject', ['submission' => '__ID__']),
                    ],
                ];
            }
            if ($portal === 'parent' && SendReceipt::available($person)) {
                $tasks['receipt'] = [
                    'title' => __('Send a payment receipt'), 'sub' => __('Paid at the bank or by Mobile Money'), 'icon' => 'camera', 'color' => '#0e7490',
                    'url' => ['setup' => route('parent.activity.receipt'), 'send' => route('parent.activity.receipt.send')],
                ];
            }
        } catch (\Throwable $e) {
            Log::warning('Activity: tasks failed', ['portal' => $portal, 'error' => $e->getMessage()]);

            return [];
        }

        return $tasks;
    }

    public static function currency(): string
    {
        return SchoolSetting::current()?->money_name ?: 'FCFA';
    }

    /** The words of every task, in one place. */
    public static function words(string $portal): array
    {
        $common = [
            'back' => __('Back'), 'next' => __('Next'), 'close' => __('Close'), 'again' => __('Start again'),
            'step' => __('Step :n of :t'), 'loading' => __('Loading…'), 'saving' => __('Saving…'), 'optional' => __('optional'),
            'network' => __('Could not reach the server. Check your connection and try again.'),
            'signed_out' => __('You have been signed out'),
            'overdue' => __('overdue'), 'due' => __('due :date'),
            'need_amount' => __('Type the amount.'), 'need_method' => __('Say how it was paid.'),
        ];

        return $common + ($portal === 'parent' ? static::parentWords() : static::staffWords());
    }

    private static function staffWords(): array
    {
        return [
            // Receive a fee payment
            'p_who' => __('Who is paying?'), 'p_search' => __('Name, matricule or parent\'s phone'),
            'p_most' => __('Owing the most'), 'p_found' => __('Found'), 'p_none' => __('No pupil found.'), 'p_nothing' => __('owes nothing'),
            'p_pay' => __('The payment'), 'p_for' => __('Which fee is it for?'), 'p_amount' => __('Amount received'),
            'p_all' => __('All of it'), 'p_everything' => __('Everything'), 'p_owed_total' => __('Owes :amount in all'),
            'p_nothing_owed' => __('This pupil owes nothing.'),
            'p_method' => __('How did they pay?'), 'p_account' => __('Paid into'), 'p_account_pick' => __('Choose the account'),
            'p_date' => __('Date received'), 'p_note' => __('Note'), 'p_payer' => __('Paid by'),
            'p_ref' => __('Reference'), 'p_ref_help' => __('The transaction ID in the mobile-money message, or the number on the bank slip.'),
            'p_need_ref' => __('A payment that is not cash needs its reference: the transaction ID in the mobile-money message, or the number on the bank slip.'),
            'p_need_account' => __('Choose the cash box or bank account the money was paid into.'),
            'p_need_fee' => __('Choose the fee.'), 'p_need_credit' => __('Tick the box to keep the rest as credit, or lower the amount.'),
            'p_spread' => __('Where the money goes'), 'p_after' => __('left after'), 'p_settled' => __('settled'),
            'p_leftover' => __(':amount is more than everything this pupil owes.'),
            'p_leftover_tick' => __('The family agrees to keep the rest as credit.'),
            'p_check' => __('Check and save'), 'p_check_tick' => __('I have received :amount for :name and the figures above are right.'),
            'p_save' => __('Save the payment'), 'p_done' => __('Payment saved'), 'p_receipt' => __('Print the receipt'),
            'p_owes_now' => __('Still owes :amount'), 'p_owes_none' => __('Owes nothing more'), 'p_another' => __('Receive another payment'),
            'p_credit' => __(':amount kept as credit'),
            'q_reference_checked' => __('One transfer for several pupils'), 'q_place_checked' => __('Yes, this account is right'), 'q_accept_credit' => __('Keep the extra as credit'),

            // Check parents' receipts
            'r_none' => __('No receipt is waiting.'), 'r_of' => __(':n of :t'),
            'r_amount' => __('Amount'), 'r_paid_on' => __('Paid on'), 'r_method' => __('Method'), 'r_bank' => __('Bank'), 'r_ref' => __('Reference'),
            'r_note' => __('Their note'), 'r_sent' => __('Sent'), 'r_parent' => __('Parent'), 'r_file' => __('The receipt'), 'r_open' => __('Open it full size'),
            'r_missing' => __('The receipt file is not on the server.'), 'r_nofile' => __('No receipt file was sent.'),
            'r_effect' => __('If approved'), 'r_owes' => __('owes :amount'), 'r_then' => __('then :amount'),
            'r_approve' => __('Approve'), 'r_refuse' => __('Refuse'), 'r_skip' => __('Skip'), 'r_screen' => __('Open the full page'),
            'r_account' => __('The money came into'), 'r_confirm' => __('Approve this payment'),
            'r_tick' => __('I have seen :amount arrive in :account.'), 'r_tick_noacc' => __('I have checked that :amount was paid.'),
            'r_ref_yes' => __('I checked: it is a different payment'),
            'r_why' => __('Why is it refused? The parent sees this.'),
            'r_reasons' => [__('The receipt cannot be read.'), __('The amount does not match the receipt.'), __('This payment is not in our account.'), __('This receipt was already used.')],
            'r_refuse_go' => __('Refuse this receipt'), 'r_done_all' => __('All the receipts are checked.'),
        ];
    }

    private static function parentWords(): array
    {
        return [
            's_which' => __('What did you pay?'), 's_none' => __('Nothing is owed now, so no receipt is needed.'),
            's_balance' => __('still to pay :amount'), 's_pending' => __('waiting for the bursar'), 's_see' => __('See it'),
            's_how' => __('How you paid'), 's_amount' => __('Amount paid'), 's_method' => __('How did you pay?'), 's_bank' => __('Name of the bank'),
            's_date' => __('Date paid'), 's_ref' => __('Transaction reference'), 's_ref_help' => __('The number on the Mobile Money message or bank slip.'),
            's_photo' => __('Photo of the receipt'), 's_photo_help' => __('Take a clear photo, or choose a PDF (5 MB at most).'),
            's_note' => __('Note for the bursar'), 's_check' => __('Check and send'),
            's_tick' => __('This receipt is mine, and I paid :amount for :fee.'), 's_send' => __('Send to the school'),
            's_sent' => __('Receipt sent'), 's_sent_sub' => __('The bursar will check it. You will see the answer here.'),
            's_view' => __('See the receipt'), 's_recent' => __('Your last receipts'),
            's_state' => ['pending' => __('waiting'), 'approved' => __('approved'), 'rejected' => __('refused')],
            's_need_file' => __('Add a photo or PDF of the receipt.'), 's_too_big' => __('This file is over 5 MB. Take a smaller photo.'),
            's_max' => __('At most :amount, all that is owed'),
        ];
    }
}
