# The accountant's guide

How the school's books work in EduTrust, what to do each day, month and year,
and every report the system gives you: what it answers, where its figures
come from, and what it must agree with.

The books follow SYSCOHADA, on the standard numbering of the 2017 revision
(section 8). Amounts are in FCFA, printed without decimals.

---

## 1. How the books are kept

Everything ends up as **posted journal entries** in the ledger. Most are
written for you when a record is saved; a few you enter by hand.

| What happens | Where you record it | What the ledger gets |
|---|---|---|
| A pupil pays a fee | Fees → Collect fees | Dr the cash box or bank it was paid into (5xx) / Cr the fee category's income (7xx), for the amount allocated to each fee. With fees on accrual (section 6): Cr **411** instead |
| A pupil pays more than is owed | the same receipt | the excess is held for the pupil: Dr cash / Cr **419** |
| A pupil's credit pays a fee | Fees → Student credits → Apply | Dr 419 / Cr income (on accrual: Cr 411). No cash moves |
| A credit is refunded | Student credits → Refund (request, approve, process) | Dr 419 / Cr cash |
| A fee from a year recorded from paper is collected | Fees → Collect fees | Dr cash / Cr **411**: it was that year's income, carried in the opening balances |
| A receipt from before the school used EduTrust | Fees → method "Paid before the system" | nothing: the old books carry it |
| Other income (hall hire, donation) | Accounts → Income | Dr cash / Cr the category's income account |
| A cash expense | Accounts → Expense | Dr the category's expense account / Cr cash |
| A supplier invoice | Accounting → Supplier Bills (draft, then approve) | Dr the category's expense account / Cr **401** |
| Paying a supplier | Supplier Bills → Pay a supplier | Dr 401 / Cr bank or cash |
| Payroll paid | HR → Payroll → Pay | salaries (661), employer charges (664), tax withheld to the State (447), CNPS (431), deductions owed to others (423), advances repaid (421), net pay from the bank |
| Tax or CNPS paid over | HR → Tax remittances | Dr 447 or 431 / Cr bank |
| A staff advance or loan | HR → Staff loans | Dr 421 / Cr cash; repaid through payroll |
| Money moved between cash box and bank | Accounts → Fund transfers | Dr one 5xx / Cr another |
| Bank charges or interest on the statement | Accounting → Bank Reconciliation | through an expense or income category, so the budget sees it |
| Depreciation, disposals | Accounting → Fixed Assets | Dr 68x / Cr 28x; a disposal through 81x / 82x |
| Accruals, corrections, opening balances | Accounting → Journal Entries | as you enter them |

Each fee, income and expense category carries a **mapping**: the ledger
account it posts to and the budget line it counts on (Accounting →
Transaction Mappings). **An unmapped category is refused, not guessed**: the
record is saved, nothing is posted, and Ledger Health lists it until you map
it and press *Post to Ledger* on the Unmapped screen.

Each cash box and bank account (Accounts → Payment Accounts) is **linked to
its ledger account** (571 cash, 521 bank, 552 mobile money), so money posts to
the account it really went into and Ledger Health can compare each cash book
with its ledger account.

### Rules the system enforces

- **Every entry balances** and posts only to detail accounts.
- **A closed month or year accepts nothing.** A receipt, expense or other
  record dated in a closed month is posted on the day it is recorded instead,
  and its description says so. An entry you type yourself into a closed month
  is refused.
- **Nothing posted is deleted.** A mistake is corrected by a reversing entry,
  dated in the original's month while that month is open, otherwise today.
- **Every action that posts money is reviewed first.** The review runs the
  action for real, undoes it, and shows you the exact ledger lines and what
  else changes. Confirm is offered only once you tick that you checked it,
  and the server refuses the action without that review.

---

## 2. The routine

### Every day
1. Take fee payments and give the receipt.
2. Record other income and cash expenses.
3. Enter supplier invoices as they arrive (Supplier Bills → New bill → *Save
   and review for approval*).
4. Look at **Ledger Health** (Accounting → Reports → Ledger Health). Every
   line should read OK. Anything red is money on one side of the books and not
   the other.

### Every week
1. Pay suppliers that are due. **Supplier aging** shows what is due and
   overdue.
2. Bank the cash box (Accounts → Fund transfers).
3. Look at who has not paid (Daybook → Analysis → who has paid) and follow up
   the largest debts.

### Every month
1. **Reconcile each bank, cash and mobile money account** (Accounting → Bank
   Reconciliation): enter the statement's closing balance, tick the movements
   that appear on it, post any charges or interest from the same screen, and
   complete it when the difference is nil.
2. **Accruals.** Costs incurred but not yet invoiced: Dr expense / Cr 408.
   Prepaid costs: Dr 476. Income received in advance (fees for next year):
   Cr 477. Reverse each on the first day of the next month (open the entry →
   *Reverse* → choose the date).
3. Check that **Supplier aging ties to account 401** (difference 0).
4. Check the **budget sheet against the ledger** (Accounting → Financial
   Health → Budget sheet against the ledger): every difference must be named,
   and *unexplained* must be 0.
5. Read **Financial Health**.
6. Print the **trial balance, income statement and balance sheet**.
7. **Close the month** (Accounting → Fiscal Years → *Months*). Months close in
   order. The review warns of anything not yet posted, supplier bills still in
   draft, and bank accounts not reconciled to the month's end.

### At the year end
1. All twelve months closed and every bank account reconciled.
2. Depreciation posted for the year (Accounting → Fixed Assets).
3. **Close the year** (Fiscal Years → Close): the checklist first, then the
   closing entry, which brings classes 6, 7 and 8 to the result (131 profit or
   139 loss).
4. In the new year, **allocate the result** (13 → reserves 11 / retained 12).
5. Export the year's statements.

---

## 3. Every report

*Ledger* reports read posted journal entries and must agree with the trial
balance. *Records* reports read fees, incomes, expenses and payroll directly;
they answer day-to-day questions and are tied to the ledger by the check
named.

### Financial statements

| Report | Where | Answers | Basis | Must agree with |
|---|---|---|---|---|
| **Trial balance** | Accounting → Reports | Does every debit have its credit; each account's balance | Ledger | Debits = credits |
| **General ledger**, account ledger | Accounting → Reports | Every movement on an account, with running balance | Ledger | Trial balance |
| **Income statement** (Compte de résultat) | Accounting → Reports (PDF, Excel) | Income, expenses and the result for a period | Ledger | Classes 6, 7, 8; the result on the balance sheet |
| **Balance sheet** (Bilan) | Accounting → Reports (PDF, Excel) | What the school owns and owes at a date | Ledger | Assets = equity + liabilities, including the year's result |
| **Cash flow statement** | Accounting Reports → Cash flow | Where cash came from and went | Ledger | The change in class 5 |

### Owed to and by the school

| Report | Where | Answers | Basis | Must agree with |
|---|---|---|---|---|
| **Supplier aging** | Supplier Bills → Aging | What is owed to each supplier, by how overdue | Supplier bills | **Account 401**: the difference shown must be 0 |
| **Supplier statement** | Suppliers → Statement | One supplier's bills and payments, with running balance | Supplier bills | The supplier's own statement |
| Payables / receivables aging (ledger) | Accounting Reports | Balances on 40x / 41x by age | Ledger | Trial balance |
| **Student fee aging** | Accounting Reports | Fees still owed, by how overdue | Fee records | Fee reports |
| **Bank reconciliation** | Accounting → Bank Reconciliation | Does the statement agree with the books | Ledger | Nil difference to complete |
| **Daybook** and monthly summary | Accounts → Daybook | Every receipt and payment, day by day, against budget lines | Records | Budget sheet |

### Budget

| Report | Where | Answers | Must agree with |
|---|---|---|---|
| **Budget sheet** | Budget → Budget sheet | Budgeted against actual, line by line | The ledger, through *Budget sheet against the ledger* |
| Budget vs actual | Accounting Reports | The same, as a report | Budget sheet |

### Control screens

| Screen | Answers |
|---|---|
| **Ledger Health** | Records not posted; postings whose amount or date drifted from their record; entries outside their year or month; unbalanced or empty entries; money on headings; reversals with no original; each cash book against its ledger account; supplier bills against 401; (on accrual) 411 against what pupils owe |
| **Months** (Fiscal Years → Months) | Which months are open or closed, who closed them, and every reopen with its reason |
| Transaction Mappings, Unmapped | Which categories post where; what was saved before it had a mapping |

---

## 4. Analysis

**Financial Health** (Accounting → Financial Health), from the books, at any
date:
- cash and bank, and **months of cover** (cash ÷ average monthly spending);
- surplus and margin;
- **payroll as a share of income**;
- **fees collected**: of this school year's fees already due, how much is
  settled (credit used counts; overpayments do not inflate it);
- supplier bills overdue; money held for pupils on 419;
- budget spent against the share of the year gone;
- each with a verdict, then twelve months of trend and this year against last.

**Daybook → Analysis**: cash month by month, where money comes from and goes,
who has paid, the meeting pack and Excel workbook.

---

## 5. Who can do what

Permissions are under Settings → Roles. The accountant role holds the
bookkeeping verbs; approving a payslip stays with the admin.

| Action | Permission |
|---|---|
| Enter, approve, pay and void supplier bills | `supplier-bill.create`, `.approve`, `.pay`, `.void` |
| Reconcile a bank account; complete it | `bank-reconciliation.create`, `.complete` |
| Close and reopen months; close the year | `fiscal-year.close` |
| Reverse a posted manual entry | `journal-entry.reverse` |
| Post and un-post manual entries | `journal-entry.post`, `.unpost` |

---

## 6. Fee money

- A receipt is split across the pupil's fees (**allocations**). Each
  allocation posts on the receipt's own date, into the account the money was
  paid into, against its fee category. A fee paid in October and December
  shows each payment in its own month, in the ledger, the daybook and the
  budget sheet alike.
- Only what is **allocated** is income. Money beyond every fee owed is held
  for the pupil on 419 and becomes income when it pays a fee, or leaves as a
  refund.
- **Fees on accrual** (off until the school switches it on):
  `php artisan fees:accrual --status` shows what would change;
  `--enable` posts every fee owed as Dr 411 / Cr income on the day it was
  assigned and reposts existing payments to settle 411. From then on 411 is
  what pupils owe, and Ledger Health checks it against the fee records.
  `--disable` undoes it. Take a backup first.

---

## 7. Before using a new version

1. Back up the database.
2. `php artisan migrate`.
3. Open Ledger Health and Transaction Mappings: map any category listed as
   unmapped, then post them from the Unmapped screen.
4. Link each cash box and bank account to its ledger account (Payment
   Accounts → edit).

---

## 8. The chart of accounts: standard SYSCOHADA numbers

Since 25 November 2026 the chart uses the standard SYSCOHADA numbers, so the
statements and the annual tax return (DSF) read the way an auditor or the tax
office expects. A new install has them from the start. An existing install
moves over with one command, after a backup:

    php artisan accounts:syscohada            (shows what would change; writes nothing)
    php artisan accounts:syscohada --apply    (renumbers)

Only an account's number and name change. Its postings, balances, category
mappings, cash-book links and tax settings stay attached to it, so no figure
moves. The command stops, changing nothing, if an account it would move has
been renamed by hand to mean something else; settle that one first. Running
it again changes nothing.

| Was | Now | Account |
|---|---|---|
| 701 / 702 / 706 | 7061 / 7062 / 7068 | Tuition / registration / other school fees (services sold, under 706) |
| 421 | 422 | Staff, salaries owed |
| 425 | 421 | Staff advances and loans |
| 428 | 423 | Staff, deductions owed to others (428 is now accrued staff costs) |
| 441 | 442 | State, other taxes |
| 470 | 471 | Sundry debtors and creditors |
| 531 | 552 | Mobile money (electronic money, under 55) |
| 213 / 215 / 218 | 231 / 241 / 244 | Buildings / equipment / furniture |
| 281 | 284 | Accumulated depreciation of equipment (283 added for buildings) |
| 311 | 334 | Office supplies in stock |
| 601 | 6055 | Office supplies |
| 622 | 6051 | Water and electricity |
| 611 | 618 | Travel and transport |
| 621 | 628 | Telecommunications |
| 627 | 638 | Other external charges |

New: 245 transport equipment (vehicles on the old 218 can be moved there with
a journal entry), 283 accumulated depreciation of buildings, and the headings
23, 24, 33, 55, 605 and 706.

Reports printed before the change show the old numbers, so it is best done at
a year end, with the accountant.
