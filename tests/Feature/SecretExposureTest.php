<?php

namespace Tests\Feature;

use App\Services\ConfigurationHealthService;
use App\Support\SecretExposure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * EduTrust's own files (.env, .git, the logs, pupils' documents) must never be
 * served (paxhitestbed round 4, U1). Installed in a web folder and reached as
 * http://server/edutrust/public, the same server used to hand out
 * http://server/edutrust/.env. The project now carries a root .htaccess that
 * sends everything to public/, and the installer and Configuration Health ask
 * the server for those files the way anyone could, and say so if it answers.
 */
class SecretExposureTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_project_folder_carries_a_htaccess_that_serves_only_public(): void
    {
        $path = base_path('.htaccess');
        $this->assertFileExists($path, 'the root .htaccess ships with the project');
        $rules = file_get_contents($path);

        $this->assertStringContainsString('RewriteRule ^(.*)$ public/$1 [L]', $rules, 'everything outside public/ goes to the application');
        $this->assertStringContainsString('Options -Indexes', $rules, 'no folder listing');
        $this->assertMatchesRegularExpression('/<IfModule !mod_rewrite\.c>\s*<IfModule mod_authz_core\.c>\s*Require all denied/', $rules, 'without mod_rewrite, nothing is served');
        $this->assertStringContainsString('env', $rules);
        $ignored = array_map('trim', file(base_path('.gitignore')));
        $this->assertNotContains('.htaccess', $ignored, 'the .htaccess is committed with the project, not ignored');
    }

    public function test_an_env_file_answering_over_the_network_is_found(): void
    {
        Http::fake([
            'school.test/edutrust/.env' => Http::response("APP_NAME=EduTrust\nAPP_KEY=base64:abc\nDB_PASSWORD=secret\n", 200),
            'school.test/edutrust/.git/HEAD' => Http::response("ref: refs/heads/main\n", 200),
            '*' => Http::response('<html>Not found</html>', 404),
        ]);

        $result = SecretExposure::check('http://school.test/edutrust/public');

        $this->assertTrue($result['checked']);
        $this->assertSame(['http://school.test/edutrust/.env', 'http://school.test/edutrust/.git/HEAD'], $result['exposed']);
    }

    public function test_a_page_answering_every_address_is_not_taken_for_the_file(): void
    {
        Http::fake(['*' => Http::response('<html><body>Welcome</body></html>', 200)]);

        $this->assertSame([], SecretExposure::check('http://school.test/edutrust/public')['exposed']);
    }

    public function test_an_unreachable_server_is_reported_as_not_checked(): void
    {
        Http::fake(fn () => throw new ConnectionException('refused'));

        $this->assertSame(['checked' => false, 'exposed' => []], SecretExposure::check('http://school.test/edutrust/public'));
    }

    public function test_configuration_health_raises_an_error_when_env_answers(): void
    {
        config(['edutrust.check_secret_exposure' => true]);
        Http::fake([
            '*/.env' => Http::response("APP_KEY=base64:abc\n", 200),
            '*' => Http::response('', 404),
        ]);

        $report = app(ConfigurationHealthService::class)->report();

        $error = collect($report['errors'])->first(fn ($e) => str_contains(json_encode($e), 'downloaded over the network'));
        $this->assertNotNull($error, json_encode($report['errors']));
    }
}
