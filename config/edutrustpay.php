<?php

return [

    /*
    |--------------------------------------------------------------------------
    | EdutrustPay reporting client
    |--------------------------------------------------------------------------
    |
    | This school PUSHES a signed summary of each calendar month, and its full
    | daybook with the names on each line, to its body's EdutrustPay console.
    | Nothing reaches in here: outbound HTTPS only, no
    | inbound endpoint, no database access from that side.
    |
    */

    'enabled' => env('EDUTRUSTPAY_ENABLED', false),

    'endpoint' => env('EDUTRUSTPAY_ENDPOINT'),

    /*
    |--------------------------------------------------------------------------
    | Branches are separate institutions
    |--------------------------------------------------------------------------
    |
    | This system is multi-branch, and a branch is a school: ST JEROME is not the
    | same institution as a second campus enrolled later. Each therefore needs
    | its own credentials and its own reference on the platform.
    |
    | The mapping is REQUIRED rather than optional, and there is deliberately no
    | "report everything together" fallback. Merging two campuses into one report
    | would silently combine separate schools' money into a figure that describes
    | neither, and it would look completely normal on the console.
    |
    | Keyed by branch id:
    |
    |   1 => ['ref' => '...', 'key_id' => '...', 'secret' => '...'],
    |
    */

    'branches' => [
        (int) env('EDUTRUSTPAY_BRANCH_ID', 1) => [
            'ref' => env('EDUTRUSTPAY_INSTITUTION_REF'),
            'key_id' => env('EDUTRUSTPAY_KEY_ID'),
            'secret' => env('EDUTRUSTPAY_SECRET'),
        ],
    ],

    'timeout' => (int) env('EDUTRUSTPAY_TIMEOUT', 30),

    // For what the console itself fails on. Without an answer from it, everything waits.
    'max_attempts' => (int) env('EDUTRUSTPAY_MAX_ATTEMPTS', 12),

    'backoff_minutes' => [1, 5, 15, 60, 240, 720],

    /*
    |--------------------------------------------------------------------------
    | The language the school writes to its body in
    |--------------------------------------------------------------------------
    |
    | Headings and descriptions of the daybook, whoever starts the sending: the
    | nightly run, or someone whose own screens are in the other language.
    |
    */

    'locale' => env('EDUTRUSTPAY_LOCALE', env('APP_LOCALE', 'en')),

    /*
    |--------------------------------------------------------------------------
    | The parts of the monthly report
    |--------------------------------------------------------------------------
    |
    | Every part this system can work out. Being on this list does not mean it is
    | sent: each month, a part goes only when the records behind it are there for
    | that month, and otherwise it is left out with the reason in words. The
    | console then shows "doesn't send this", never zero. The decision is made in
    | one place, PeriodReportBuilder::part(); the settings page, the command and
    | `php artisan edutrustpay:doctor` show what it decided and why.
    |
    |   ledger       Income and spending by OHADA group, cash at the start and at
    |                the end, control totals. From the month's first posted
    |                journal entry on. A school that keeps no books sends none.
    |   integrity    With the ledger: a fingerprint of its lines, entries
    |                reversed, entries added after the month ended.
    |   payroll      From the first salary paid through payroll on: what staff
    |                cost, and tax and social insurance not yet paid over.
    |   payables     Suppliers' bills, or else the suppliers' accounts (40).
    |   bank_recon   Only for a month whose bank statement was checked.
    |   enrolment    Fees billed, all the money received for fees, the part of
    |                the bills paid and the share of cash, once a fee has been
    |                billed and money received.
    |   receivables  What pupils owed at month end, once a fee has been billed.
    |   fees         The same for the school year, form by form.
    |   fees_charged Fee structures and bills, per form, no student named.
    |   students     Each student once, per form.
    |   staff        Number, name, department and post. Never pay.
    |
    | There is no "budget" here on purpose: the budget goes line by line as its
    | own document (edutrustpay:budget-sheet), and two totals beside it would be
    | a second version of the same thing.
    |
    | Take a line out to stop sending that part whatever the records say.
    |
    */

    'capabilities' => [
        'ledger',
        'integrity',
        'payroll',
        'payables',
        'bank_recon',
        'enrolment',
        'receivables',
        'fees',
        'fees_charged',
        'students',
        'staff',
    ],

];
