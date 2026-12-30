<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\SchoolSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The staff portal and the parent portal, each installable as an app of its
 * own, as on paxhitestbed.
 */
class PortalAppTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $branch = Branch::firstOrCreate(['code' => 'MAIN'], ['name' => 'Main', 'is_active' => true]);
        SchoolSetting::create(['branch_id' => $branch->id, 'school_name' => 'Saint Joseph College', 'school_short_name' => 'SJC', 'school_code' => 'SJC', 'phone' => '677 00 00 00', 'pass_mark' => 10, 'max_mark' => 20]);
    }

    public function test_the_parent_app_is_the_parent_portal_and_nothing_else(): void
    {
        $scope = rtrim(url('parent'), '/');

        $this->get(route('parent.app.manifest'))->assertOk()
            ->assertHeader('Content-Type', 'application/manifest+json')
            ->assertJsonPath('name', 'Saint Joseph College Parents')
            ->assertJsonPath('short_name', 'SJC Parents')
            ->assertJsonPath('scope', $scope)
            ->assertJsonPath('start_url', route('parent.login'))
            ->assertJsonPath('display', 'standalone')
            ->assertJsonPath('icons.1.src', route('app.icon', 512));

        // A start address outside its scope and the browser silently refuses to install.
        $this->assertStringStartsWith($scope, route('parent.login'));
        $this->assertStringStartsWith($scope, route('parent.dashboard'));
    }

    public function test_the_staff_app_keeps_its_id_and_is_told_apart(): void
    {
        $this->get(route('app.manifest'))->assertOk()
            ->assertJsonPath('name', 'Saint Joseph College Staff')
            ->assertJsonPath('short_name', 'SJC Staff')
            ->assertJsonPath('id', route('admin.dashboard', [], false))
            ->assertJsonPath('scope', url('/').'/');
    }

    public function test_the_workers_keep_no_page_and_are_never_cached(): void
    {
        $staff = $this->get(route('app.sw'))->assertOk()
            ->assertHeader('Content-Type', 'application/javascript; charset=utf-8')
            ->assertHeader('Cache-Control', 'must-revalidate, no-cache, no-store, private');
        $this->assertStringContainsString(json_encode(route('app.offline')), $staff->getContent()); // escaped as @json writes it
        $this->assertStringContainsString("request.mode === 'navigate'", $staff->getContent());
        $this->assertStringContainsString('\\/storage\\/', $staff->getContent()); // never kept
        $this->assertStringNotContainsString('{{', $staff->getContent());

        $parent = $this->get(route('parent.app.sw'))->assertOk()
            ->assertHeader('Service-Worker-Allowed', parse_url(url('parent'), PHP_URL_PATH));
        $this->assertStringContainsString('edutrust-parent-', $parent->getContent());
        $this->assertStringContainsString(json_encode(route('parent.app.offline')), $parent->getContent());
    }

    public function test_switched_off_every_phone_is_sent_a_worker_that_removes_itself(): void
    {
        config(['pwa.enabled' => false]);

        $body = $this->get(route('parent.app.sw'))->assertOk()->getContent();
        $this->assertStringContainsString('unregister()', $body);
        $this->assertStringNotContainsString("addEventListener('fetch'", $body);

        // Nothing is offered either, but the worker is still registered, so the one that removes itself reaches the phone.
        $page = $this->get(route('parent.login'))->assertOk()->getContent();
        $this->assertStringContainsString(json_encode(route('parent.app.sw')), $page);
        $this->assertStringNotContainsString('data-app-card', $page);
    }

    public function test_the_offline_pages_name_the_school_and_nothing_personal(): void
    {
        $this->get(route('app.offline'))->assertOk()->assertSee('Saint Joseph College')->assertSee('No connection')->assertSee('677 00 00 00');
        $this->get(route('parent.app.offline'))->assertOk()->assertSee('Nothing is kept on this phone.');
    }

    public function test_each_sign_in_page_offers_its_own_app(): void
    {
        // A school with nobody yet is sent to set itself up first.
        User::create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);

        $this->get(route('login'))->assertOk()
            ->assertSee(route('app.manifest'), false)->assertSee(json_encode(route('app.sw')), false)
            ->assertSee('data-app-card', false)->assertDontSee(route('parent.app.manifest'), false);

        $this->get(route('parent.login'))->assertOk()
            ->assertSee(route('parent.app.manifest'), false)->assertSee(json_encode(route('parent.app.sw')), false)
            ->assertSee('Put the parent portal on your phone');
    }

    public function test_signed_in_staff_have_the_install_button(): void
    {
        $admin = User::create(['first_name' => 'Ada', 'last_name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password', 'role' => 'super_admin', 'is_active' => true]);
        $admin->branches()->attach(Branch::first()->id, ['is_default' => true]);

        $this->actingAs($admin)->get(route('admin.dashboard'))->assertOk()
            ->assertSee(route('app.manifest'), false)
            ->assertSee('data-app-install-btn', false)
            ->assertSee('Install the app');
    }
}
