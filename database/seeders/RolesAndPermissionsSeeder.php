<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

class RolesAndPermissionsSeeder extends Seeder
{
    /**
     * What the accountant prepares but the admin authorises (paxhitestbed
     * parity); kept in step with migrations 2026_11_25_400000,
     * 2026_12_24_200000 and 2026_12_25_100000.
     */
    public const SECOND_PAIR_OF_EYES = [
        'payroll.approve',
        'journal-entry.post', 'journal-entry.unpost', 'journal-entry.reverse',
        'supplier-bill.approve', 'supplier-bill.void',
        'bank-reconciliation.complete',
        'fiscal-year.close', 'fiscal-year.delete',
        'tax-remittance.void',
        'student-credit.approve-refund',
        'fee-discount.approve', 'fee-discount.delete',
    ];

    /** Rights of the GCE centre, given to no role by default. */
    public const GCE_CENTRE = [
        'gce-external.view' => 'See outside candidates',
        'gce-external.enter' => 'Enter outside candidates',
        'gce-money.collect' => 'Take GCE payments',
        'gce-money.manage' => 'Refunds, reversals and paying the Board',
        'gce-rules.override' => 'Enter a candidate the rules would refuse',
        'gce-centre.setting' => 'GCE centre settings',
    ];

    /**
     * Rights whose bare verb reads wrongly on the Roles screen: in French
     * "Mark" is a school mark and "Report" a report card. Kept in step with
     * migration 2026_12_24_250000.
     */
    public const DISPLAY_NAMES = [
        'data-migration.view' => 'See the data migration steps',
        'data-migration.import' => 'Import what the school kept on paper',
        'data-migration.sign-off' => 'Sign that the figures agree',
        'hourly-attendance.mark' => 'Mark lessons',
        'hourly-attendance.report' => 'Monthly report',
        'whatsapp.setting' => 'Settings',
        'licence.enter' => 'Enter a code',
        'parent-portal.impersonate' => 'See the portal as the parent',
        'academic-analytics.follow-up' => 'Follow up',
    ];

    public function run(): void
    {
        // ── Define all permissions grouped by module ──
        $groups = [
            'Dashboard' => ['view'],
            'Academic Session' => ['view', 'create', 'edit', 'delete'],
            'Term' => ['view', 'create', 'edit', 'delete'],
            'Exam Sequence' => ['view', 'create', 'edit', 'delete'],
            'Form' => ['view', 'create', 'edit', 'delete'],
            'Stream' => ['view', 'create', 'edit', 'delete'],
            'Subject' => ['view', 'create', 'edit', 'delete'],
            'Subject Enrollment' => ['view', 'enroll', 'drop'],
            'Sequence Enrollment' => ['view', 'enroll'],
            'Class Section' => ['view', 'create', 'edit', 'delete'],
            'Classroom' => ['view', 'create', 'edit', 'delete'],
            'Batch' => ['view', 'create', 'edit', 'delete'],
            'Admission' => ['view', 'accept', 'reject', 'enrol', 'delete'],
            'ID Card' => ['view', 'print', 'settings'],
            'Student' => ['view', 'create', 'edit', 'delete', 'import', 'export'],
            'Group Enrol' => ['view', 'enrol'],
            'Subject Add/Drop' => ['view', 'add', 'drop'],
            'Bulk Upload' => ['view', 'upload'],
            'Exam Schedule' => ['view', 'create', 'edit', 'delete'],
            'Marks Entry' => ['view', 'enter', 'edit'],
            'Exam Publishing' => ['view', 'publish', 'unpublish'],
            'Report Card' => ['view', 'print'],
            // Holding results back, correcting a mark after approval, and the
            // mark-entry deadline. Its own group: teachers hold the whole of
            // Marks Entry and Report Card, and must not hold these.
            'Results Control' => ['withhold', 'correct', 'deadline'],
            'GCE Registration' => ['view', 'create', 'edit', 'delete', 'export'],
            'Fee Category' => ['view', 'create', 'edit', 'delete'],
            'Fee Structure' => ['view', 'create', 'edit', 'delete'],
            'Fee Collection' => ['view', 'collect', 'receipt'],
            'Payment Plan' => ['view', 'create', 'cancel'],
            'Quick Assign Fee' => ['view', 'assign'],
            'Assignment History' => ['view', 'edit', 'transfer', 'delete'],
            'Fee Discount' => ['view', 'create', 'edit', 'delete', 'approve'],
            'Fee Fine' => ['view', 'create', 'edit', 'delete'],
            'Student Credit' => ['view', 'apply', 'request-refund', 'approve-refund', 'process-refund'],
            'Fee Report' => ['view', 'export'],
            'Payment' => ['view', 'refund', 'reverse'],
            'Attendance' => ['view', 'mark', 'edit', 'report'],
            'Class Schedule' => ['view', 'create', 'edit', 'delete'],
            'Teacher Routine' => ['view'],
            'Promotion' => ['view', 'process'],
            'Report & Analytics' => ['view', 'export'],
            'Staff' => ['view', 'create', 'edit', 'delete'],
            'Role & Permission' => ['view', 'create', 'edit', 'delete'],
            'School Settings' => ['view', 'edit'],
            // "Ask" in the activity bubble: who may use it and how often (migration 2026_12_26_100000).
            'Activity Bubble' => ['view', 'edit'],
            'WhatsApp' => ['view', 'send', 'setting'],
            'Licence' => ['view', 'enter'],

            // ── Finance: Accounts & Treasury ──
            'Income' => ['view', 'create', 'edit', 'delete'],
            'Income Category' => ['view', 'create', 'edit', 'delete'],
            'Expense' => ['view', 'create', 'edit', 'delete'],
            'Expense Category' => ['view', 'create', 'edit', 'delete'],
            'Outcome' => ['view'],
            'Payment Account' => ['view', 'create', 'edit', 'delete', 'deposit', 'withdraw', 'recompute'],
            'Fund Transfer' => ['view', 'create', 'delete'],
            'Payment Account Report' => ['view', 'link'],
            'Daybook' => ['view', 'export'],

            // ── Budget ──
            'Budget' => ['view', 'create', 'edit', 'delete', 'approve', 'revise'],
            'Budget Line' => ['view', 'edit'],
            'Budget Sheet' => ['view', 'edit', 'approve', 'export'],
            'Budget Allocation' => ['view', 'create', 'edit', 'delete'],
            'Budget Report' => ['view', 'export'],

            // ── OHADA Accounting ──
            'Chart of Accounts' => ['view', 'create', 'edit', 'delete'],
            'Fiscal Year' => ['view', 'create', 'close', 'delete'],
            'Journal Entry' => ['view', 'create', 'post', 'unpost', 'reverse', 'delete'],
            'Recurring Entry' => ['view', 'create', 'edit', 'delete', 'process'],
            'General Ledger' => ['view', 'export'],
            'Account Mapping' => ['view', 'edit', 'post'],
            'Accounting Report' => ['view', 'export'],
            'Fixed Asset' => ['view', 'create', 'edit', 'delete', 'depreciate', 'dispose'],
            // What the school owes its suppliers, and the bank statement checked line by line.
            'Supplier' => ['view', 'create', 'edit'],
            'Supplier Bill' => ['view', 'create', 'approve', 'pay', 'void'],
            'Bank Reconciliation' => ['view', 'create', 'complete', 'delete'],

            // ── HR / Payroll ──
            'Department' => ['view', 'create', 'edit', 'delete'],
            'Designation' => ['view', 'create', 'edit', 'delete'],
            'Work Shift Type' => ['view', 'create', 'edit', 'delete'],
            'Allowance Type' => ['view', 'create', 'edit', 'delete'],
            'Deduction Type' => ['view', 'create', 'edit', 'delete'],
            'Tax Group' => ['view', 'create', 'edit', 'delete'],
            'Tax Setting' => ['view', 'create', 'edit', 'delete'],
            'Staff Leave' => ['view', 'create', 'approve', 'delete'],
            'Staff Attendance' => ['view', 'mark', 'report'],
            // The lessons given by staff paid by the hour: these are their pay.
            'Hourly Attendance' => ['view', 'mark', 'report'],
            'Leave Type' => ['view', 'create', 'edit', 'delete'],
            'Payroll' => ['view', 'generate', 'approve', 'pay', 'unpay', 'report', 'settings'],
            'Staff Loan' => ['view', 'create', 'cancel'],
            'Staff Tax Report' => ['view', 'export'],
            'Tax Remittance' => ['view', 'create', 'void'],

            // ── Platform ──
            'Branch' => ['view', 'create', 'edit', 'assign'],
            // `link` moves a child between parents and `merge` folds two
            // parent records into one; neither is an ordinary edit.
            // `impersonate` sees the portal as one parent sees it, read only.
            'Parent Portal' => ['view', 'invite', 'password', 'revoke', 'edit', 'link', 'merge', 'impersonate'],
            'Parent Payment' => ['view', 'approve', 'reject'],
            'PTA' => ['view', 'create', 'edit', 'delete'],
            // Writing a notice and putting it in front of every parent in the
            // school are different acts, so publishing is its own permission.
            'Announcement' => ['view', 'create', 'edit', 'publish', 'delete'],
            'Event' => ['view', 'create', 'edit', 'delete'],
            // Reading the school's own results back to it. Separate from
            // marks entry: a head of department should see the picture
            // without being able to change a mark.
            // `follow-up` records what the school does about a finding of the
            // Performance page (migration 2026_12_29_100000).
            'Academic Analytics' => ['view', 'export', 'follow-up'],
            // Filling in the awards is the work of the meeting; closing it
            // freezes the figures onto the record and is the head's act.
            'Class Council' => ['view', 'create', 'edit', 'conclude', 'delete'],
            // Recording an exit takes a pupil off every class list and fee
            // report in the school, which is not the same act as editing them.
            'Student Exit' => ['view', 'create', 'readmit'],
            // A school year from before the system: recorded from the paper,
            // and verified against it by someone other than who entered it.
            'Past Year' => ['view', 'record', 'verify'],
            // Bringing in a school already running: importing what it kept on
            // paper, and the head's signature that the figures agree.
            'Data Migration' => ['view', 'import', 'sign-off'],
            // Boarding houses: viewing, setting up houses and rooms, and placing
            // boarders are separate, so a house master can place without redrawing.
            'Boarding' => ['view', 'manage', 'allocate'],
            'Audit Log' => ['view', 'export'],

            // Connection settings for the body's EdutrustPay console. Viewing,
            // changing and testing are separate: the credentials decide whose
            // figures reach the body, and changing one silently stops reporting.
            'EdutrustPay Reporting' => ['view', 'edit', 'test'],
        ];

        $allPermissions = [];
        foreach ($groups as $group => $actions) {
            foreach ($actions as $action) {
                $slug = strtolower(str_replace([' ', '&', '/'], ['-', 'and', '-'], $group));
                $name = $slug . '.' . $action;
                $allPermissions[] = Permission::firstOrCreate(
                    ['name' => $name],
                    [
                        'display_name' => self::DISPLAY_NAMES[$name] ?? ucfirst($action),
                        'group_name' => $group,
                    ]
                );
            }
        }

        // GCE centre rights (2027-01-01): outside candidates' personal data,
        // GCE money and overriding the Board's rules. Given to no role: the
        // school decides who holds them. Kept in step with migration
        // 2027_01_01_200000.
        foreach (self::GCE_CENTRE as $name => $shown) {
            Permission::firstOrCreate(['name' => $name], ['display_name' => $shown, 'group_name' => 'GCE Centre']);
        }

        // ── Create system roles ──
        $superAdmin = Role::firstOrCreate(
            ['name' => 'super_admin'],
            ['display_name' => 'Super Admin', 'description' => 'Full system access with all permissions.', 'is_system' => true]
        );

        $admin = Role::firstOrCreate(
            ['name' => 'admin'],
            ['display_name' => 'Admin', 'description' => 'Administrative access to most features.', 'is_system' => true]
        );

        $accountant = Role::firstOrCreate(
            ['name' => 'accountant'],
            ['display_name' => 'Accountant', 'description' => 'Manages fees, payments, and financial reports.', 'is_system' => true]
        );

        $teacher = Role::firstOrCreate(
            ['name' => 'teacher'],
            ['display_name' => 'Teacher', 'description' => 'Manages marks, attendance, and class activities.', 'is_system' => true]
        );

        $librarian = Role::firstOrCreate(
            ['name' => 'librarian'],
            ['display_name' => 'Librarian', 'description' => 'Manages library resources.', 'is_system' => true]
        );

        $receptionist = Role::firstOrCreate(
            ['name' => 'receptionist'],
            ['display_name' => 'Receptionist', 'description' => 'Handles admissions and front desk operations.', 'is_system' => true]
        );

        // ── Assign permissions ──
        // Super Admin gets ALL permissions
        $superAdmin->permissions()->sync(
            collect($allPermissions)->pluck('id')
        );

        // Admin gets everything except Role & Permission management
        $admin->permissions()->sync(
            collect($allPermissions)->reject(fn ($p) => str_starts_with($p->name, 'role-and-permission.'))->pluck('id')
        );

        // Accountant gets the whole money surface: fees, treasury, budget, OHADA
        // and payroll — the modules the finance route group actually serves.
        $feeGroups = [
            'Dashboard',
            // Fees
            'Fee Category', 'Fee Structure', 'Fee Collection', 'Payment Plan',
            'Quick Assign Fee', 'Assignment History', 'Fee Discount', 'Fee Fine', 'Student Credit', 'Fee Report', 'Payment',
            // Accounts & treasury
            'Income', 'Income Category', 'Expense', 'Expense Category', 'Outcome',
            'Payment Account', 'Fund Transfer', 'Payment Account Report', 'Daybook',
            // Budget
            'Budget', 'Budget Line', 'Budget Sheet', 'Budget Allocation', 'Budget Report',
            // OHADA
            'Chart of Accounts', 'Fiscal Year', 'Journal Entry', 'Recurring Entry', 'General Ledger', 'Account Mapping',
            'Accounting Report', 'Fixed Asset', 'Supplier', 'Supplier Bill', 'Bank Reconciliation',
            // Payroll
            'Payroll', 'Staff Loan', 'Staff Tax Report', 'Tax Remittance', 'Tax Group', 'Tax Setting',
            'Allowance Type', 'Deduction Type',
            // Parent-submitted payments land in the accountant's queue
            'Parent Payment',
        ];
        $accountant->permissions()->sync(
            collect($allPermissions)
                // The accountant enters; the admin is the second pair of eyes:
                // approving a payslip or a bill, posting or reversing an entry,
                // completing a reconciliation, closing a month (paxhitestbed parity).
                ->filter(fn ($p) => (in_array($p->group_name, $feeGroups) && ! in_array($p->name, self::SECOND_PAIR_OF_EYES, true)) || $p->name === 'student.view')
                ->pluck('id')
        );

        // Teacher gets academic/exam + attendance + student view + dashboard
        $teacherGroups = ['Dashboard', 'Marks Entry', 'Attendance', 'Report Card', 'Exam Schedule', 'Teacher Routine', 'Class Schedule'];
        $teacher->permissions()->sync(
            collect($allPermissions)->filter(fn ($p) => in_array($p->group_name, $teacherGroups) || $p->name === 'student.view' || $p->name === 'subject.view')->pluck('id')
        );

        // Receptionist gets admissions + student create + dashboard
        $receptionistGroups = ['Dashboard', 'Admission', 'Student', 'ID Card'];
        $receptionist->permissions()->sync(
            collect($allPermissions)->filter(fn ($p) => in_array($p->group_name, $receptionistGroups))->pluck('id')
        );
    }
}
