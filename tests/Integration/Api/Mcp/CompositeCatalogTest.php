<?php

namespace Pterodactyl\Tests\Integration\Api\Mcp;

use Illuminate\Http\Request;
use Pterodactyl\Services\Mcp\EndpointRegistry;
use Pterodactyl\Services\Acl\Api\OAuthScopeAcl;
use Pterodactyl\Services\Mcp\InternalApiDispatcher;

/**
 * A composite row reaches several routes, so the gates ToolCatalog applies have to hold
 * for every one of them: one write step makes the whole tool a write, one credential
 * route keeps it from an OAuth token entirely, and a step the row does not declare can
 * never be run. These use a table of their own so that the rules are pinned down
 * independently of whichever composite tools the real table happens to hold.
 */
class CompositeCatalogTest extends McpIntegrationTestCase
{
    private string $table;

    public function setUp(): void
    {
        parent::setUp();

        $step = fn (string $method, string $path) => ['method' => $method, 'path' => $path];

        $this->table = tempnam(sys_get_temp_dir(), 'mcp-table');
        file_put_contents($this->table, '<?php return ' . var_export([
            ['name' => 'composite_reads', 'api' => 'client', 'composite' => 'files_fetch', 'steps' => [
                'list' => $step('GET', '/servers/{serverId}/files/list'),
                'download' => $step('GET', '/servers/{serverId}/files/download'),
            ]],
            ['name' => 'composite_with_post', 'api' => 'client', 'composite' => 'files_archive', 'steps' => [
                'list' => $step('GET', '/servers/{serverId}/files/list'),
                'compress' => $step('POST', '/servers/{serverId}/files/compress'),
            ]],
            ['name' => 'composite_with_write_get', 'api' => 'client', 'composite' => 'files_fetch', 'steps' => [
                'list' => $step('GET', '/servers/{serverId}/files/list'),
                'upload' => $step('GET', '/servers/{serverId}/files/upload'),
            ]],
            ['name' => 'composite_with_credentials', 'api' => 'client', 'composite' => 'files_fetch', 'steps' => [
                'account' => $step('GET', '/account'),
                'keys' => $step('GET', '/account/api-keys'),
            ]],
            ['name' => 'composite_without_steps', 'api' => 'client', 'composite' => 'files_fetch', 'steps' => []],
        ], true) . ';');

        $this->app->instance(EndpointRegistry::class, new EndpointRegistry($this->table));
    }

    public function tearDown(): void
    {
        @unlink($this->table);

        parent::tearDown();
    }

    public function testACompositeIsAReadOnlyWhenEveryStepIs(): void
    {
        [$user] = $this->generateTestAccount();
        $this->actingAsOAuthUser($user, [OAuthScopeAcl::CLIENT_READ]);

        $this->assertEqualsCanonicalizing(['composite_reads'], $this->toolNames());

        $this->actingAsOAuthUser($user, [OAuthScopeAcl::CLIENT_READ, OAuthScopeAcl::CLIENT_WRITE]);

        $tools = collect($this->listTools())->keyBy('name');
        $this->assertSame(['readOnlyHint' => true], $tools['composite_reads']['annotations']);
        foreach (['composite_with_post', 'composite_with_write_get'] as $name) {
            $this->assertSame(['readOnlyHint' => false, 'destructiveHint' => true], $tools[$name]['annotations'], $name);
        }
    }

    public function testACompositeReachingACredentialRouteIsNeverOfferedToAnOAuthToken(): void
    {
        [$user] = $this->generateTestAccount();
        $this->actingAsOAuthUser($user, [OAuthScopeAcl::CLIENT_READ, OAuthScopeAcl::CLIENT_WRITE]);

        $this->assertNotContains('composite_with_credentials', $this->toolNames());

        $response = $this->callTool('composite_with_credentials')->assertOk();
        $response->assertJsonPath('error.code', -32602);
    }

    public function testACompositeWithNoStepsIsNeverOffered(): void
    {
        [$user] = $this->generateTestAccount();
        $this->actingAsApiKeyUser($user);

        $names = $this->toolNames();
        $this->assertContains('composite_with_credentials', $names, 'An API key is unscoped and may use credential routes.');
        $this->assertNotContains('composite_without_steps', $names);
    }

    public function testAStepTheRowDoesNotDeclareCanNeverBeRun(): void
    {
        $row = $this->app->make(EndpointRegistry::class)->get('composite_reads');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('has no step named "contents"');

        $this->app->make(InternalApiDispatcher::class)->step($row, 'contents', ['serverId' => 'abc12345', 'file' => '/a'], Request::create('/mcp', 'POST'));
    }
}
