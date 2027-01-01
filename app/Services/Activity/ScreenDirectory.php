<?php

namespace App\Services\Activity;

/**
 * Staff screens by what they are for. "Ask" offers the ones the person may
 * open (App\Support\ScreenAccess, as the menu) when they ask where to do
 * something; it never names a screen their role does not open.
 */
class ScreenDirectory
{
    /** @return array<string, array{0: string, 1: string}> route => [its name in the menu, what it is for] */
    public static function screens(): array
    {
        return [
            // Pupils
            'admin.admissions.applications.index' => ['Applications', 'Applications for admission: review, accept or refuse them, and enrol those accepted.'],
            'admin.admissions.id-cards.index' => ['ID Cards', 'Print pupils\' ID cards.'],
            'admin.students.create' => ['New Registration', 'Register a new pupil.'],
            'admin.students.index' => ['Student List', 'Find a pupil; open their record, class, parents and papers.'],
            'admin.class-list.index' => ['Class List', 'The list of a class, to print or export.'],
            'admin.students.archive' => ['Former Pupils', 'Pupils who left or finished.'],
            'admin.group-enrol.index' => ['Group Enrol', 'Place many pupils in a class at once.'],
            'admin.subject-add-drop.index' => ['Subject Add/Drop', 'Add or drop subjects for pupils.'],
            'admin.bulk-upload.index' => ['Bulk Upload', 'Import pupils from a file.'],
            'admin.promotion.index' => ['Promotion', 'Move pupils to the next class at the end of the year.'],
            'admin.issued-documents.index' => ['Certificates issued', 'Certificates and records the school has issued.'],
            'admin.teaching-assignments.index' => ['Who Teaches What', 'Which teacher teaches which subject in each class, and class teachers.'],
            'admin.staff-duties.index' => ['Staff Duties', 'Who types the marks of classes they do not teach, from the paper mark sheets.'],
            // Marks and results
            'admin.marks.index' => ['Marks Entry', 'Enter marks of a class and send them in.'],
            'admin.nursery.index' => ['Nursery Assessment', 'Assess nursery children by competence.'],
            'admin.exam-schedules.index' => ['Exam Schedule', 'Dates, times and rooms of exams.'],
            'admin.exam-publishing.index' => ['Exam Publishing', 'See which marks are in, approve them, set dates for marks, publish results.'],
            'admin.report-cards.index' => ['Report Cards', 'See and print report cards.'],
            'admin.councils.index' => ['Class Councils', 'Class council decisions for each pupil.'],
            'admin.documents.marksheet' => ['Class Marksheet', 'All the marks of a class on one sheet.'],
            'admin.transcripts.print' => ['Transcripts', 'A transcript of every subject over the years of a cycle, for a whole class.'],
            'admin.transcripts.index' => ['Set up transcripts', 'Which transcripts the school gives out: their titles, exams and classes.'],
            'admin.analytics.index' => ['Academic Analytics', 'How classes and subjects perform.'],
            'admin.gce.sessions.index' => ['GCE Registration', 'Register candidates for the GCE.'],
            'admin.gce.follow-up' => ['GCE follow-up', 'What is still to do in each GCE series: fees, entries not sent, papers, certificates, Board money.'],
            'admin.gce.external.index' => ['GCE outside candidates', 'People from outside who register for the GCE at this centre.'],
            'admin.gce.settings' => ['GCE settings', 'Whether the school is an approved GCE centre, and the accounts GCE money is kept on.'],
            'admin.past-years.index' => ['Past Years', 'Record a school year from before this system.'],
            // Registers and timetables
            'admin.attendance.index' => ['Mark Attendance', 'Take the daily register of a class.'],
            'admin.attendance.report' => ['Attendance Report', 'Absences over a period.'],
            'admin.timetable.class-schedule' => ['Class Schedules', 'The timetable of each class.'],
            'admin.timetable.teacher-schedule' => ['Teacher Routines', 'The timetable of a teacher.'],
            'admin.boarding.index' => ['Boarding', 'Houses, rooms and beds.'],
            // Fees
            'admin.collect-fees.index' => ['Collect Fees', 'Receive a fee payment at the counter and print the receipt.'],
            'admin.payments.index' => ['Payments', 'Every fee payment received; reverse one recorded by mistake.'],
            'admin.parent-payments.index' => ['Payment Submissions', 'Check the receipts parents send in and approve or refuse them.'],
            'admin.whatsapp.index' => ['WhatsApp messages', 'Lists to check before they go, what became of each message, and what parents wrote back.'],
            'admin.whatsapp.families' => ['Who agreed to WhatsApp', 'Write down which parents said the school may write to them.'],
            'admin.payment-plans.index' => ['Payment Plans', 'Agree instalments with a family.'],
            'admin.fee-structures.index' => ['Fee Structures', 'What each class pays, and the dates.'],
            'admin.quick-assign.create' => ['Quick Assign', 'Bill one pupil a fee.'],
            'admin.assignment-history.index' => ['Assignment History', 'What each pupil was billed, and bills to look at again.'],
            'admin.fee-discounts.index' => ['Discounts & Waivers', 'Ask for or approve a discount.'],
            'admin.fee-fines.index' => ['Late Fees', 'Fines for paying late.'],
            'admin.student-credits.index' => ['Student Credits', 'Money held for a pupil, and refunds.'],
            'admin.fee-reports.defaulters' => ['Fee Defaulters', 'Who owes fees, and how much.'],
            'admin.fee-reports.index' => ['Fee Reports', 'Fees billed, paid and owed.'],
            // Money
            'admin.daybook.index' => ['Cash Book', 'Money in and out, day by day.'],
            'admin.account.income.index' => ['Income List', 'Record and see income other than fees.'],
            'admin.account.expense.index' => ['Expense List', 'Record and see expenses.'],
            'admin.payment-account.index' => ['Payment Accounts', 'Cash boxes and bank accounts, with their balances.'],
            'admin.payment-account-transfer.index' => ['Fund Transfers', 'Move money between the cash box and the bank.'],
            'admin.budget.index' => ['Budgets', 'Plan and follow spending.'],
            'admin.journal-entries.index' => ['Journal Entries', 'Entries in the ledger.'],
            'admin.supplier-bills.index' => ['Supplier Bills', 'What the school owes suppliers.'],
            'admin.bank-reconciliations.index' => ['Bank Reconciliation', 'Check the books against the bank statement.'],
            'admin.accounting-reports.index' => ['Accounting Reports', 'Balance sheet, income statement, trial balance.'],
            // Staff
            'admin.staff.index' => ['Staff List', 'Members of staff and their records.'],
            'admin.payroll.index' => ['Payrolls', 'Make, approve and pay salaries.'],
            'admin.leaves.index' => ['Staff Leave', 'Leave asked for and granted.'],
            'admin.staff-attendance.index' => ['Staff Attendance', 'The staff register.'],
            'admin.staff-loans.index' => ['Staff loans', 'Advances and loans to staff.'],
            // Families
            'admin.parent-portal.index' => ['Parent Accounts', 'Invite parents to the portal, or take access away.'],
            'admin.pta.index' => ['PTA Management', 'PTA meetings, levies and payments.'],
            'admin.announcements.index' => ['Notice Board', 'Write to parents or staff.'],
            'admin.events.index' => ['School Calendar', 'Events and holidays.'],
            // The school
            'admin.users.index' => ['Login Accounts', 'Who can sign in; reset a password.'],
            'admin.roles.index' => ['Roles & Permissions', 'What each role may do.'],
            'admin.sessions.index' => ['Sessions', 'School years, and which one is current.'],
            'admin.terms.index' => ['Terms', 'Terms and their dates.'],
            'admin.term-change.index' => ['Change of term', 'What is left before the next term or year, and the change itself.'],
            'admin.class-sections.index' => ['Class Sections', 'Classes and their class teachers.'],
            'admin.subjects.index' => ['Subjects', 'Subjects and their coefficients.'],
            'admin.settings.index' => ['School Settings', 'The school\'s name, logo, grading and other choices.'],
            'admin.report-card-layout.edit' => ['Arrange the report card', 'What is printed on report cards, where, and in which words, per level or class.'],
            'admin.activity-settings.index' => ['Activity bubble', 'Switch "Ask" on or off and set its limits.'],
            'admin.licence.show' => ['Licence', 'Until when the school is licensed, for how many pupils, and where a new code is entered.'],
            'admin.whatsapp-settings.show' => ['WhatsApp settings', 'Which messages go to families, when, and the school\'s number.'],
            'admin.backups.index' => ['Backups', 'Copies of the database.'],
            'admin.audit-log.index' => ['Audit Log', 'Who changed what, and when.'],
        ];
    }
}
