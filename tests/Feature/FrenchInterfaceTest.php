<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FrenchInterfaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_admin_interface_renders_in_french(): void
    {
        Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);

        $admin = User::create([
            'first_name' => 'Ada', 'last_name' => 'Admin',
            'email' => 'admin@example.test', 'password' => 'password',
            'role' => 'super_admin', 'is_active' => true,
        ]);

        $html = $this->withSession(['locale' => 'fr'])
            ->actingAs($admin)
            ->get(route('admin.audit-log.index'))
            ->assertSuccessful()
            ->getContent();

        $this->assertStringContainsString('Journal d', $html, 'the audit log heading should be French');
        $this->assertStringNotContainsString('Who changed what', $html);
    }

    public function test_the_language_switcher_changes_the_locale(): void
    {
        $this->get(route('lang.switch', 'fr'))->assertRedirect();
        $this->assertSame('fr', session('locale'));

        $this->get(route('lang.switch', 'en'))->assertRedirect();
        $this->assertSame('en', session('locale'));
    }

    /** An address that leads nowhere is met before the session opens: its page was in English for everyone. */
    public function test_a_page_that_does_not_exist_says_so_in_the_reader_s_language(): void
    {
        $this->get('/no-such-page')->assertNotFound()->assertDontSee(__('Page not found', [], 'fr'));

        $this->get(route('lang.switch', 'fr'))->assertPlainCookie(\App\Http\Middleware\SetLocale::COOKIE, 'fr');
        $this->flushSession();
        app()->setLocale('en');

        $this->withUnencryptedCookie(\App\Http\Middleware\SetLocale::COOKIE, 'fr')
            ->get('/no-such-page')->assertNotFound()->assertSee(__('Page not found', [], 'fr'));

        app()->setLocale('en');
        $this->withUnencryptedCookie(\App\Http\Middleware\SetLocale::COOKIE, 'xx')
            ->get('/no-such-page')->assertNotFound()->assertDontSee(__('Page not found', [], 'fr'));
    }

    /** A record is looked up after the session opens and before the language is set. */
    public function test_a_record_that_is_gone_says_so_in_the_reader_s_language(): void
    {
        $branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        $admin = User::create([
            'first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test',
            'password' => 'password', 'role' => 'super_admin', 'is_active' => true,
        ]);
        $this->withSession(['locale' => 'fr'])->actingAs($admin);

        $this->get(route('admin.students.show', 999))->assertNotFound()->assertSee(__('Page not found', [], 'fr'));

        $year = \App\Models\FiscalYear::create(['branch_id' => $branch->id, 'name' => '2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'is_active' => true]);
        $year->periods()->exists() || \App\Models\AccountingPeriod::create(['branch_id' => $branch->id, 'fiscal_year_id' => $year->id, 'period_number' => 12, 'name' => 'December 2026', 'start_date' => '2026-12-01', 'end_date' => '2026-12-31']);
        $this->get(route('admin.accounting-periods.index', $year))->assertOk()->assertSee('Décembre 2026')->assertDontSee('December 2026');
    }

    /** Signing out empties the session; the language chosen on this computer stays. */
    public function test_the_language_outlives_the_session(): void
    {
        // The page of the parents' sign-in opens before any account of the school exists.
        $this->withUnencryptedCookie(\App\Http\Middleware\SetLocale::COOKIE, 'fr')->get(route('parent.login'))->assertOk();
        $this->assertSame('fr', app()->getLocale());

        $this->withSession(['locale' => 'en'])->get(route('parent.login'))->assertOk();
        $this->assertSame('en', app()->getLocale(), 'what is chosen now comes first');
    }

    public function test_an_unknown_locale_is_ignored(): void
    {
        $this->withSession(['locale' => 'fr'])->get(route('lang.switch', 'de'));

        $this->assertSame('fr', session('locale'), 'only en/fr are accepted');
    }
}
