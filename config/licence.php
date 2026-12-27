<?php

/*
 * The school's licence (App\Services\Licence). One code opens one school year
 * for a number of pupils. When it has run out the school can still sign in
 * and read everything; it can no longer add or change anything.
 */
return [
    // Who may sign a school's list of codes: the public half of EdutrustPay's
    // key, one file for each. The private half never leaves EdutrustPay.
    'keys' => resource_path('licence'),

    // A new school works this long before it needs its first code.
    'trial_days' => 30,

    // The end is announced this long before, and the school goes on working
    // this long after.
    'remind_days' => 30,
    'grace_days' => 30,

    // More pupils than paid for: this many in a hundred, and at least this many.
    'over_percent' => 5,
    'over_least' => 5,

    // FCFA for one pupil and one year, when the school's list names no price.
    'rates' => ['nursery_primary' => 500, 'secondary' => 1000],

    // What a school without a licence may still send. Everything else that is
    // not a plain page is an operation and is refused.
    'open' => [
        // The licence itself.
        'admin.licence.*',
        // Coming in, going out, one's own password and language.
        'login', 'login.*', 'logout', 'password.*', 'account.password', 'lang.switch',
        'parent.login.submit', 'parent.logout', 'parent.password.update', 'apply.login.submit', 'apply.logout', 'apply.password.update',
        'admin.level-context.switch', 'admin.branch-context.switch', 'admin.keep-alive',
        // Seeing the parent portal as a parent only reads (App\Support\StaffAsParent).
        'admin.parent-portal.impersonate', 'parent.leave-impersonation',
        // Papers and questions that are asked for with a form.
        'admin.admissions.id-cards.print', 'admin.staff.id-cards.print', 'admin.daybook.analysis.pdf',
        'admin.report-cards.bulk-download', 'admin.report-card-layout.sample',
        'admin.activity.ask', 'parent.activity.ask', 'apply.activity.ask',
        // The school's data stays the school's: backups go on.
        'admin.backups.*',
        // The reports EdutrustPay counts the pupils from.
        'admin.edutrustpay.send-now', 'admin.edutrustpay.test',
        // A parent who writes STOP on WhatsApp is heard.
        'whatsapp.webhook.receive',
    ],

    // Parts of the system that can be sold apart. They are part of every
    // licence unless the school's list says otherwise.
    'items' => [
        'whatsapp' => ['name' => 'WhatsApp messages', 'routes' => ['admin.whatsapp.*', 'admin.whatsapp-send.*', 'admin.whatsapp-settings.*']],
        'boarding' => ['name' => 'Boarding', 'routes' => ['admin.boarding.*']],
        'payroll' => ['name' => 'Payroll', 'routes' => ['admin.payroll.*', 'admin.staff-loans.*', 'admin.tax-remittances.*']],
        'parents' => ['name' => 'Parent portal', 'routes' => ['parent.*']],
        'admissions' => ['name' => 'Online admissions', 'routes' => ['apply.*']],
    ],

    // Tests of the licence switch it on; every other test works without one.
    'in_tests' => false,
];
