<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\SchoolSetting;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * One way to print money and one letterhead, agreed with paxhitestbed
 * (2026-11-23). These tests keep new screens from drifting back.
 */
class DocumentPresentationTest extends TestCase
{
    use RefreshDatabase;

    /** Views that may print the school's name themselves: layouts, sign-in pages, footers. */
    private const NAME_ALLOWED = [
        'admin/documents/_letterhead.blade.php',
        'admin/boarding/print.blade.php',            // footer line
        'admin/daybook/analysis-pdf.blade.php',      // footer line
        'admin/documents/acceptance-letter.blade.php', // a [school] token in the letter text
        'admin/dashboard-teacher.blade.php',
        'admin/dashboard.blade.php',
        'admin/id-cards/print.blade.php',            // card layout, not a page
        'admin/staff-id-cards/print.blade.php',
        'admin/data-migration/slips.blade.php',     // cut-out slips, like the cards
        'admin/partials/level-mode-setup.blade.php',
        'admin/settings/index.blade.php',
        'auth/login.blade.php',
        'errors/layout.blade.php',
        'install/setup.blade.php',
        'layouts/admin.blade.php',
        'layouts/apply.blade.php',
        'parent/auth/claim.blade.php',
        'parent/auth/login.blade.php',
        'parent/layouts/app.blade.php',
        'verify-document.blade.php',
        'verify-receipt.blade.php',
        'verify-staff.blade.php',
    ];

    /** Directories whose figures are money. */
    private const MONEY_DIRS = [
        'admin/fees', 'admin/accounting', 'admin/daybook', 'admin/budget', 'admin/budget-sheet',
        'admin/hr/payroll', 'admin/hr/tax', 'admin/payment-account', 'admin/account', 'admin/parent-payments',
        'admin/pta', 'parent/payments', 'parent/fees', 'parent/pta', 'components/fees',
    ];

    public function test_format_amount_follows_the_agreed_contract(): void
    {
        $nb = "\u{00A0}";
        $this->assertSame('1'.$nb.'234'.$nb.'568', format_amount(1234567.5));
        $this->assertSame('-1'.$nb.'500', format_amount(-1500));
        $this->assertSame('(1'.$nb.'500)', format_amount(-1500, true));
        $this->assertSame('0', format_amount(-0.4));
        $this->assertSame('—', format_amount(null));
        $this->assertSame('2'.$nb.'500', format_amount('2500.00'));
        $this->assertSame('2'.$nb.'500'.$nb.'FCFA', format_currency(2500));
    }

    public function test_no_document_types_the_school_name_itself(): void
    {
        $offenders = [];
        $root = resource_path('views');
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root)) as $file) {
            if ($file->isDir() || ! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            if (str_contains(file_get_contents($file->getPathname()), 'school_name') && ! in_array($relative, self::NAME_ALLOWED, true)) {
                $offenders[] = $relative;
            }
        }

        $this->assertSame([], $offenders, "Use @include('admin.documents._letterhead') instead of printing the school name.");
    }

    public function test_money_screens_print_amounts_with_format_amount(): void
    {
        $offenders = [];
        foreach (self::MONEY_DIRS as $dir) {
            $path = resource_path('views/'.$dir);
            if (! is_dir($path)) {
                continue;
            }
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path)) as $file) {
                if ($file->isDir() || ! str_ends_with($file->getFilename(), '.blade.php')) {
                    continue;
                }
                foreach (file($file->getPathname()) as $n => $line) {
                    // A percentage, rate or head count is not money.
                    if (str_contains($line, 'number_format(') && ! preg_match('/%|percent|rate|pupils|students|Holding|Owing/i', $line)) {
                        $offenders[] = $dir.'/'.$file->getFilename().':'.($n + 1);
                    }
                }
            }
        }

        $this->assertSame([], $offenders, 'Print money with format_amount() / format_currency().');
    }

    public function test_the_letterhead_prints_the_state_block_only_when_switched_on(): void
    {
        $branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        $school = SchoolSetting::create(['branch_id' => $branch->id, 'school_name' => 'GBHS Test', 'school_code' => 'GT', 'pass_mark' => 10, 'max_mark' => 20, 'motto' => 'Discipline']);

        $html = view('admin.documents._letterhead', ['school' => $school])->render();
        $this->assertStringContainsString('GBHS Test', $html);
        $this->assertStringNotContainsString('REPUBLIC OF CAMEROON', $html);

        $admin = User::create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
        $admin->branches()->attach($branch->id, ['is_default' => true]);
        $this->actingAs($admin)->put(route('admin.settings.group.update', 'letterhead'), [
            'letterhead_state_block' => 1,
            'letterhead_ministry_en' => 'Ministry of Secondary Education',
            'letterhead_ministry_fr' => 'Ministère des Enseignements Secondaires',
        ])->assertSessionHas('success');
        Setting::forget();
        Setting::forget($branch->id);

        $html = view('admin.documents._letterhead', ['school' => $school])->render();
        $this->assertStringContainsString('REPUBLIC OF CAMEROON', $html);
        $this->assertStringContainsString('RÉPUBLIQUE DU CAMEROUN', $html);
        $this->assertStringContainsString('Ministry of Secondary Education', $html);
        $this->assertStringContainsString('Ministère des Enseignements Secondaires', $html);
    }
}
