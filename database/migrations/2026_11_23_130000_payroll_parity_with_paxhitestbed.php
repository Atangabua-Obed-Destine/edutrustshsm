<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Payroll follows paxhitestbed's rules (the school's choice, 2026-11-23).
 *
 * - Taxes are owed to an authority each: tax_settings / tax_groups carry the
 *   liability account the withholding is credited to (State 447, CNPS 431),
 *   and each payslip keeps its tax lines (payroll_tax_lines) so the payment
 *   entry and the remittance screen split by authority.
 * - Tax is computed on earnings plus TAXABLE allowances, before deductions.
 * - A deduction owed to someone else (union, cooperative, court order) is
 *   credited to its own liability account instead of vanishing.
 * - Approval before payment, proration of part months, staff loans repaid
 *   through payroll, emailed payslips.
 *
 * Existing allowance types stay taxable (as they were taxed until now); the
 * school unticks the ones the law exempts.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('allowance_types', function (Blueprint $table) {
            $table->boolean('is_taxable')->default(true)->after('title');
        });

        Schema::table('deduction_types', function (Blueprint $table) {
            $table->foreignId('liability_account_id')->nullable()->after('title')
                ->constrained('chart_of_accounts')->nullOnDelete();
        });

        foreach (['tax_settings', 'tax_groups'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->foreignId('liability_account_id')->nullable()
                    ->constrained('chart_of_accounts')->nullOnDelete();
            });
        }

        Schema::table('payrolls', function (Blueprint $table) {
            $table->decimal('taxable_salary', 15, 2)->nullable()->after('gross_salary');
            $table->decimal('paid_days', 6, 2)->nullable();
            $table->decimal('period_days', 6, 2)->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('payslip_emailed_at')->nullable();
        });

        Schema::create('staff_loans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('kind', 20)->default('loan');           // loan | advance
            $table->string('title');
            $table->decimal('amount', 15, 2);
            $table->decimal('instalment', 15, 2);
            $table->date('start_month');                           // first of the month repayments start
            $table->date('given_on');
            $table->string('status', 20)->default('active');      // active | cancelled
            $table->foreignId('payment_account_id')->nullable()->constrained('payment_accounts')->nullOnDelete();
            $table->text('note')->nullable();
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('reversal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['user_id', 'status']);
        });

        Schema::table('payroll_details', function (Blueprint $table) {
            $table->boolean('is_taxable')->nullable();
            $table->foreignId('deduction_type_id')->nullable()->constrained('deduction_types')->nullOnDelete();
            $table->foreignId('liability_account_id')->nullable()->constrained('chart_of_accounts')->nullOnDelete();
            $table->foreignId('staff_loan_id')->nullable()->constrained('staff_loans')->nullOnDelete();
        });

        Schema::create('payroll_tax_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payroll_id')->constrained('payrolls')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('salary_month', 7);
            $table->foreignId('tax_group_id')->nullable()->constrained('tax_groups')->nullOnDelete();
            $table->foreignId('tax_setting_id')->nullable()->constrained('tax_settings')->nullOnDelete();
            $table->string('label');
            $table->decimal('employee_amount', 15, 2)->default(0);
            $table->decimal('employer_amount', 15, 2)->default(0);
            $table->foreignId('liability_account_id')->nullable()->constrained('chart_of_accounts')->nullOnDelete();
            $table->timestamps();

            $table->index(['salary_month', 'liability_account_id'], 'ptl_month_account_index');
        });

        $this->addAccounts();
        $this->pointTaxesAtTheirAuthority();
        $this->addPermissions();
    }

    /** The accounts payroll now posts to, added to an existing chart if missing. */
    private function addAccounts(): void
    {
        if (! DB::table('chart_of_accounts')->exists()) {
            return;
        }
        $branchId = DB::table('chart_of_accounts')->whereNotNull('branch_id')->value('branch_id');

        // [code, EN, FR, class, type, category, normal, parent heading]
        $rows = [
            ['42', 'Personnel', 'Personnel', 4, 'liability', 'heading', 'credit', null],
            ['425', 'Staff Advances and Loans', 'Personnel, avances et acomptes', 4, 'asset', 'detail', 'debit', '42'],
            ['428', 'Staff Deductions Owed to Others', 'Personnel, retenues à reverser', 4, 'liability', 'detail', 'credit', '42'],
            ['43', 'Social Security', 'Organismes sociaux', 4, 'liability', 'heading', 'credit', null],
            ['431', 'Social Security (CNPS)', 'Sécurité sociale (CNPS)', 4, 'liability', 'detail', 'credit', '43'],
            ['44', 'State & Taxes', 'État et collectivités', 4, 'liability', 'heading', 'credit', null],
            ['447', 'State, Taxes Withheld at Source', 'État, impôts retenus à la source', 4, 'liability', 'detail', 'credit', '44'],
            ['66', 'Personnel Costs', 'Charges de personnel', 6, 'expense', 'heading', 'debit', null],
            ['664', 'Employer Social Charges', 'Charges sociales', 6, 'expense', 'detail', 'debit', '66'],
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
     * Each existing tax points at who it is owed to: social insurance to CNPS
     * (431), everything else to the State (447). The accountant can change
     * either on the tax settings screen.
     */
    private function pointTaxesAtTheirAuthority(): void
    {
        $cnps = DB::table('chart_of_accounts')->where('account_code', '431')->value('id');
        $state = DB::table('chart_of_accounts')->where('account_code', '447')->value('id');
        if (! $cnps || ! $state) {
            return;
        }

        $isSocial = fn (?string $title, ?string $code = null) => (bool) preg_match('/cnps|social|insurance|pension|retraite|prestations familiales|family/i', $title.' '.$code);

        foreach (DB::table('tax_groups')->get() as $group) {
            DB::table('tax_groups')->where('id', $group->id)->whereNull('liability_account_id')
                ->update(['liability_account_id' => $isSocial($group->title, $group->code ?? null) ? $cnps : $state]);
        }
        foreach (DB::table('tax_settings')->get() as $setting) {
            DB::table('tax_settings')->where('id', $setting->id)->whereNull('liability_account_id')
                ->update(['liability_account_id' => $isSocial($setting->tax_title) ? $cnps : $state]);
        }
    }

    /**
     * New verbs go to whoever already runs payroll. Approval is a second pair
     * of eyes, so it goes only to the admin role (the super admin has
     * everything anyway).
     */
    private function addPermissions(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        $runners = DB::table('role_permission')
            ->join('permissions', 'permissions.id', '=', 'role_permission.permission_id')
            ->where('permissions.name', 'payroll.generate')
            ->pluck('role_permission.role_id');
        $admins = DB::table('roles')->where('name', 'admin')->pluck('id');

        $grants = [
            'payroll.approve' => ['Approve', 'Payroll', $admins],
            'payroll.settings' => ['Settings', 'Payroll', $runners],
            'staff-loan.view' => ['View', 'Staff Loan', $runners],
            'staff-loan.create' => ['Create', 'Staff Loan', $runners],
            'staff-loan.cancel' => ['Cancel', 'Staff Loan', $runners],
        ];

        foreach ($grants as $name => [$label, $group, $roles]) {
            $id = DB::table('permissions')->where('name', $name)->value('id')
                ?? DB::table('permissions')->insertGetId([
                    'name' => $name, 'display_name' => $label, 'group_name' => $group,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            foreach ($roles as $roleId) {
                DB::table('role_permission')->insertOrIgnore([
                    'role_id' => $roleId, 'permission_id' => $id, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_tax_lines');
        Schema::table('payroll_details', function (Blueprint $table) {
            $table->dropConstrainedForeignId('staff_loan_id');
            $table->dropConstrainedForeignId('liability_account_id');
            $table->dropConstrainedForeignId('deduction_type_id');
            $table->dropColumn('is_taxable');
        });
        Schema::dropIfExists('staff_loans');
        Schema::table('payrolls', function (Blueprint $table) {
            $table->dropConstrainedForeignId('approved_by');
            $table->dropColumn(['taxable_salary', 'paid_days', 'period_days', 'approved_at', 'payslip_emailed_at']);
        });
        foreach (['tax_settings', 'tax_groups'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropConstrainedForeignId('liability_account_id'));
        }
        Schema::table('deduction_types', fn (Blueprint $table) => $table->dropConstrainedForeignId('liability_account_id'));
        Schema::table('allowance_types', fn (Blueprint $table) => $table->dropColumn('is_taxable'));
        DB::table('permissions')->whereIn('name', ['payroll.approve', 'payroll.settings', 'staff-loan.view', 'staff-loan.create', 'staff-loan.cancel'])->delete();
    }
};
