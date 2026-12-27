<?php

namespace Database\Seeders;

use App\Models\ChartOfAccount;
use Illuminate\Database\Seeder;

/**
 * Lean, school-focused OHADA (SYSCOHADA) chart of accounts. Seeds the class
 * headings plus the detail accounts a school actually posts to. Two-pass:
 * create all rows, then link parent_id by code prefix.
 */
class OhadaChartOfAccountsSeeder extends Seeder
{
    public function run(): void
    {
        // [code, EN name, FR name, class, type, category(detail/heading), normal_balance]
        $accounts = [
            // ── Class 1 — Capital & Equity ──
            ['10', 'Capital & Reserves', 'Capital et Réserves', 1, 'equity', 'heading', 'credit'],
            ['101', 'Share Capital', 'Capital social', 1, 'equity', 'detail', 'credit'],
            // What the owner puts into the school or takes out of it.
            ['104', "Owner's Account", "Compte de l'exploitant", 1, 'equity', 'detail', 'credit'],
            // SYSCOHADA: the closing books the result to 13; allocating it the
            // next year moves it to reserves (11) and carried forward (12).
            ['11', 'Reserves', 'Réserves', 1, 'equity', 'heading', 'credit'],
            ['111', 'Legal Reserve', 'Réserve légale', 1, 'equity', 'detail', 'credit'],
            ['118', 'Other Reserves', 'Autres réserves', 1, 'equity', 'detail', 'credit'],
            ['12', 'Retained Earnings Carried Forward', 'Report à nouveau', 1, 'equity', 'heading', 'credit'],
            ['121', 'Retained Earnings (credit)', 'Report à nouveau créditeur', 1, 'equity', 'detail', 'credit'],
            ['129', 'Accumulated Losses (debit)', 'Report à nouveau débiteur', 1, 'equity', 'detail', 'debit'],
            ['13', 'Net Result for the Year', 'Résultat net de l\'exercice', 1, 'equity', 'heading', 'credit'],
            ['131', 'Net Result: Profit', 'Résultat net : bénéfice', 1, 'equity', 'detail', 'credit'],
            ['139', 'Net Result: Loss', 'Résultat net : perte', 1, 'equity', 'detail', 'debit'],
            ['16', 'Loans and Similar Debts', 'Emprunts et dettes assimilées', 1, 'liability', 'heading', 'credit'],
            ['162', 'Loans from Banks', 'Emprunts et dettes auprès des établissements de crédit', 1, 'liability', 'detail', 'credit'],
            ['168', 'Other Loans and Debts', 'Autres emprunts et dettes', 1, 'liability', 'detail', 'credit'],

            // ── Class 2 — Fixed Assets ──
            ['21', 'Tangible Fixed Assets', 'Immobilisations corporelles', 2, 'asset', 'heading', 'debit'],
            ['213', 'Buildings', 'Bâtiments', 2, 'asset', 'detail', 'debit'],
            ['215', 'Equipment', 'Matériel et outillage', 2, 'asset', 'detail', 'debit'],
            ['218', 'Furniture & Vehicles', 'Mobilier et matériel de transport', 2, 'asset', 'detail', 'debit'],
            ['28', 'Accumulated Depreciation', 'Amortissements', 2, 'asset', 'heading', 'credit'],
            ['281', 'Accumulated Depreciation', 'Amortissements cumulés', 2, 'asset', 'detail', 'credit'],

            // ── Class 3 — Inventory ──
            ['31', 'Inventory', 'Stocks', 3, 'asset', 'heading', 'debit'],
            ['311', 'Supplies Inventory', 'Stock de fournitures', 3, 'asset', 'detail', 'debit'],

            // ── Class 4 — Third Parties (AR/AP) ──
            ['40', 'Suppliers', 'Fournisseurs', 4, 'liability', 'heading', 'credit'],
            ['401', 'Accounts Payable', 'Fournisseurs', 4, 'liability', 'detail', 'credit'],
            // A cost incurred whose invoice has not arrived (month-end accrual).
            ['408', 'Suppliers, Invoices Not Yet Received', 'Fournisseurs, factures non parvenues', 4, 'liability', 'detail', 'credit'],
            ['41', 'Students / Customers', 'Clients', 4, 'asset', 'heading', 'debit'],
            ['411', 'Student Fees Receivable', 'Clients - frais scolaires', 4, 'asset', 'detail', 'debit'],
            // Over-payments held on a student's behalf: a liability, not revenue.
            ['419', 'Student Advances / Credits', 'Clients crediteurs - avances recues', 4, 'liability', 'detail', 'credit'],
            ['42', 'Personnel', 'Personnel', 4, 'liability', 'heading', 'credit'],
            ['421', 'Staff Salaries Payable', 'Personnel - salaires dus', 4, 'liability', 'detail', 'credit'],
            ['425', 'Staff Advances and Loans', 'Personnel, avances et acomptes', 4, 'asset', 'detail', 'debit'],
            ['428', 'Staff Deductions Owed to Others', 'Personnel, retenues à reverser', 4, 'liability', 'detail', 'credit'],
            ['43', 'Social Security', 'Organismes sociaux', 4, 'liability', 'heading', 'credit'],
            ['431', 'Social Security (CNPS)', 'Sécurité sociale (CNPS)', 4, 'liability', 'detail', 'credit'],
            ['44', 'State & Taxes', 'État et collectivités', 4, 'liability', 'heading', 'credit'],
            ['441', 'Taxes Payable', 'État - impôts et taxes', 4, 'liability', 'detail', 'credit'],
            ['447', 'State, Taxes Withheld at Source', 'État, impôts retenus à la source', 4, 'liability', 'detail', 'credit'],
            ['47', 'Other Third Parties', 'Débiteurs et créditeurs divers', 4, 'liability', 'heading', 'credit'],
            ['470', 'Other Payables / Receivables', 'Autres tiers', 4, 'liability', 'detail', 'credit'],
            ['476', 'Prepaid Expenses', "Charges constatées d'avance", 4, 'asset', 'detail', 'debit'],
            // Fees paid now for next year: earned when that year starts.
            ['477', 'Income Received in Advance', "Produits constatés d'avance", 4, 'liability', 'detail', 'credit'],
            // Equipment bought on credit: owed apart from ordinary suppliers (401),
            // so supplier bills and the suppliers account still agree.
            ['48', 'Debts and Receivables outside Ordinary Activities', "Créances et dettes hors activités ordinaires", 4, 'liability', 'heading', 'credit'],
            ['481', 'Suppliers of Fixed Assets', "Fournisseurs d'investissements", 4, 'liability', 'detail', 'credit'],

            // ── Class 5 — Treasury (cash/bank) ──
            ['52', 'Banks', 'Banques', 5, 'asset', 'heading', 'debit'],
            ['521', 'Bank Account', 'Banque', 5, 'asset', 'detail', 'debit'],
            ['53', 'Mobile Money', 'Instruments de monnaie électronique', 5, 'asset', 'heading', 'debit'],
            ['531', 'Mobile Money (MTN/Orange)', 'Mobile Money', 5, 'asset', 'detail', 'debit'],
            ['57', 'Cash', 'Caisse', 5, 'asset', 'heading', 'debit'],
            ['571', 'Cash Box', 'Caisse', 5, 'asset', 'detail', 'debit'],

            // ── Class 6 — Expenses ──
            ['60', 'Purchases & Supplies', 'Achats', 6, 'expense', 'heading', 'debit'],
            ['601', 'Supplies & Stationery', 'Achats de fournitures', 6, 'expense', 'detail', 'debit'],
            ['61', 'Transport', 'Transports', 6, 'expense', 'heading', 'debit'],
            ['611', 'Transport & Fuel', 'Transports et carburant', 6, 'expense', 'detail', 'debit'],
            ['62', 'External Services', 'Services extérieurs', 6, 'expense', 'heading', 'debit'],
            ['621', 'Communication', 'Communication', 6, 'expense', 'detail', 'debit'],
            ['622', 'Utilities (Water/Electricity)', 'Eau et électricité', 6, 'expense', 'detail', 'debit'],
            ['627', 'Other External Services', 'Autres services extérieurs', 6, 'expense', 'detail', 'debit'],
            ['63', 'Other External Services', 'Autres services extérieurs', 6, 'expense', 'heading', 'debit'],
            ['631', 'Bank Charges', 'Frais bancaires', 6, 'expense', 'detail', 'debit'],
            ['64', 'Taxes & Duties', 'Impôts et taxes', 6, 'expense', 'heading', 'debit'],
            ['641', 'Taxes & Social Insurance', 'Impôts et charges sociales', 6, 'expense', 'detail', 'debit'],
            ['66', 'Personnel Costs', 'Charges de personnel', 6, 'expense', 'heading', 'debit'],
            ['661', 'Salaries Expense', 'Salaires', 6, 'expense', 'detail', 'debit'],
            ['663', 'Allowances', 'Indemnités', 6, 'expense', 'detail', 'debit'],
            ['664', 'Employer Social Charges', 'Charges sociales', 6, 'expense', 'detail', 'debit'],
            ['68', 'Depreciation Expense', 'Dotations aux amortissements', 6, 'expense', 'heading', 'debit'],
            ['681', 'Depreciation Expense', 'Dotations aux amortissements', 6, 'expense', 'detail', 'debit'],
            ['65', 'Other Expenses', 'Autres charges', 6, 'expense', 'heading', 'debit'],
            ['658', 'Miscellaneous Expenses', 'Charges diverses', 6, 'expense', 'detail', 'debit'],

            // ── Class 7 — Revenue ──
            ['70', 'Services Revenue', 'Ventes de services', 7, 'revenue', 'heading', 'credit'],
            ['701', 'Tuition Fees Revenue', 'Frais de scolarité', 7, 'revenue', 'detail', 'credit'],
            ['702', 'Registration Revenue', 'Frais d\'inscription', 7, 'revenue', 'detail', 'credit'],
            ['706', 'Other School Fees', 'Autres frais scolaires', 7, 'revenue', 'detail', 'credit'],
            // Canteen, uniforms and hire of the hall, and donations, each on
            // their own line of the income statement from the first day.
            ['707', 'Ancillary Income (canteen, uniforms, hire)', 'Produits accessoires', 7, 'revenue', 'detail', 'credit'],
            ['71', 'Operating Grants', "Subventions d'exploitation", 7, 'revenue', 'heading', 'credit'],
            ['718', 'Grants and Donations Received', "Autres subventions d'exploitation", 7, 'revenue', 'detail', 'credit'],
            ['75', 'Other Income', 'Autres produits', 7, 'revenue', 'heading', 'credit'],
            ['758', 'Miscellaneous Income', 'Produits divers', 7, 'revenue', 'detail', 'credit'],
        ];

        // Standard SYSCOHADA numbering (App\Console\Commands\ChartSyscohada):
        // a fresh install, or one already renumbered, gets the standard codes.
        // An install still on the old numbering keeps it, so seeding again
        // never puts a standard account beside its old twin; accounts:syscohada
        // moves it over.
        if (! ChartOfAccount::exists() || \App\Console\Commands\ChartSyscohada::current('701') !== '701') {
            $accounts = \App\Console\Commands\ChartSyscohada::standardiseTuples($accounts);
        }

        // Pass 1 — create
        foreach ($accounts as $i => [$code, $en, $fr, $class, $type, $cat, $normal]) {
            ChartOfAccount::firstOrCreate(
                ['account_code' => $code],
                [
                    'account_name' => $en,
                    'account_name_fr' => $fr,
                    'class_number' => $class,
                    'account_type' => $type,
                    'account_category' => $cat,
                    'normal_balance' => $normal,
                    'is_system' => true,
                    'is_active' => true,
                    'display_order' => $i,
                ]
            );
        }

        // Pass 2 — link parents by longest matching code prefix
        $all = ChartOfAccount::orderByRaw('LENGTH(account_code) DESC')->get();
        foreach (ChartOfAccount::all() as $acc) {
            if (strlen($acc->account_code) <= 2) {
                continue; // top-level headings
            }
            $parent = $all->first(fn ($p) => $p->id !== $acc->id
                && strlen($p->account_code) < strlen($acc->account_code)
                && str_starts_with($acc->account_code, $p->account_code));
            if ($parent && $acc->parent_id !== $parent->id) {
                $acc->update(['parent_id' => $parent->id]);
            }
        }
    }
}
