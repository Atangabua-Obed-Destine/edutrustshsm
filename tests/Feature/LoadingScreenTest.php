<?php

namespace Tests\Feature;

use App\Http\Middleware\SetLocale;
use App\Http\Middleware\TellsFileIsReady;
use App\Models\Branch;
use App\Models\Guardian;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * "One moment": every page shows that something is loading from the first
 * press (partials/going), and a file says when it has come, or the screen
 * would stay up over a page that is not leaving.
 */
class LoadingScreenTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        $admin = User::create(['first_name' => 'Ada', 'last_name' => 'Demo', 'email' => 'ada@going.test', 'password' => 'going-demo-1', 'role' => 'super_admin', 'is_active' => true]);
        $admin->forceFill(['must_change_password' => false])->save();
        $admin->branches()->attach($branch->id, ['is_default' => true]);

        return $admin;
    }

    /** Before anything else on the page, so it works while the rest is still coming. */
    private function assertComesFirst(string $html): void
    {
        $this->assertSame(1, substr_count($html, 'id="going"'));
        $this->assertMatchesRegularExpression('/<body[^>]*>\s*<div id="going"/', $html);
    }

    public function test_pages_before_signing_in_have_it(): void
    {
        $this->admin();
        foreach (['login', 'parent.login', 'apply.login', 'apply.register'] as $page) {
            $this->assertComesFirst($this->get(route($page))->assertOk()->getContent());
        }
    }

    public function test_staff_and_parent_pages_have_it(): void
    {
        $this->assertComesFirst($this->actingAs($this->admin())->get(route('admin.students.index'))->assertOk()->getContent());

        $guardian = (new Guardian)->forceFill([
            'branch_id' => Branch::first()->id, 'portal_access' => true, 'guardian_name' => 'Mami Grace', 'guardian_phone' => '677000111',
            'guardian_email' => 'grace@going.test', 'emergency_contact_name' => 'Mami Grace', 'emergency_contact_phone' => '677000111', 'password' => bcrypt('going-demo-1'),
        ]);
        $guardian->save();
        $this->assertComesFirst($this->actingAs($guardian, 'guardians')->get(route('parent.dashboard'))->assertOk()->getContent());
    }

    public function test_it_speaks_french(): void
    {
        $this->admin();
        $html = $this->withUnencryptedCookie(SetLocale::COOKIE, 'fr')->get(route('login'))->assertOk()->getContent();
        $this->assertStringContainsString('<b>Un instant</b>', $html);
    }

    /** Somebody who stops waiting for a payment must not record it twice. */
    public function test_it_warns_that_a_save_may_already_have_been_kept(): void
    {
        $page = $this->actingAs($this->admin())->get(route('admin.students.index'))->assertOk();
        foreach (['Stop waiting', 'It may already have been saved: check before you send it again.', 'You stopped waiting. What you sent may already have been saved: check before you send it again.'] as $words) {
            $page->assertSee($words, false);
        }
        $page->assertSee('id="going-note"', false);
    }

    /** The database may be out of reach there, and the badge is read from it. */
    public function test_an_error_page_has_it_without_the_badge(): void
    {
        $html = $this->get('/no-such-page-here')->assertNotFound()->getContent();
        $this->assertComesFirst($html);
        $this->assertStringNotContainsString('app-icon-192.png" alt="" width="34"', $html);
    }

    public function test_a_downloaded_list_says_it_has_come_and_a_page_does_not(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->get(route('admin.bulk-upload.template'))->assertOk()->assertPlainCookie(TellsFileIsReady::COOKIE, '1');
        $this->actingAs($admin)->get(route('admin.students.index'))->assertOk()->assertCookieMissing(TellsFileIsReady::COOKIE);
    }

    #[DataProvider('answers')]
    public function test_only_a_file_somebody_opened_says_so(array $headers, ?string $askedAs, bool $says): void
    {
        $request = Request::create('/x');
        if ($askedAs) {
            $request->headers->set('Sec-Fetch-Dest', $askedAs);
        }
        $response = (new TellsFileIsReady)->handle($request, fn () => new Response('x', 200, $headers));

        $this->assertCount($says ? 1 : 0, $response->headers->getCookies());
        if ($says) {
            $this->assertFalse($response->headers->getCookies()[0]->isHttpOnly(), 'the page has to see it');
        }
    }

    public static function answers(): array
    {
        $sheet = ['Content-Type' => 'text/csv', 'Content-Disposition' => 'attachment; filename=a.csv'];
        $pdf = ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename=a.pdf'];

        return [
            'a download' => [$sheet, 'document', true],
            'a download over plain http' => [$sheet, null, true],
            'a PDF that opens in a tab' => [$pdf, 'iframe', true],
            'a file fetched by a script' => [$sheet, 'empty', false],
            'a picture on the page' => [['Content-Type' => 'image/png'], 'image', false],
            'a page' => [['Content-Type' => 'text/html'], 'document', false],
        ];
    }
}
