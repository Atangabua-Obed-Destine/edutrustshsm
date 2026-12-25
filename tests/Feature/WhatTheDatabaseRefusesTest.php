<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\RoomController;
use App\Models\AcademicSession;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Budget;
use App\Models\ChartOfAccount;
use App\Models\FiscalYear;
use App\Models\FixedAsset;
use App\Models\FixedAssetCategory;
use App\Models\JournalEntry;
use App\Models\LeaveType;
use App\Models\Room;
use App\Models\SchoolSetting;
use App\Models\TaxGroup;
use App\Models\TaxSetting;
use App\Models\User;
use App\Services\Accounting\Concerns\PostsJournalEntries;
use App\Support\Refusal;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * SQLite, which these tests use, keeps a text of any length and any word in a
 * list of choices. MySQL, which the school uses, refuses them: the form was
 * lost to an error page, or the person was shown SQL. What a form accepts is
 * what its column holds, and what still slips through comes back in words.
 */
class WhatTheDatabaseRefusesTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        SchoolSetting::create(['branch_id' => $this->branch->id, 'school_name' => 'Test School', 'school_code' => 'TS', 'school_level_mode' => 'both']);
        $this->admin = User::create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
        $this->admin->branches()->attach($this->branch->id, ['is_default' => true]);
        $this->actingAs($this->admin);
    }

    private function refusal(string $said): QueryException
    {
        return new QueryException('mysql', 'insert into `x` (`secret`) values (?)', ['typed'], new \PDOException($said));
    }

    // ── In words ──────────────────────────────────────────────────────────

    public function test_what_mysql_says_is_put_in_words(): void
    {
        foreach ([
            "SQLSTATE[22001]: String data, right truncated: 1406 Data too long for column 'description' at row 1" => 'Not saved: "Description" is too long. Shorten it and try again.',
            "SQLSTATE[22003]: Numeric value out of range: 1264 Out of range value for column 'amount' at row 1" => 'Not saved: the number in "Amount" is too large.',
            "SQLSTATE[23000]: Integrity constraint violation: 1048 Column 'fixed_amount' cannot be null" => 'Not saved: "Fixed amount" cannot be left empty.',
            "SQLSTATE[01000]: Warning: 1265 Data truncated for column 'type' at row 1" => 'Not saved: what is in "Type" cannot be kept there. Correct it and try again.',
            "SQLSTATE[22007]: Invalid datetime format: 1292 Incorrect datetime value: '2050-12-31 00:00:00' for column `school`.`announcements`.`expires_at` at row 1" => 'Not saved: what is in "Expires at" cannot be kept there. Correct it and try again.',
            "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '1406' for key 'x_unique'" => 'Not saved: the same record is already there.',
            "SQLSTATE[23000]: Integrity constraint violation: 1451 Cannot delete or update a parent row: a foreign key constraint fails" => 'Not deleted: other records still use this one.',
            'SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded' => 'Not saved: the database refused it. Try again; if it happens again, tell the person who looks after EduTrust.',
        ] as $said => $words) {
            $this->assertSame($words, Refusal::says($this->refusal($said)));
        }
        $this->assertSame('This month is closed.', Refusal::says(new \RuntimeException('This month is closed.')));
    }

    public function test_the_box_is_named_in_the_language_of_the_screens(): void
    {
        app()->setLocale('fr');
        foreach (['amount' => 'Montant', 'original_amount' => 'Montant d\'origine', 'start_date' => 'Date de début', 'class_section_id' => 'Classe', 'father_name' => __('Father Name')] as $column => $name) {
            $this->assertSame('Non enregistré : le nombre dans « '.$name.' » est trop grand.',
                Refusal::says($this->refusal("SQLSTATE[22003]: Numeric value out of range: 1264 Out of range value for column '$column' at row 1")));
        }
    }

    public function test_the_form_comes_back_with_what_was_typed_and_no_sql(): void
    {
        Room::creating(fn () => throw $this->refusal("SQLSTATE[22001]: String data, right truncated: 1406 Data too long for column 'name' at row 1"));

        $this->from(route('admin.rooms.index'))->post(route('admin.rooms.store'), ['name' => 'Salle polyvalente', 'capacity' => 80, 'password' => 'secret-word'])
            ->assertRedirect(route('admin.rooms.index'))->assertSessionHas('error', 'Not saved: "Name" is too long. Shorten it and try again.')
            ->assertSessionHasInput('name', 'Salle polyvalente')->assertSessionMissing('_old_input.password');
        $this->postJson(route('admin.rooms.store'), ['name' => 'Salle polyvalente'])->assertStatus(422)->assertJson(['message' => 'Not saved: "Name" is too long. Shorten it and try again.']);
    }

    public function test_a_fault_that_is_not_about_a_value_is_still_an_error_page(): void
    {
        config(['app.debug' => false]);
        Room::creating(fn () => throw $this->refusal("SQLSTATE[42S22]: Column not found: 1054 Unknown column 'floor' in 'field list'"));
        $this->post(route('admin.rooms.store'), ['name' => 'P1'])->assertStatus(500)->assertDontSee('SQLSTATE');
    }

    public function test_no_screen_shows_the_message_of_a_database_fault_as_it_came(): void
    {
        $raw = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path('Http/Controllers'))) as $file) {
            if ($file->isFile() && str_contains((string) file_get_contents($file->getPathname()), '$output = $e->getMessage()')) {
                $raw[] = $file->getFilename();
            }
            if ($file->isFile() && preg_match('/catch \(\\\\?(?:RuntimeException|Exception|Throwable) \$e\)\s*\{(?:(?!\n        \}).)*?(?:with\(|\[\] =)[^;]*\$e->getMessage\(\)/s', file_get_contents($file->getPathname()))) {
                $raw[] = $file->getFilename();
            }
        }
        $this->assertSame([], $raw, 'use App\Support\Refusal::says($e)');
    }

    // ── What the forms accept, the columns hold ───────────────────────────

    public function test_every_kind_of_room_the_form_offers_is_kept_and_an_empty_box_takes_the_usual(): void
    {
        $page = $this->get(route('admin.rooms.index'))->assertOk();
        foreach (RoomController::KINDS as $kind => $name) {
            $page->assertSee('<option value="'.$kind.'"', false);
            $this->post(route('admin.rooms.store'), ['name' => 'Room '.$kind, 'capacity' => '', 'type' => $kind])->assertSessionHasNoErrors()->assertSessionHas('success');
            $this->assertSame([$kind, 60], (fn ($r) => [$r->type, (int) $r->capacity])(Room::where('name', 'Room '.$kind)->sole()));
        }
        $this->get(route('admin.rooms.index'))->assertSee('Computer Lab')->assertSee('Workshop');
        $this->post(route('admin.rooms.store'), ['name' => 'P1', 'type' => ''])->assertSessionHas('success');
        $room = Room::where('name', 'P1')->sole()->fresh();
        $this->assertSame('classroom', $room->type);

        $room->update(['type' => 'library', 'capacity' => 25]);
        $this->put(route('admin.rooms.update', $room), ['name' => 'P1', 'type' => '', 'capacity' => '', 'is_active' => 1])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame(['library', 25], [$room->fresh()->type, (int) $room->fresh()->capacity]);
        $this->post(route('admin.rooms.store'), ['name' => 'P2', 'type' => 'Garage'])->assertSessionHasErrors('type');
    }

    public function test_a_figure_that_was_emptied_is_a_nought(): void
    {
        $tax = ['tax_title' => 'IRPP', 'min_amount' => 0, 'max_amount' => 0, 'tax_type' => 1, 'percentage' => 10, 'paid_by' => 'employee',
            'bracket_order' => '', 'max_no_taxable_amount' => '', 'fixed_amount' => '', 'employer_percentage' => '', 'employer_fixed_amount' => ''];
        $this->post(route('admin.tax-settings.store'), $tax)->assertSessionHasNoErrors()->assertSessionHas('success');
        $made = TaxSetting::where('tax_title', 'IRPP')->sole();
        $this->assertEquals([0, 0, 0, 0, 0], [$made->bracket_order, $made->max_no_taxable_amount, $made->fixed_amount, $made->employer_percentage, $made->employer_fixed_amount]);
        // The amount in francs typed in the box for the per cent.
        $this->post(route('admin.tax-settings.store'), ['tax_title' => 'CFC', 'percentage' => 15000] + $tax)->assertSessionHasErrors('percentage');

        $this->post(route('admin.tax-groups.store'), ['title' => 'CNPS', 'is_progressive' => 0, 'display_order' => ''])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame(0, (int) TaxGroup::where('title', 'CNPS')->sole()->display_order);

        $account = fn (string $code, int $class, string $type, string $side) => ChartOfAccount::create(['branch_id' => $this->branch->id, 'account_code' => $code, 'account_name' => 'Account '.$code,
            'class_number' => $class, 'account_type' => $type, 'account_category' => 'detail', 'normal_balance' => $side, 'is_active' => true])->id;
        FiscalYear::create(['branch_id' => $this->branch->id, 'name' => 'FY', 'start_date' => now()->startOfYear(), 'end_date' => now()->endOfYear(), 'is_active' => true])->generatePeriods();
        $kind = FixedAssetCategory::create(['branch_id' => $this->branch->id, 'name' => 'Computers', 'asset_account_id' => $account('244', 2, 'asset', 'debit'), 'accumulated_depreciation_account_id' => $account('284', 2, 'asset', 'credit'),
            'depreciation_expense_account_id' => $account('681', 6, 'expense', 'debit'), 'default_useful_life_years' => 4, 'default_method' => 'straight_line', 'is_active' => true]);
        $this->post(route('admin.fixed-assets.store'), ['fixed_asset_category_id' => $kind->id, 'code' => 'PC1', 'name' => 'Computer', 'acquisition_date' => now()->toDateString(), 'cost' => 400000,
            'salvage_value' => '', 'useful_life_years' => 4, 'method' => 'straight_line'])->assertSessionHasNoErrors();
        $this->assertEquals(0, FixedAsset::where('code', 'PC1')->sole()->salvage_value);
    }

    public function test_the_name_of_a_year_and_numbers_typed_in_the_wrong_box(): void
    {
        $this->post(route('admin.sessions.store'), ['name' => 'Academic Year 2026/2027', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31', 'status' => 'upcoming'])->assertSessionHasNoErrors();
        $this->assertSame(1, AcademicSession::where('name', 'Academic Year 2026/2027')->count());

        // 2062 typed for 2026: one refusal, and no year half made.
        $this->post(route('admin.fiscal-years.store'), ['name' => 'FY2026', 'start_date' => '2026-01-01', 'end_date' => '2062-12-31'])->assertSessionHas('error', 'A fiscal year is at most 24 months long. Check the two dates.');
        $this->assertSame(0, FiscalYear::count());
        $this->post(route('admin.fiscal-years.store'), ['name' => 'FY2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31'])->assertSessionHas('success');
    }

    public function test_two_titles_that_read_the_same_in_an_address_and_two_sheets_in_one_year(): void
    {
        foreach (['Sick leave paid', 'Sick leave (paid)'] as $title) {
            $this->post(route('admin.leave-types.store'), ['title' => $title, 'days_per_year' => 10, 'is_paid' => 1, 'is_active' => 1])->assertSessionHasNoErrors()->assertSessionHas('success');
        }
        $this->assertSame(['sick-leave-paid', 'sick-leave-paid-2'], LeaveType::orderBy('id')->pluck('slug')->all());

        foreach ([['2026-01-01', '2026-08-31'], ['2026-09-01', '2027-08-31']] as [$from, $to]) {
            $this->post(route('admin.budget-sheet.store'), ['title' => 'Sheet '.$from, 'start_date' => $from, 'end_date' => $to])->assertSessionHasNoErrors()->assertSessionHas('success');
        }
        $this->assertSame(['IES-2026', 'IES-2026-2'], Budget::orderBy('id')->pluck('budget_code')->all());
    }

    public function test_long_reasons_are_cut_where_the_ledger_keeps_them(): void
    {
        FiscalYear::create(['branch_id' => $this->branch->id, 'name' => 'FY', 'start_date' => now()->startOfYear(), 'end_date' => now()->endOfYear(), 'is_active' => true])->generatePeriods();
        $of = fn (string $code, string $side) => ChartOfAccount::create(['branch_id' => $this->branch->id, 'account_code' => $code, 'account_name' => 'Account '.$code, 'class_number' => (int) $code[0],
            'account_type' => 'asset', 'account_category' => 'detail', 'normal_balance' => $side, 'is_active' => true])->id;
        $books = new class
        {
            use PostsJournalEntries;

            public function post(array $lines, string $why)
            {
                return $this->postEntry(now()->toDateString(), $why, null, null, $lines);
            }

            public function back($entry)
            {
                return $this->postReversal($entry, now()->toDateString(), 'Reversal of '.$entry->entry_number.': '.$entry->description);
            }
        };
        $entry = $books->post([[$of('521', 'debit'), 500, 0], [$of('571', 'debit'), 0, 500, str_repeat('é', 300)]], str_repeat('La facture était au nom d\'un autre. ', 20));
        $back = $books->back($entry);
        foreach ([$entry, $back] as $made) {
            $this->assertSame(255, mb_strlen($made->description));
            $made->lines->each(fn ($line) => $this->assertLessThanOrEqual(255, mb_strlen($line->description)));
        }
        $this->assertTrue((bool) $entry->fresh()->is_reversed);
    }

    public function test_a_browser_with_a_long_name_does_not_stop_the_save(): void
    {
        $this->withHeader('User-Agent', 'Mozilla/5.0 '.str_repeat('[FBAN/FBIOS;FBAV/500.0]', 20))->post(route('admin.rooms.store'), ['name' => 'P1', 'type' => 'hall'])->assertSessionHas('success');
        AuditLog::log('looked', Room::class, 1);
        $this->assertSame(255, mb_strlen(AuditLog::latest('id')->value('user_agent')));
    }


    // ── What was typed and lost, or half saved ────────────────────────────

    public function test_what_is_typed_beside_a_line_of_the_journal_is_kept(): void
    {
        FiscalYear::create(['branch_id' => $this->branch->id, 'name' => 'FY', 'start_date' => now()->startOfYear(), 'end_date' => now()->endOfYear(), 'is_active' => true])->generatePeriods();
        [$bank, $box] = collect(['521', '571'])->map(fn ($code) => ChartOfAccount::create(['branch_id' => $this->branch->id, 'account_code' => $code, 'account_name' => 'Account '.$code, 'class_number' => 5,
            'account_type' => 'asset', 'account_category' => 'detail', 'normal_balance' => 'debit', 'is_active' => true])->id)->all();
        $entry = fn (string $beside) => ['entry_date' => now()->toDateString(), 'journal_type' => 'general', 'description' => 'To the bank',
            'lines' => [['account_id' => $bank, 'debit' => 500, 'credit' => '', 'description' => $beside], ['account_id' => $box, 'debit' => '', 'credit' => 500, 'description' => '']]];

        $this->post(route('admin.journal-entries.store'), $entry('Slip 0045'))->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame(['Slip 0045', null], JournalEntry::sole()->lines()->orderBy('line_number')->pluck('description')->all());
        $this->post(route('admin.journal-entries.store'), $entry(str_repeat('a', 256)))->assertSessionHasErrors('lines.0.description');

        // Not balanced: the lines come back as they were typed, not two empty ones.
        $wrong = $entry('Slip </script> 0046');
        $wrong['lines'][1]['credit'] = 400;
        $this->from(route('admin.journal-entries.create'))->post(route('admin.journal-entries.store'), $wrong)->assertSessionHas('error');
        $page = $this->get(route('admin.journal-entries.create'))->assertOk()->getContent();
        preg_match('/const typed = Object\.values\((.*?) \|\| \{\}\);/', $page, $m);
        $this->assertSame([[(string) $bank, '500', 'Slip </script> 0046'], [(string) $box, null, null]], array_map(fn ($l) => [(string) $l['account_id'], $l['debit'] === null ? null : (string) $l['debit'], $l['description']], json_decode($m[1] ?? '', true) ?? []));
    }

    public function test_a_branch_whose_settings_are_refused_is_not_left_half_made(): void
    {
        SchoolSetting::creating(fn () => throw $this->refusal("SQLSTATE[22001]: String data, right truncated: 1406 Data too long for column 'school_code' at row 1"));
        $this->from(route('admin.branches.index'))->post(route('admin.branches.store'), ['name' => 'Annexe', 'code' => 'ANX'])->assertSessionHas('error');
        $this->assertSame(0, Branch::where('code', 'ANX')->count());
    }

    public function test_a_month_that_does_not_exist_and_a_class_with_no_section_are_refused_on_the_form(): void
    {
        $this->post(route('admin.staff-loans.store'), ['user_id' => $this->admin->id, 'kind' => array_key_first(\App\Models\StaffLoan::KINDS), 'amount' => 1000, 'instalment' => 500,
            'reviewed' => 1, 'start_month' => '2026-13', 'given_on' => now()->toDateString()])->assertSessionHasErrors('start_month');
        $this->post(route('admin.forms.store'), ['name' => 'Form 1', 'short_name' => 'F1', 'school_level' => '', 'level' => 'first_cycle', 'education_system' => 'english', 'display_order' => 1])->assertSessionHasErrors(['school_level', 'level']);
    }


    public function test_what_was_accepted_before_can_still_be_changed(): void
    {
        SchoolSetting::query()->update(['school_code' => 'GBHSBAMEND']);
        \Illuminate\Support\Facades\Cache::flush();
        $intake = \App\Models\Batch::create(['branch_id' => $this->branch->id, 'name' => 'September', 'shortcode' => 'SEPT2026-SCIENCE', 'is_active' => true]);
        $this->put(route('admin.batches.update', $intake), ['name' => 'September', 'shortcode' => 'SEPT2026-SCIENCE', 'is_active' => 0])->assertSessionHasNoErrors();
        $this->assertFalse((bool) $intake->fresh()->is_active);

        $this->post(route('admin.timetable.slots.store'), ['period_number' => 70, 'start_time' => '14:00', 'end_time' => '14:50', 'type' => 'teaching'])->assertSessionHasNoErrors();
        $this->assertSame(1, \App\Models\TimetableSlot::where('period_number', 70)->count());
    }
}
