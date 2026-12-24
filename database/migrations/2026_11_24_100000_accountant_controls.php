<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What an accountant needs every month, agreed with paxhitestbed 2026-11-24:
 *
 *   - month controls: who closed a month, when, and why it was reopened;
 *   - supplier bills and the payments that settle them (account 401). What is
 *     still owed on a bill is its total less its live allocations, never a
 *     stored "paid" flag;
 *   - bank reconciliation: statement lines ticked against the ledger;
 *   - the SYSCOHADA accrual accounts month-end adjustments use (408, 476, 477);
 *   - the permissions for all of it.
 *
 * Nothing posted is ever deleted: a bill or a payment is voided with a
 * reversing entry, and the row stays as the audit trail.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounting_periods', function (Blueprint $table) {
            $table->foreignId('closed_by')->nullable()->after('is_closed')->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at')->nullable()->after('closed_by');
            // Every close and reopen, with the reason for a reopen, kept on the month.
            $table->text('closing_note')->nullable()->after('closed_at');
        });

        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('phone', 50)->nullable();
            $table->string('email')->nullable();
            $table->string('address')->nullable();
            // NIU in Cameroon. Free text: formats vary.
            $table->string('tax_number', 64)->nullable();
            // Days from the bill date to the due date; empty means due on the bill date.
            $table->unsignedSmallInteger('payment_terms_days')->nullable();
            $table->string('bank_details')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('supplier_bills', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_id')->constrained('suppliers');
            // 'bill', or 'opening_balance' for what was already owed when the
            // school started: paid and aged like a bill, but last year's cost,
            // so it is posted against equity and never touches the budget.
            $table->string('kind', 20)->default('bill');
            // Ours: SB-YYYY-NNNN. Theirs: the supplier's invoice number,
            // checked per supplier so one invoice cannot be entered twice.
            $table->string('number', 30)->unique();
            $table->string('supplier_reference', 100)->nullable();
            $table->date('bill_date');
            $table->date('due_date');
            $table->string('description')->nullable();
            $table->decimal('total', 15, 2)->default(0);
            // draft -> approved -> void. A draft is editable and posts nothing.
            $table->string('status', 20)->default('draft');
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('void_journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->text('void_reason')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['supplier_id', 'status']);
            $table->index('due_date');
        });

        Schema::create('supplier_bill_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_bill_id')->constrained('supplier_bills')->cascadeOnDelete();
            $table->unsignedSmallInteger('line_number');
            $table->string('description')->nullable();
            // Filed under an expense category, which decides the ledger account
            // (its mapping) and the budget line, exactly as an expense does.
            // Null only on an opening balance.
            $table->foreignId('expense_category_id')->nullable()->constrained('expense_categories')->nullOnDelete();
            // The account debited, fixed when the bill is approved.
            $table->foreignId('account_id')->nullable()->constrained('chart_of_accounts')->nullOnDelete();
            $table->decimal('amount', 15, 2);
            $table->timestamps();
        });

        Schema::create('supplier_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_id')->constrained('suppliers');
            // Ours: SP-YYYY-NNNN.
            $table->string('number', 30)->unique();
            $table->date('payment_date');
            $table->decimal('amount', 15, 2);
            $table->string('payment_method', 30)->nullable();
            // The cash box or bank the money left, and its ledger account.
            $table->foreignId('payment_account_id')->nullable()->constrained('payment_accounts')->nullOnDelete();
            $table->foreignId('cash_account_id')->constrained('chart_of_accounts');
            // Cheque or transfer number.
            $table->string('reference', 100)->nullable();
            $table->text('note')->nullable();
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('void_journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->text('void_reason')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['supplier_id', 'payment_date']);
        });

        Schema::create('supplier_payment_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_payment_id')->constrained('supplier_payments')->cascadeOnDelete();
            $table->foreignId('supplier_bill_id')->constrained('supplier_bills');
            $table->decimal('amount', 15, 2);
            $table->timestamps();
            $table->unique(['supplier_payment_id', 'supplier_bill_id'], 'sp_alloc_payment_bill_unique');
        });

        Schema::create('bank_reconciliations', function (Blueprint $table) {
            $table->id();
            // The class 5 account reconciled (521 bank, 571 cash, 55x mobile money).
            $table->foreignId('chart_of_account_id')->constrained('chart_of_accounts');
            $table->date('statement_date');
            $table->string('statement_reference', 100)->nullable();
            $table->decimal('statement_opening_balance', 15, 2)->default(0);
            $table->decimal('statement_closing_balance', 15, 2);
            // Recomputed from the ledger each time the screen is saved; frozen on completion.
            $table->decimal('book_balance', 15, 2)->default(0);
            $table->decimal('deposits_in_transit', 15, 2)->default(0);
            $table->decimal('outstanding_payments', 15, 2)->default(0);
            $table->decimal('difference', 15, 2)->default(0);
            // in_progress -> completed. Only a nil difference completes.
            $table->string('status', 20)->default('in_progress');
            $table->text('notes')->nullable();
            $table->foreignId('completed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['chart_of_account_id', 'statement_date']);
        });

        Schema::create('bank_reconciliation_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bank_reconciliation_id')->constrained('bank_reconciliations')->cascadeOnDelete();
            // The ledger line on the reconciled account. One line is matched by
            // at most one completed reconciliation.
            $table->foreignId('journal_entry_line_id')->constrained('journal_entry_lines');
            $table->date('entry_date');
            $table->string('description')->nullable();
            // Signed: + money in (debit on the account), - money out.
            $table->decimal('amount', 15, 2);
            $table->boolean('is_cleared')->default(false);
            // A bank charge or interest posted from the reconciliation itself.
            $table->boolean('is_adjustment')->default(false);
            $table->timestamps();
            $table->unique(['bank_reconciliation_id', 'journal_entry_line_id'], 'bank_rec_item_line_unique');
        });

        $this->addAccounts();
        $this->addPermissions();
    }

    /** 408 / 476 / 477: accrued costs, prepaid costs, income received in advance; 631 bank charges. */
    private function addAccounts(): void
    {
        if (! DB::table('chart_of_accounts')->exists()) {
            return;
        }
        $branchId = DB::table('chart_of_accounts')->whereNotNull('branch_id')->value('branch_id');

        // [code, EN, FR, class, type, category, normal, parent heading]
        $rows = [
            ['40', 'Suppliers', 'Fournisseurs', 4, 'liability', 'heading', 'credit', null],
            ['401', 'Accounts Payable', 'Fournisseurs', 4, 'liability', 'detail', 'credit', '40'],
            ['408', 'Suppliers, Invoices Not Yet Received', 'Fournisseurs, factures non parvenues', 4, 'liability', 'detail', 'credit', '40'],
            ['47', 'Other Third Parties', 'Débiteurs et créditeurs divers', 4, 'liability', 'heading', 'credit', null],
            ['476', 'Prepaid Expenses', "Charges constatées d'avance", 4, 'asset', 'detail', 'debit', '47'],
            ['477', 'Income Received in Advance', "Produits constatés d'avance", 4, 'liability', 'detail', 'credit', '47'],
            // Bank charges posted from a bank reconciliation.
            ['63', 'Other External Services', 'Autres services extérieurs', 6, 'expense', 'heading', 'debit', null],
            ['631', 'Bank Charges', 'Frais bancaires', 6, 'expense', 'detail', 'debit', '63'],
        ];

        foreach ($rows as [$code, $en, $fr, $class, $type, $category, $normal, $parent]) {
            if (DB::table('chart_of_accounts')->where('account_code', $code)->exists()) {
                continue;
            }
            DB::table('chart_of_accounts')->insert([
                'branch_id' => $branchId, 'account_code' => $code, 'account_name' => $en, 'account_name_fr' => $fr,
                'class_number' => $class, 'account_type' => $type, 'account_category' => $category,
                'normal_balance' => $normal, 'is_system' => true, 'is_active' => true,
                'parent_id' => $parent ? DB::table('chart_of_accounts')->where('account_code', $parent)->value('id') : null,
                'opening_balance' => 0, 'current_balance' => 0, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    /**
     * New verbs go to whoever already keeps the books (holds journal-entry.post)
     * and the admin. Same rule as the payroll migration.
     */
    private function addPermissions(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        $bookkeepers = DB::table('role_permission')
            ->join('permissions', 'permissions.id', '=', 'role_permission.permission_id')
            ->where('permissions.name', 'journal-entry.post')
            ->pluck('role_permission.role_id')
            ->merge(DB::table('roles')->where('name', 'admin')->pluck('id'))
            ->unique();

        $grants = [
            'supplier.view' => ['View', 'Supplier'], 'supplier.create' => ['Create', 'Supplier'], 'supplier.edit' => ['Edit', 'Supplier'],
            'supplier-bill.view' => ['View', 'Supplier Bill'], 'supplier-bill.create' => ['Create', 'Supplier Bill'],
            'supplier-bill.approve' => ['Approve', 'Supplier Bill'], 'supplier-bill.pay' => ['Pay', 'Supplier Bill'],
            'supplier-bill.void' => ['Void', 'Supplier Bill'],
            'bank-reconciliation.view' => ['View', 'Bank Reconciliation'], 'bank-reconciliation.create' => ['Create', 'Bank Reconciliation'],
            'bank-reconciliation.complete' => ['Complete', 'Bank Reconciliation'], 'bank-reconciliation.delete' => ['Delete', 'Bank Reconciliation'],
            'journal-entry.reverse' => ['Reverse', 'Journal Entry'],
        ];

        foreach ($grants as $name => [$label, $group]) {
            $id = DB::table('permissions')->where('name', $name)->value('id')
                ?? DB::table('permissions')->insertGetId([
                    'name' => $name, 'display_name' => $label, 'group_name' => $group,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            foreach ($bookkeepers as $roleId) {
                DB::table('role_permission')->insertOrIgnore([
                    'role_id' => $roleId, 'permission_id' => $id, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_reconciliation_items');
        Schema::dropIfExists('bank_reconciliations');
        Schema::dropIfExists('supplier_payment_allocations');
        Schema::dropIfExists('supplier_payments');
        Schema::dropIfExists('supplier_bill_lines');
        Schema::dropIfExists('supplier_bills');
        Schema::dropIfExists('suppliers');
        Schema::table('accounting_periods', function (Blueprint $table) {
            $table->dropConstrainedForeignId('closed_by');
            $table->dropColumn(['closed_at', 'closing_note']);
        });
        DB::table('permissions')->where(fn ($q) => $q->where('name', 'like', 'supplier.%')
            ->orWhere('name', 'like', 'supplier-bill.%')->orWhere('name', 'like', 'bank-reconciliation.%')
            ->orWhere('name', 'journal-entry.reverse'))->delete();
        // Accounts are left in place: they may carry postings by then.
    }
};
