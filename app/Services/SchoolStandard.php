<?php

namespace App\Services;

use App\Console\Commands\ChartSyscohada;
use App\Models\AcademicSession;
use App\Models\Batch;
use App\Models\BudgetLine;
use App\Models\ChartOfAccount;
use App\Models\DefaultAccountMapping;
use App\Models\Department;
use App\Models\Designation;
use App\Models\ExpenseCategory;
use App\Models\FeeCategory;
use App\Models\FiscalYear;
use App\Models\Form;
use App\Models\IncomeCategory;
use App\Models\PaymentAccount;
use App\Models\PaymentAccountType;
use App\Models\Sequence;
use App\Models\Stream;
use App\Models\Subject;
use App\Models\Term;
use App\Support\LevelContext;
use App\Support\StockName;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What a school in Cameroon starts with (round 4, M17 and section 5, 5).
 *
 * A new school opened on nothing: no year, terms, sequences, kinds of income
 * and expense, fiscal year or account mappings. It took fees from the first
 * day and none of it reached the books.
 *
 * Each part is added only where the school has nothing of its own, so it can
 * be asked for at any time and asking twice adds nothing. Taxes are left to
 * the accountant: their rates change with each finance law.
 */
class SchoolStandard
{
    /** Its fees, by the chart as installed (ChartSyscohada::current() gives today's number). */
    private const TUITION = '701';

    private const REGISTRATION = '702';

    private const OTHER_FEES = '706';

    private const CASH = '571';

    private const ADVANCES = '419';

    private const RECEIVABLE = '411';

    /** Kind of income => the account it is earned on. */
    public const INCOME = [
        'Donations and grants' => '718',
        'Canteen' => '707',
        'Uniforms and badges' => '707',
        'Hire of the hall and grounds' => '707',
        'Other income' => '758',
    ];

    /** Where income goes in a chart that lacks its own account (installed before 707 and 718). */
    private const OTHER_INCOME = '758';

    /** Exam fees, in a chart on the standard numbering; elsewhere they go with the other fees. */
    private const EXAM_FEES = '7063';

    /** Kind of expense => the account it is spent on. */
    public const EXPENSE = [
        'Office supplies' => '601',
        'Teaching materials' => '601',
        'Water and electricity' => '622',
        'Transport and fuel' => '611',
        'Telephone and internet' => '621',
        'Repairs and maintenance' => '627',
        'Cleaning and security' => '627',
        'Rent' => '627',
        'Sports and culture' => '658',
        'Bank charges' => '631',
        'Taxes and licences' => '641',
        'Other expenses' => '658',
    ];

    public const DESIGNATIONS = [
        'Principal', 'Vice Principal', 'Head Teacher', 'Deputy Head Teacher', 'Discipline Master', 'Bursar', 'Secretary', 'Teacher',
        'Librarian', 'School Nurse', 'Driver', 'Cleaner', 'Security Guard',
    ];

    /** The posts of one level only: a primary school has no principal. */
    private const POSTS_OF_LEVEL = [
        'Principal' => 'secondary', 'Vice Principal' => 'secondary', 'Discipline Master' => 'secondary',
        'Head Teacher' => 'nursery_primary', 'Deputy Head Teacher' => 'nursery_primary',
    ];

    /** @return list<string> */
    private function posts(): array
    {
        return array_values(array_filter(self::DESIGNATIONS, fn ($post) => ! isset(self::POSTS_OF_LEVEL[$post]) || LevelContext::runs(self::POSTS_OF_LEVEL[$post])));
    }

    /** The French-speaking section: [name, short name, school level, level, order, in séries]. */
    public const FRENCH_CLASSES = [
        ['Petite Section', 'PS', 'nursery_primary', 'nursery', 21, false],
        ['Moyenne Section', 'MS', 'nursery_primary', 'nursery', 22, false],
        ['Grande Section', 'GS', 'nursery_primary', 'nursery', 23, false],
        ['SIL', 'SIL', 'nursery_primary', 'primary', 24, false],
        ['CP', 'CP', 'nursery_primary', 'primary', 25, false],
        ['CE1', 'CE1', 'nursery_primary', 'primary', 26, false],
        ['CE2', 'CE2', 'nursery_primary', 'primary', 27, false],
        ['CM1', 'CM1', 'nursery_primary', 'primary', 28, false],
        ['CM2', 'CM2', 'nursery_primary', 'primary', 29, false],
        ['6e', '6e', 'secondary', 'first_cycle', 21, false],
        ['5e', '5e', 'secondary', 'first_cycle', 22, false],
        ['4e', '4e', 'secondary', 'first_cycle', 23, false],
        ['3e', '3e', 'secondary', 'first_cycle', 24, false],
        ['Seconde', '2nde', 'secondary', 'second_cycle', 25, true],
        ['Première', '1re', 'secondary', 'second_cycle', 26, true],
        ['Terminale', 'Tle', 'secondary', 'second_cycle', 27, true],
    ];

    public const SERIES = ['Série A' => 'SER-A', 'Série C' => 'SER-C', 'Série D' => 'SER-D', 'Série TI' => 'SER-TI'];

    /** Its subjects, by the department they belong to: [name, code, school level (none: both)]. */
    public const FRENCH_SUBJECTS = [
        'Languages' => [['Français', 'F-FRA'], ['Anglais', 'F-ANG'], ['Allemand', 'F-ALL', 'secondary'], ['Espagnol', 'F-ESP', 'secondary'],
            ['Littérature', 'F-LIT', 'secondary'], ['Langues et cultures nationales', 'F-LCN', 'nursery_primary']],
        'Mathematics' => [['Mathématiques', 'F-MAT']],
        'Sciences' => [['Physique', 'F-PHY', 'secondary'], ['Chimie', 'F-CHI', 'secondary'], ['Sciences de la vie et de la terre', 'F-SVT', 'secondary'],
            ['Informatique', 'F-INF', 'secondary'], ['Sciences et technologies', 'F-SCT', 'nursery_primary'],
            ["Technologies de l'information et de la communication", 'F-TIC', 'nursery_primary']],
        'Social Sciences' => [['Histoire', 'F-HIS', 'secondary'], ['Géographie', 'F-GEO', 'secondary'], ['Éducation à la citoyenneté', 'F-ECM', 'secondary'],
            ['Philosophie', 'F-PHI', 'secondary'], ['Sciences humaines et sociales', 'F-SHS', 'nursery_primary']],
        'Technical Studies' => [['Travail manuel', 'F-TM', 'secondary'], ['Développement personnel', 'F-DEV', 'nursery_primary'],
            ['Éducation artistique', 'F-ART', 'nursery_primary']],
        'Physical Education' => [['Éducation physique et sportive', 'F-EPS']],
    ];

    /**
     * The trades of a commercial or technical school (English-speaking side):
     * name => [code, what it is]. They are streams, like Science and Arts.
     */
    public const TRADES = [
        'Accountancy' => ['T-ACC', 'Commercial: accounting and book-keeping'],
        'Secretarial Studies' => ['T-SEC', 'Commercial: office work, keyboarding and correspondence'],
        'Marketing' => ['T-MKT', 'Commercial: selling, advertising and the market'],
        'Electricity' => ['T-ELE', 'Industrial: electrical installation and equipment'],
        'Building Construction' => ['T-BC', 'Industrial: masonry, building and civil works'],
        'Motor Mechanics' => ['T-MM', 'Industrial: motor vehicle repair and maintenance'],
        'Clothing and Fashion' => ['T-CF', 'Industrial: dress-making and the clothing trade'],
    ];

    /** The séries of French-speaking technical education: name => [code, what it is]. */
    public const TECHNICAL_SERIES = [
        'Série ACA' => ['SER-ACA', 'Action et communication administratives'],
        'Série ACC' => ['SER-ACC', 'Action et communication commerciales'],
        'Série CG' => ['SER-CG', 'Comptabilité et gestion'],
        'Série F2' => ['SER-F2', 'Électronique'],
        'Série F3' => ['SER-F3', 'Électrotechnique'],
        'Série F4' => ['SER-F4', 'Génie civil'],
        'Série IH' => ['SER-IH', "Industries de l'habillement"],
    ];

    /** Their subjects, by section and department: [name, code]. */
    public const TECHNICAL_SUBJECTS = [
        'english' => [
            'Commercial Studies' => [['Business Mathematics', 'BMA'], ['Office Practice', 'OFP'], ['Keyboarding', 'KEY'], ['Shorthand', 'SHD'],
                ['Marketing', 'MKT'], ['Commercial Law', 'CLW'], ['Business Communication', 'BCM'], ['Information Processing', 'IPR'],
                ['Cost Accounting', 'CAC'], ['Entrepreneurship', 'ENT']],
            'Technical Studies' => [['Engineering Science', 'ESC'], ['Workshop Technology', 'WST'], ['Electrical Technology', 'ELT'],
                ['Building Construction', 'BCN'], ['Motor Vehicle Mechanics', 'MVM'], ['Clothing and Textiles', 'CLT'], ['Industrial Computing', 'ICP']],
        ],
        'french' => [
            'Commercial Studies' => [['Comptabilité générale', 'F-CGE'], ['Comptabilité analytique', 'F-CAN'], ['Droit', 'F-DRT'],
                ['Économie générale', 'F-ECG'], ['Techniques commerciales', 'F-TCO'], ['Mathématiques financières', 'F-MFI'],
                ['Bureautique', 'F-BUR'], ['Communication professionnelle', 'F-CPR'], ['Techniques administratives', 'F-TAD'],
                ['Organisation et gestion des entreprises', 'F-OGE'], ['Entrepreneuriat', 'F-ENT']],
            'Technical Studies' => [['Dessin technique', 'F-DTE'], ['Technologie', 'F-TEC'], ["Travaux pratiques d'atelier", 'F-TPA'],
                ['Électrotechnique', 'F-ELT'], ['Électronique', 'F-ELN'], ['Mécanique', 'F-MEC'], ['Génie civil', 'F-GCV'], ['Habillement', 'F-HAB']],
        ],
    ];

    /** The fee a technical school charges for its workshops. */
    public const PRACTICALS_FEE = ['Practicals Fee', 'PRA'];

    /** Is the commercial and technical section still to be added? */
    public function technicalMissing(): bool
    {
        return ! Stream::where('code', self::TRADES['Accountancy'][0])->exists();
    }

    /**
     * The commercial and technical section: the trades as streams of the
     * classes that have streams (from the first class too, when the trades
     * begin there), their subjects, and a practicals fee. A French-speaking
     * section gets its technical séries and subjects. Only what is not there
     * yet; the classes themselves stay as they are.
     *
     * @return int the streams and séries added
     */
    public function addTechnicalSection(bool $fromFirstClass = false): int
    {
        return DB::transaction(function () use ($fromFirstClass) {
            $added = 0;
            foreach (['english' => self::TRADES, 'french' => self::TECHNICAL_SERIES] as $system => $streams) {
                if (! Form::where('education_system', $system)->exists()) {
                    continue;
                }
                $ids = collect($streams)->map(function ($about, $name) use (&$added) {
                    $stream = Stream::firstOrCreate(['code' => $about[0]], ['name' => $name, 'description' => $about[1]]);
                    $stream->wasRecentlyCreated && $added++;

                    return $stream->id;
                })->values();

                $forms = Form::where('education_system', $system)->where('school_level', 'secondary')
                    ->where(fn ($q) => $q->where('has_streams', true)->when($fromFirstClass, fn ($q) => $q->orWhere('level', 'first_cycle')))->get();
                foreach ($forms as $form) {
                    $form->has_streams || $form->update(['has_streams' => true]);
                    $form->streams()->syncWithoutDetaching($ids);
                }

                foreach (self::TECHNICAL_SUBJECTS[$system] as $department => $subjects) {
                    $in = Department::firstOrCreate(['name' => $department])->id;
                    foreach ($subjects as [$name, $code]) {
                        Subject::firstOrCreate(['code' => $code], ['name' => $name, 'department_id' => $in, 'school_level' => 'secondary']);
                    }
                }
            }

            [$name, $code] = self::PRACTICALS_FEE;
            $fee = FeeCategory::firstOrCreate(['code' => $code], ['name' => $name, 'is_mandatory' => false, 'is_refundable' => false, 'is_active' => true]);
            $cash = $this->account(self::CASH);
            $fees = $this->account(self::OTHER_FEES);
            if ($cash && $fees && ! DefaultAccountMapping::where('mapping_type', 'fee_payment')->where('category_id', $fee->id)->exists()) {
                DefaultAccountMapping::create(['mapping_type' => 'fee_payment', 'category_id' => $fee->id, 'debit_account_id' => $cash, 'credit_account_id' => $fees, 'status' => 'active']);
            }
            // On its line of the Income & Expenditure sheet, like the other fees.
            app(BudgetLineTemplate::class)->fileKinds();

            return $added;
        });
    }

    /**
     * The French-speaking section's classes, séries and subjects. Only what
     * is not there yet.
     */
    public function addFrenchSection(): int
    {
        return DB::transaction(function () {
            $series = collect(self::SERIES)->map(fn ($code, $name) => Stream::firstOrCreate(['code' => $code], ['name' => $name])->id)->values();
            $added = 0;
            foreach (self::FRENCH_CLASSES as [$name, $short, $school, $level, $order, $inSeries]) {
                if (Form::where('name', $name)->exists()) {
                    continue;
                }
                $form = Form::create(['name' => $name, 'short_name' => $short, 'school_level' => $school, 'level' => $level,
                    'education_system' => 'french', 'display_order' => $order, 'has_streams' => $inSeries]);
                $inSeries && $form->streams()->attach($series);
                $added++;
            }
            foreach (self::FRENCH_SUBJECTS as $department => $subjects) {
                $in = Department::where('name', $department)->value('id');
                foreach ($subjects as $subject) {
                    Subject::firstOrCreate(['code' => $subject[1]], ['name' => $subject[0], 'department_id' => $in, 'school_level' => $subject[2] ?? null]);
                }
            }
            // A running school has its sequences already: the new classes take them too.
            $this->linkSequences();

            return $added;
        });
    }

    /**
     * Take the English-speaking section away from a school that has none. Only
     * for a new installation: a class or subject anything hangs on stays.
     */
    public function dropEnglishSection(): void
    {
        DB::transaction(function () {
            Form::where('education_system', 'english')->whereDoesntHave('classSections')
                ->whereDoesntHave('feeStructures')->whereDoesntHave('subjects')->get()->each->delete();
            $french = collect(self::FRENCH_SUBJECTS)->flatten(1)->pluck(1);
            Subject::whereNotIn('code', $french)->whereNotIn('id', DB::table('form_subject')->select('subject_id'))->get()->each->delete();
            Stream::whereNotIn('code', array_values(self::SERIES))->whereNotIn('id', DB::table('form_stream')->select('stream_id'))->get()->each->delete();
        });
    }

    /**
     * The parts the school does not have yet, and what each would add.
     *
     * @return array<string, array{label: string, adds: string}>
     */
    public function missing(): array
    {
        $parts = [];
        if (! AcademicSession::exists()) {
            [$from, $to] = $this->yearDates();
            $parts['year'] = ['label' => __('School year'), 'adds' => __(':year, from :start to :end', ['year' => $from->year.'/'.$to->year, 'start' => format_date($from), 'end' => format_date($to)])];
        }
        if (! Term::exists()) {
            $parts['terms'] = ['label' => __('Terms'), 'adds' => __('First, Second and Third Term, with the usual dates. Check them against the ministry\'s calendar.')];
        }
        if (! Batch::where('is_active', true)->exists()) {
            $parts['intake'] = ['label' => __('Intake'), 'adds' => __('The intake of :year, which the matricules are drawn from.', ['year' => $this->yearDates()[0]->year])];
        }
        if (! Sequence::exists()) {
            $parts['sequences'] = ['label' => __('Sequences'), 'adds' => __('Six sequences, two in each term, for every class except the nursery.')];
        }
        if (! IncomeCategory::exists()) {
            $parts['income'] = ['label' => __('Kinds of income'), 'adds' => $this->names(array_keys(self::INCOME))];
        }
        if (! ExpenseCategory::exists()) {
            $parts['expense'] = ['label' => __('Kinds of expense'), 'adds' => $this->names(array_keys(self::EXPENSE))];
        }
        if (! Designation::exists()) {
            $parts['designations'] = ['label' => __('Posts held by the staff'), 'adds' => $this->names($this->posts())];
        }
        if (! FiscalYear::forDate(today()->toDateString())) {
            $last = FiscalYear::orderByDesc('end_date')->first();
            $parts['fiscal_year'] = ['label' => __('Fiscal year'), 'adds' => $last
                ? __('The year after :year, with its twelve months.', ['year' => $last->name])
                : __('This year, with its twelve months, for the accounts to be kept in.')];
        }
        // A school set up before the accounting module has no chart at all, and
        // without one nothing below could be offered: it read "nothing is missing".
        $chart = ChartOfAccount::withTrashed()->exists();
        if (! $chart) {
            $parts['chart'] = ['label' => __('Chart of accounts'), 'adds' => __('The OHADA accounts a school uses. The cash box and the mappings below need it.')];
        }
        if (! PaymentAccount::exists() && (! $chart || $this->account(self::CASH))) {
            $parts['cash_box'] = ['label' => __('Cash box'), 'adds' => __('One cash box, empty, linked to the cash account of the ledger.')];
        }
        if (! $chart) {
            $parts['mappings'] = ['label' => __('Account mappings'), 'adds' => __('The usual accounts for the fees and for each kind of income and expense.')];
        } elseif ($rules = $this->rulesToAdd()) {
            $parts['mappings'] = ['label' => __('Account mappings'), 'adds' => __('The usual accounts for: :names', ['names' => collect($rules)->pluck('title')->implode(', ')])];
        } elseif (isset($parts['income']) || isset($parts['expense'])) {
            $parts['mappings'] = ['label' => __('Account mappings'), 'adds' => __('The usual accounts for the kinds of income and expense added here.')];
        }

        // An income or expense is only recorded against a category that is on a
        // line of the sheet (BudgetLineChoices).
        if (! BudgetLine::exists()) {
            $parts['sheet'] = ['label' => __('Income & Expenditure sheet'), 'adds' => __('The usual lines of the sheet, with the usual kinds of income and expense filed under them.')];
        } elseif (($unfiled = app(BudgetLineTemplate::class)->unfiled())->isNotEmpty()) {
            $parts['sheet'] = ['label' => __('Income & Expenditure sheet'), 'adds' => __('Files under their usual line: :names', ['names' => $unfiled->map(fn ($row) => $row['category']->title ?? $row['category']->name)->implode(', ')])];
        }

        return $parts;
    }

    /**
     * Add the parts asked for (all that are missing, by default).
     *
     * @param  list<string>|null  $only
     * @param  string  $accountingYear  "calendar" (1 January to 31 December, the SYSCOHADA year) or "school" (1 September to 31 August); used for a first fiscal year only
     * @return list<string> the parts added
     */
    public function add(?array $only = null, string $accountingYear = 'calendar'): array
    {
        return DB::transaction(function () use ($only, $accountingYear) {
            $added = [];
            foreach (array_keys($this->missing()) as $part) {
                if (in_array($part, ['mappings', 'sheet'], true) || ($only !== null && ! in_array($part, $only, true))) {
                    continue;
                }
                if ($part === 'cash_box' && ! $this->account(self::CASH)) {
                    continue; // The chart was not ticked: a cash box outside the ledger would be worse than none.
                }
                match ($part) {
                    'year' => $this->addYear(),
                    'terms' => $this->addTerms(),
                    'intake' => $this->addIntake(),
                    'sequences' => $this->addSequences(),
                    'income' => $this->addKinds(IncomeCategory::class, array_keys(self::INCOME)),
                    'expense' => $this->addKinds(ExpenseCategory::class, array_keys(self::EXPENSE)),
                    'designations' => $this->addKinds(Designation::class, $this->posts()),
                    'fiscal_year' => $this->addFiscalYear($accountingYear),
                    'chart' => (new \Database\Seeders\OhadaChartOfAccountsSeeder)->run(),
                    'cash_box' => $this->addCashBox(),
                };
                $added[] = $part;
            }
            // Last: they are for the kinds of income and expense just added too.
            if (($only === null || in_array('mappings', $only, true)) && $this->addMappings() > 0) {
                $added[] = 'mappings';
            }
            $sheet = app(BudgetLineTemplate::class);
            if ($only === null || in_array('sheet', $only, true)) {
                $lines = BudgetLine::exists() ? 0 : $sheet->load()['created'];
                if ($lines + $sheet->fileKinds() > 0) {
                    $added[] = 'sheet';
                }
            } elseif (array_intersect(['income', 'expense'], $added)) {
                $sheet->fileKinds();
            }

            return $added;
        });
    }

    /** Fill in the mappings the standard knows, and leave every other blank as it is. */
    public function addMappings(): int
    {
        $rules = $this->rulesToAdd();
        foreach ($rules as $rule) {
            DefaultAccountMapping::updateOrCreate(
                ['mapping_type' => $rule['type'], 'category_id' => $rule['category_id']],
                ['debit_account_id' => $rule['debit'], 'credit_account_id' => $rule['credit'], 'status' => 'active']
            );
        }

        return count($rules);
    }

    // ── The parts ───────────────────────────

    /** @return array{0: Carbon, 1: Carbon} the school year today falls in; August is already the next one */
    private function yearDates(): array
    {
        $first = today()->month >= 8 ? today()->year : today()->year - 1;

        return [Carbon::create($first, 9, 1), Carbon::create($first + 1, 7, 31)];
    }

    private function addYear(): void
    {
        [$from, $to] = $this->yearDates();
        AcademicSession::create([
            'name' => $from->year.'/'.$to->year, 'start_date' => $from->toDateString(), 'end_date' => $to->toDateString(),
            'status' => 'active', 'is_current' => true,
        ]);
    }

    private function addTerms(): void
    {
        $year = AcademicSession::current() ?? AcademicSession::orderByDesc('start_date')->first();
        [$from, $to] = $year ? [$year->start_date, $year->end_date] : $this->yearDates();
        $next = $from->year + 1;
        $dates = [
            1 => [$from->toDateString(), $from->year.'-12-20'],
            2 => [$next.'-01-05', $next.'-03-31'],
            3 => [$next.'-04-13', $to->toDateString()],
        ];
        $now = collect($dates)->filter(fn ($d) => $d[0] <= today()->toDateString())->keys()->last() ?? 1;

        foreach ([1 => 'First Term', 2 => 'Second Term', 3 => 'Third Term'] as $number => $name) {
            Term::create(['term_number' => $number, 'name' => $name, 'start_date' => $dates[$number][0], 'end_date' => $dates[$number][1], 'is_current' => $number === $now]);
        }
    }

    private function addIntake(): void
    {
        $year = $this->yearDates()[0]->year;
        Batch::firstOrCreate(['shortcode' => substr((string) $year, -2)], ['name' => 'Intake '.$year])->update(['is_active' => true]);
    }

    private function addSequences(): void
    {
        collect(range(1, 6))->each(fn ($n) => Sequence::create(['sequence_number' => $n, 'name' => 'Sequence '.$n, 'weight' => 50]));
        $this->linkSequences();
    }

    /** Every class but the nursery's, that has no sequences yet, takes two in each term. */
    private function linkSequences(): void
    {
        $sequences = Sequence::orderBy('sequence_number')->get()->values();
        $terms = Term::orderBy('term_number')->get()->keyBy('term_number');
        if ($sequences->isEmpty()) {
            return;
        }
        // The nursery is rated by competence, not in sequences.
        $forms = Form::where('level', '!=', 'nursery')->whereNotIn('id', DB::table('form_sequence')->select('form_id'))->pluck('id');

        $rows = [];
        foreach ($forms as $form) {
            foreach ($sequences as $i => $sequence) {
                if ($term = $terms->get(intdiv($i, 2) + 1)) {
                    $rows[] = ['form_id' => $form, 'stream_id' => null, 'term_id' => $term->id, 'sequence_id' => $sequence->id, 'created_at' => now(), 'updated_at' => now()];
                }
            }
        }
        DB::table('form_sequence')->insert($rows);
    }

    /** @param  list<string>  $names */
    private function addKinds(string $model, array $names): void
    {
        foreach ($names as $name) {
            $model::create(['title' => $name, 'slug' => Str::slug($name), 'status' => true]);
        }
    }

    private function addFiscalYear(string $accountingYear): void
    {
        $last = FiscalYear::orderByDesc('end_date')->first();
        if ($last) {
            // As the school has always done it, from where it stopped.
            $from = $last->end_date->copy()->addDay();
            while ($from->copy()->addYear()->lte(today())) {
                $from->addYear();
            }
        } else {
            $from = $accountingYear === 'school'
                ? Carbon::create(today()->month >= 9 ? today()->year : today()->year - 1, 9, 1)
                : Carbon::create(today()->year, 1, 1);
        }
        $to = $from->copy()->addYear()->subDay();

        FiscalYear::create([
            'name' => $from->year === $to->year ? (string) $from->year : $from->year.'/'.$to->year,
            'start_date' => $from->toDateString(), 'end_date' => $to->toDateString(), 'is_active' => true, 'created_by' => auth()->id(),
        ])->generatePeriods();
    }

    private function addCashBox(): void
    {
        $type = PaymentAccountType::firstOrCreate(['slug' => 'cash-box'], ['title' => 'Cash Box', 'status' => true]);
        PaymentAccount::create([
            'title' => __('Cash box'), 'account_type_id' => $type->id, 'chart_of_account_id' => $this->account(self::CASH),
            'opening_balance' => 0, 'current_balance' => 0, 'status' => true, 'created_by' => auth()->id(),
        ]);
    }

    // ── Mappings ────────────────────────────

    /**
     * The rules that are missing and that the standard knows. A kind of
     * income or expense the school named itself is left for the accountant:
     * a guess would hide it, and unmapped it shows on Ledger Health.
     *
     * @return list<array{type: string, category_id: ?int, title: string, debit: int, credit: int}>
     */
    private function rulesToAdd(): array
    {
        $cash = $this->account(self::CASH);
        if (! $cash) {
            return [];
        }
        $have = DefaultAccountMapping::whereNotNull('debit_account_id')->whereNotNull('credit_account_id')->where('status', 'active')
            ->get()->map(fn ($m) => $m->mapping_type.':'.$m->category_id)->flip();

        $wanted = [];
        foreach (FeeCategory::where('is_active', true)->orderBy('id')->get() as $fee) {
            $wanted[] = ['fee_payment', $fee->id, $fee->name, self::CASH, $this->feeAccount($fee)];
        }
        foreach ([[IncomeCategory::class, 'income', self::INCOME], [ExpenseCategory::class, 'expense', self::EXPENSE]] as [$model, $type, $known]) {
            foreach ($model::where('status', true)->orderBy('id')->get() as $kind) {
                if ($code = $this->knownAs($kind->title, $known)) {
                    $code = $type === 'income' && ! $this->account($code) ? self::OTHER_INCOME : $code;
                    $wanted[] = $type === 'income' ? [$type, $kind->id, $kind->title, self::CASH, $code] : [$type, $kind->id, $kind->title, $code, self::CASH];
                }
            }
        }
        $wanted[] = ['student_credit', null, __('Over-payments Held as Credit'), self::CASH, self::ADVANCES];
        $wanted[] = ['credit_applied', null, __('Credit Applied to Fees'), self::ADVANCES, self::TUITION];
        $wanted[] = ['arrears_collected', null, __('Arrears From Before the System, Collected'), self::CASH, self::RECEIVABLE];
        $wanted[] = ['credit_refund', null, __('Credit Refunded to Families'), self::ADVANCES, self::CASH];

        $rules = [];
        foreach ($wanted as [$type, $category, $title, $debit, $credit]) {
            $debitId = $this->account($debit);
            $creditId = $this->account($credit);
            if ($debitId && $creditId && ! $have->has($type.':'.$category)) {
                $rules[] = ['type' => $type, 'category_id' => $category, 'title' => $title, 'debit' => $debitId, 'credit' => $creditId];
            }
        }

        return $rules;
    }

    private function feeAccount(FeeCategory $fee): string
    {
        $name = Str::lower(Str::ascii($fee->name));

        return match (true) {
            $fee->is_tuition, str_contains($name, 'tuition'), str_contains($name, 'scolarite'), str_contains($name, 'pension') => self::TUITION,
            str_contains($name, 'registration'), str_contains($name, 'inscription'), str_contains($name, 'admission') => self::REGISTRATION,
            (str_contains($name, 'exam') || str_contains($name, 'examen')) && $this->account(self::EXAM_FEES) => self::EXAM_FEES,
            default => self::OTHER_FEES,
        };
    }

    /** @param  array<string, string>  $known */
    private function knownAs(string $title, array $known): ?string
    {
        foreach ($known as $name => $code) {
            if (mb_strtolower(trim(StockName::keep($title))) === mb_strtolower($name)) {
                return $code;
            }
        }

        return null;
    }

    /** @var array<string, ?int> */
    private array $accounts = [];

    /** The detail account under a code of the installed chart, whatever number it has today. */
    private function account(string $code): ?int
    {
        return $this->accounts[$code] ??= ChartOfAccount::postable()->where('account_code', ChartSyscohada::current($code))->value('id');
    }

    /** @param  list<string>  $names */
    private function names(array $names): string
    {
        return collect($names)->map(fn ($n) => StockName::show($n))->implode(', ');
    }
}
