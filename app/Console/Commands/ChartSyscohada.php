<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Puts the chart of accounts on the standard SYSCOHADA numbering (2017
 * revision), so the statements and the annual tax return (DSF) read the way an
 * auditor or the tax office expects. Done at the school's request on
 * 2026-11-25, the same way paxhitestbed did it the day before.
 *
 * The installed chart used some numbers for something else: tuition on 701
 * (sale of goods), staff advances on 425 (staff representatives), mobile money
 * on 53, utilities on 622 (rent), fixed assets on 21 (intangibles), and so on.
 *
 * Only an account's NUMBER and NAME change. Its id stays, so every posted line,
 * mapping, budget line, payment-account link, tax and fixed-asset category keeps
 * pointing at it, and no balance moves.
 *
 * Safe to run more than once. An account whose name does not look like the one
 * expected (renamed by hand on this install) is left alone and the run stops,
 * so nothing is renumbered on a guess. Without --apply nothing is written.
 */
class ChartSyscohada extends Command
{
    protected $signature = 'accounts:syscohada {--apply : Renumber (without it, only show what would change)}';

    protected $description = 'Renumber the chart of accounts to standard SYSCOHADA codes (preview unless --apply)';

    /**
     * [old code, words its name must contain (any, English or French), new code, English name, French name].
     * Moved through temporary codes, so swaps (421 <-> 425 -> 422) are safe.
     */
    public const MOVES = [
        // Class 2: buildings on 23, equipment and furniture on 24 (21 is intangibles)
        ['213', ['building', 'batiment'], '231', 'Buildings', 'Bâtiments'],
        ['215', ['equipment', 'materiel'], '241', 'Equipment and Tools', 'Matériel et outillage'],
        ['218', ['furniture', 'mobilier', 'vehicle'], '244', 'Furniture and Office Equipment', 'Matériel et mobilier'],
        ['281', ['depreciation', 'amortissement'], '284', 'Accumulated Depreciation of Equipment', 'Amortissements du matériel'],
        // Class 3: supplies are "other supplies" (33), not goods for resale (31)
        ['311', ['suppl', 'fourniture'], '334', 'Office Supplies Inventory', 'Fournitures de bureau (stocks)'],
        // Class 4: staff
        ['421', ['salar', 'remuneration'], '422', 'Staff, Salaries Owed', 'Personnel, rémunérations dues'],
        ['425', ['advance', 'avance'], '421', 'Staff Advances and Loans', 'Personnel, avances et acomptes'],
        ['428', ['deduction', 'retenue'], '423', 'Staff, Deductions Owed to Others', 'Personnel, oppositions et retenues à reverser'],
        // Class 4: the State and sundry
        ['441', ['tax', 'impot'], '442', 'State, Other Taxes Payable', 'État, autres impôts et taxes'],
        ['470', ['other', 'autres', 'divers'], '471', 'Sundry Debtors and Creditors', 'Débiteurs et créditeurs divers'],
        // Class 5: mobile money is electronic money (55), not a financial institution (53)
        ['531', ['mobile', 'money', 'electronique'], '552', 'Mobile Money', 'Monnaie électronique, téléphone portable'],
        // Class 6
        ['601', ['suppl', 'stationery', 'fourniture'], '6055', 'Office Supplies', 'Fournitures de bureau'],
        ['622', ['utilit', 'water', 'electric', 'eau'], '6051', 'Water and Electricity', 'Eau et électricité'],
        ['611', ['transport', 'fuel', 'carburant'], '618', 'Travel and Transport', 'Voyages et déplacements'],
        ['621', ['communication', 'telecom'], '628', 'Telecommunications', 'Frais de télécommunications'],
        ['627', ['other', 'autres'], '638', 'Other External Charges', 'Autres charges externes'],
        // Class 7: school fees are services sold (706), not sales of goods (701)
        ['706', ['other', 'autres'], '7068', 'Other School Fees', 'Autres services vendus'],
        ['701', ['tuition', 'scolarit'], '7061', 'Tuition Fees', 'Frais de scolarité'],
        ['702', ['registration', 'inscription'], '7062', 'Registration Fees', "Frais d'inscription"],
    ];

    /** Accounts the standard layout needs: [code, English, French, class, type, normal, category]. */
    public const CREATES = [
        ['23', 'Buildings and Fittings', 'Bâtiments, installations techniques et agencements', 2, 'asset', 'debit', 'heading'],
        ['24', 'Equipment and Furniture', 'Matériel, mobilier et actifs biologiques', 2, 'asset', 'debit', 'heading'],
        ['245', 'Transport Equipment', 'Matériel de transport', 2, 'asset', 'debit', 'detail'],
        ['283', 'Accumulated Depreciation of Buildings', 'Amortissements des bâtiments', 2, 'asset', 'credit', 'detail'],
        ['33', 'Other Supplies', 'Autres approvisionnements', 3, 'asset', 'debit', 'heading'],
        ['428', 'Staff, Accrued Costs', 'Personnel, charges à payer', 4, 'liability', 'credit', 'detail'],
        ['55', 'Electronic Money', 'Instruments de monnaie électronique', 5, 'asset', 'debit', 'heading'],
        ['605', 'Other Purchases', 'Autres achats', 6, 'expense', 'debit', 'heading'],
        ['706', 'Services Sold', 'Services vendus', 7, 'revenue', 'credit', 'heading'],
        ['7063', 'Exam Fees', "Frais d'examen", 7, 'revenue', 'credit', 'detail'],
    ];

    /** Accounts that keep their number but whose standard meaning differs: [code, words now (any), English, French]. */
    public const RENAMES = [
        ['21', ['tangible', 'corporelle'], 'Intangible Fixed Assets', 'Immobilisations incorporelles'],
        ['31', ['inventor', 'stock'], 'Goods for Resale', 'Marchandises'],
        ['53', ['mobile', 'money'], 'Financial Institutions', 'Établissements financiers et assimilés'],
        ['62', ['external', 'exterieur'], 'External Services A', 'Services extérieurs A'],
        ['63', ['external', 'exterieur'], 'External Services B', 'Services extérieurs B'],
        ['641', ['tax', 'impot'], 'Direct Taxes', 'Impôts et taxes directs'],
        ['70', ['revenue', 'service', 'vente'], 'Sales', 'Ventes'],
        ['681', ['depreciation', 'amortissement'], 'Operating Depreciation', "Dotations aux amortissements d'exploitation"],
    ];

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $byCode = fn () => DB::table('chart_of_accounts')->whereNull('deleted_at')->get()->keyBy('account_code');
        $accounts = $byCode();
        $used = DB::table('journal_entry_lines')->selectRaw('account_id, COUNT(*) as n')->groupBy('account_id')->pluck('n', 'account_id');

        $rows = [];
        $moves = [];
        $problems = [];
        $movingAway = [];

        foreach (self::MOVES as [$from, $words, $to, $en, $fr]) {
            $target = $accounts->get($to);
            if ($target && $this->same($target->account_name_fr ?: $target->account_name, $fr)) {
                $rows[] = [$from, '', $to, $fr, $used[$target->id] ?? 0, 'already done'];
                continue;
            }
            $a = $accounts->get($from);
            if (! $a) {
                $rows[] = [$from, '—', $to, $fr, 0, 'not in this chart: skipped'];
                continue;
            }
            $current = $a->account_name_fr ?: $a->account_name;
            if (! $this->matches($a->account_name, $words) && ! $this->matches($a->account_name_fr, $words)) {
                $rows[] = [$from, $current, $to, $fr, $used[$a->id] ?? 0, 'NAME DIFFERS: left alone'];
                $problems[] = "$from \"$current\" does not look like the account to become $to ($fr). Rename or renumber it by hand.";
                continue;
            }
            $moves[] = [$a, $to, $en, $fr];
            $movingAway[$from] = true;
            $rows[] = [$from, $current, $to, $fr, $used[$a->id] ?? 0, 'renumber'];
        }

        // A target taken by an account that is not itself moving away would collide.
        foreach ($moves as [$a, $to]) {
            if ($accounts->has($to) && empty($movingAway[$to])) {
                $other = $accounts->get($to);
                $problems[] = "$to is already used by \"".($other->account_name_fr ?: $other->account_name)."\" (id {$other->id}), so {$a->account_code} cannot move there.";
            }
        }
        foreach (self::CREATES as [$code, $en, $fr]) {
            $other = $accounts->get($code);
            if ($other && empty($movingAway[$code]) && ! $this->same($other->account_name_fr ?: $other->account_name, $fr) && ! $this->same($other->account_name, $en)) {
                $problems[] = "$code should become \"$fr\" but is used by \"".($other->account_name_fr ?: $other->account_name).'".';
            }
        }

        $this->table(['Old', 'Old name', 'New', 'New name', 'Lines posted', 'What happens'], $rows);
        $creates = collect(self::CREATES)->filter(fn ($c) => ! $accounts->has($c[0]) || ! empty($movingAway[$c[0]]))
            ->map(fn ($c) => [$c[0], $c[2], $c[6]])->values()->all();
        if ($creates) {
            $this->line('New accounts the standard layout needs:');
            $this->table(['Code', 'Name', 'Kind'], $creates);
        }

        if ($problems) {
            $this->newLine();
            $this->error('Not applied: settle these first.');
            foreach ($problems as $p) {
                $this->line('  - '.$p);
            }

            return self::FAILURE;
        }

        if (! $apply) {
            $this->newLine();
            $this->info(count($moves).' accounts would be renumbered, '.count($creates).' added. Balances and posted entries do not change.');
            $this->line('Nothing written. Back up, then run again with --apply.');

            return self::SUCCESS;
        }

        $branchId = DB::table('chart_of_accounts')->whereNotNull('branch_id')->value('branch_id');

        DB::transaction(function () use ($moves, $byCode, $branchId) {
            $now = now();
            // 1. Out of the way: every moving account on a temporary code.
            foreach ($moves as [$a]) {
                DB::table('chart_of_accounts')->where('id', $a->id)->update(['account_code' => 'TMP'.$a->id]);
            }
            // 2. Their new numbers and names.
            foreach ($moves as [$a, $to, $en, $fr]) {
                DB::table('chart_of_accounts')->where('id', $a->id)->update([
                    'account_code' => $to, 'account_name' => $en, 'account_name_fr' => $fr, 'updated_at' => $now,
                ]);
            }
            // 3. The headings and accounts the layout needs.
            $accounts = $byCode();
            foreach (self::CREATES as [$code, $en, $fr, $class, $type, $normal, $category]) {
                if ($accounts->has($code)) {
                    continue;
                }
                DB::table('chart_of_accounts')->insert([
                    'branch_id' => $branchId, 'account_code' => $code, 'account_name' => $en, 'account_name_fr' => $fr,
                    'class_number' => $class, 'account_type' => $type, 'account_category' => $category,
                    'normal_balance' => $normal, 'opening_balance' => 0, 'current_balance' => 0,
                    'is_active' => true, 'is_system' => true, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
            // 4. Headings whose standard meaning differs.
            $accounts = $byCode();
            foreach (self::RENAMES as [$code, $words, $en, $fr]) {
                $a = $accounts->get($code);
                if ($a && ($this->matches($a->account_name, $words) || $this->matches($a->account_name_fr, $words))) {
                    DB::table('chart_of_accounts')->where('id', $a->id)->update(['account_name' => $en, 'account_name_fr' => $fr, 'updated_at' => $now]);
                }
            }
            // 5. Parents by longest code prefix, as the seeder links them, so
            //    7061 goes under the new 706 heading rather than staying under
            //    70. An account the school put under a parent whose code is not
            //    a prefix of its own is moved only if a prefix parent exists.
            $all = DB::table('chart_of_accounts')->whereNull('deleted_at')->get();
            foreach ($all as $a) {
                $code = (string) $a->account_code;
                if (strlen($code) <= 2) {
                    continue;
                }
                $parent = $all->filter(fn ($p) => $p->id !== $a->id && strlen((string) $p->account_code) < strlen($code)
                    && str_starts_with($code, (string) $p->account_code))
                    ->sortByDesc(fn ($p) => strlen((string) $p->account_code))->first();
                if ($parent && (int) $a->parent_id !== (int) $parent->id) {
                    DB::table('chart_of_accounts')->where('id', $a->id)->update(['parent_id' => $parent->id]);
                }
            }

            AuditLog::log('chart_renumbered_syscohada', null, null, null, [
                'moves' => collect($moves)->map(fn ($m) => $m[0]->account_code.' -> '.$m[1])->all(),
            ]);
        });

        $this->info(count($moves).' accounts renumbered. Balances and posted entries are unchanged.');

        return self::SUCCESS;
    }

    /*
     | The seeder defines the chart in the old numbering and passes it through
     | these, so a fresh install and a renumbered one end up with the same
     | chart, from one list.
     */

    /**
     * Seeder tuples [code, English, French, class, type, category, normal] in
     * the standard numbering, with the accounts the standard layout adds.
     */
    public static function standardiseTuples(array $tuples): array
    {
        $out = array_map(function (array $t) {
            [$code, $en, $fr, $class, $type, $category, $normal] = $t;
            foreach (self::MOVES as [$from, , $to, $toEn, $toFr]) {
                if ((string) $code === $from) {
                    return [$to, $toEn, $toFr, $class, $type, 'detail', $normal];
                }
            }
            foreach (self::RENAMES as [$c, , $toEn, $toFr]) {
                if ((string) $code === $c) {
                    return [$code, $toEn, $toFr, $class, $type, $category, $normal];
                }
            }

            return $t;
        }, $tuples);

        $have = array_column($out, 0);
        foreach (self::CREATES as [$code, $en, $fr, $class, $type, $normal, $category]) {
            if (! in_array($code, $have, true)) {
                $out[] = [$code, $en, $fr, $class, $type, $category, $normal];
            }
        }

        return $out;
    }

    /** The standard code for an old one (unchanged when it did not move). */
    public static function code(string $old): string
    {
        foreach (self::MOVES as [$from, , $to]) {
            if ($from === $old) {
                return $to;
            }
        }

        return $old;
    }

    /**
     * The code an account has on THIS install: the standard one once the chart
     * is on the standard numbering (renumbered, or installed fresh), the old one
     * before. Code that looks accounts up by number goes through this, so it
     * works on both sides of the change. Not cached: one indexed lookup, and a
     * cache would be stale the moment the chart is renumbered.
     */
    public static function current(string $old): string
    {
        $standard = DB::table('chart_of_accounts')->whereNull('deleted_at')
            ->where(fn ($q) => $q->where('account_code', '7061')->orWhere('account_code', '6051')->orWhere('account_code', '552'))
            ->exists();

        return $standard ? self::code($old) : $old;
    }

    private function norm(?string $s): string
    {
        return Str::lower(Str::ascii((string) $s));
    }

    private function matches(?string $name, array $words): bool
    {
        $n = $this->norm($name);
        foreach ($words as $w) {
            if ($n !== '' && str_contains($n, $this->norm($w))) {
                return true;
            }
        }

        return false;
    }

    private function same(?string $a, string $b): bool
    {
        return $this->norm($a) === $this->norm($b);
    }
}
