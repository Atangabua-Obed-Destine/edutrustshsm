<?php

/*
|--------------------------------------------------------------------------
| Actions reviewed before they post (paxhitestbed parity, 2026-11-25)
|--------------------------------------------------------------------------
|
| Every route listed here moves money in the books. Its form carries
| data-review="<what the person confirms>", the review dialog replays the
| form's own request in a rolled-back transaction and shows the ledger lines
| it would write (App\Http\Controllers\Admin\ReviewController), and
| confirming adds reviewed=1. App\Http\Middleware\RequireReview refuses a
| listed route without it, so the review cannot be skipped.
|
| Screens with a review of their own (supplier bills and payments, bank
| reconciliation, month close and reopen, journal reversal) enforce it in
| their controllers and are not listed.
|
| route name => what the action is, shown at the top of the review.
*/

return [
    'routes' => [
        // Payroll and staff money
        'admin.payroll.pay' => 'Pay salary',
        'admin.payroll.unpay' => 'Reverse a salary payment',
        'admin.payroll.bulk' => 'Payroll for the ticked staff',
        'admin.tax-remittances.store' => 'Pay tax or social charges over',
        'admin.tax-remittances.void' => 'Reverse a tax payment',
        'admin.staff-loans.store' => 'Give a staff advance or loan',
        'admin.staff-loans.cancel' => 'Cancel a staff advance or loan',

        // Cash boxes and bank accounts
        'admin.payment-account-transfer.store' => 'Transfer between cash and bank accounts',
        'admin.payment-account-transfer.destroy' => 'Undo a transfer between accounts',
        'admin.payment-account.deposit' => 'Deposit into an account',
        'admin.payment-account.withdraw' => 'Withdraw from an account',

        // The general ledger
        'admin.journal-entries.post' => 'Post a journal entry',
        'admin.journal-entries.store' => 'Save and post a journal entry',
        'admin.journal-entries.update' => 'Save and post a journal entry',
        'admin.journal-entries.unpost' => 'Un-post a journal entry',
        'admin.recurring-entries.process' => 'Post a recurring entry',
        'admin.recurring-entries.process-all' => 'Post every recurring entry due',

        // Fixed assets
        'admin.depreciation.post' => 'Post depreciation',
        'admin.depreciation.reverse' => 'Reverse depreciation',
        'admin.fixed-assets.post-due' => 'Post all depreciation due',
        'admin.fixed-assets.dispose' => 'Dispose of an asset',
        'admin.fixed-assets.reverse-all' => 'Reverse all depreciation of an asset',

        // Pupils' credit
        'admin.student-credits.apply' => 'Use a pupil\'s credit on a fee',
        'admin.student-credits.refunds.process' => 'Pay a credit refund',

        // GCE money (2027-01-01)
        'admin.gce.payments.store' => 'Take a GCE payment',
        'admin.gce.payments.refund' => 'Give GCE money back',
        'admin.gce.payments.move' => 'Move GCE Board money to the service charge',
        'admin.gce.payments.reverse' => 'Reverse a GCE payment or refund',
        'admin.gce.board.store' => 'Pay the Board\'s money over',
        'admin.gce.board.reverse' => 'Reverse a payment to the Board',

        // The year end
        'admin.fiscal-years.close' => 'Close the fiscal year',
        'admin.fiscal-years.reopen' => 'Reopen the fiscal year',
        'admin.fiscal-years.allocate-result' => 'Allocate the year\'s result',
        'admin.fiscal-years.allocate-result.undo' => 'Undo the result allocation',
    ],

    /*
     | Bulk payroll posts money only when it pays; generating and approving
     | post nothing and keep their simple confirmation. route => [field, value]
     | that makes the submission a posting one.
     */
    'only_when' => [
        'admin.payroll.bulk' => ['action', 'pay'],
        // Saving a draft moves nothing; "Save and post" does.
        'admin.journal-entries.store' => ['post_now', '1'],
        'admin.journal-entries.update' => ['post_now', '1'],
    ],
];
