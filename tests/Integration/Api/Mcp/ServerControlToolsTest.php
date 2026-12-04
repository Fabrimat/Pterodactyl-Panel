<?php

namespace Pterodactyl\Tests\Integration\Api\Mcp;

use Mockery\MockInterface;
use Illuminate\Http\Request;
use Pterodactyl\Models\Permission;
use Pterodactyl\Models\ServerVariable;
use Pterodactyl\Services\Mcp\EndpointRegistry;
use Pterodactyl\Services\Acl\Api\OAuthScopeAcl;
use Pterodactyl\Services\Nodes\NodeFeatureService;
use Pterodactyl\Services\Mcp\InternalApiDispatcher;
use Pterodactyl\Repositories\Wings\DaemonPowerRepository;
use Pterodactyl\Repositories\Wings\DaemonServerRepository;
use Pterodactyl\Repositories\Wings\DaemonCommandRepository;
use Pterodactyl\Repositories\Wings\DaemonConfigurationRepository;

/**
 * The tools an MCP client controls a server with: power, console command and console
 * output. Each one is a single REST request, so what is asserted here is that the call
 * reaches the daemon through the same permission checks the REST API applies, and that
 * the scopes and annotations a client sees match what the tool does.
 */
class ServerControlToolsTest extends McpIntegrationTestCase
{
    public function testPowerToolSendsTheSignalToTheDaemon(): void
    {
        [$user, $server] = $this->generateTestAccount();
        $this->actingAsApiKeyUser($user);

        $this->mock(DaemonPowerRepository::class, function (MockInterface $mock) {
            $mock->expects('setServer->send')->with('restart');
        });

        $result = $this->toolResult('panel_client_servers_power', ['serverId' => $server->uuid, 'signal' => 'restart']);

        $this->assertArrayNotHasKey('isError', $result);
        $this->assertSame('OK (no content)', $result['content'][0]['text']);
    }

    /**
     * A subuser holding control.start but not control.kill is refused the kill signal by
     * the REST API, and the tool reports exactly that refusal.
     */
    public function testPowerToolIsRefusedASignalTheSubuserMayNotSend(): void
    {
        [$user, $server] = $this->generateTestAccount([Permission::ACTION_CONTROL_START]);
        $this->actingAsApiKeyUser($user);

        $this->mock(DaemonPowerRepository::class)->shouldNotReceive('setServer');

        $result = $this->toolResult('panel_client_servers_power', ['serverId' => $server->uuid, 'signal' => 'kill']);

        $this->assertTrue($result['isError']);
        $this->assertSame(403, $this->decodeContent($result)['status']);
    }

    public function testCommandToolSendsTheCommandToTheDaemon(): void
    {
        [$user, $server] = $this->generateTestAccount();
        $this->actingAsApiKeyUser($user);

        $this->mock(DaemonCommandRepository::class, function (MockInterface $mock) {
            $mock->expects('setServer->send')->with('say hello');
        });

        $result = $this->toolResult('panel_client_servers_command', ['serverId' => $server->uuid, 'command' => 'say hello']);

        $this->assertArrayNotHasKey('isError', $result);
    }

    public function testConsoleLogsToolReturnsTheDaemonsLines(): void
    {
        [$user, $server] = $this->generateTestAccount();
        $this->actingAsApiKeyUser($user);

        $this->mock(DaemonServerRepository::class, function (MockInterface $mock) {
            $mock->expects('setServer->getConsoleLogs')->with(20)->andReturn(['[Server] hello', 'There are 0 of a max of 20 players online']);
        });

        $result = $this->toolResult('panel_client_servers_console_logs', ['serverId' => $server->uuid, 'lines' => 20]);

        $this->assertArrayNotHasKey('isError', $result);
        $this->assertSame(
            ['[Server] hello', 'There are 0 of a max of 20 players online'],
            $this->decodeContent($result)['attributes']['lines']
        );
    }

    public function testConsoleLogsToolIsRefusedWithoutTheWebsocketPermission(): void
    {
        [$user, $server] = $this->generateTestAccount([Permission::ACTION_CONTROL_CONSOLE]);
        $this->actingAsApiKeyUser($user);

        $result = $this->toolResult('panel_client_servers_console_logs', ['serverId' => $server->uuid]);

        $this->assertTrue($result['isError']);
        $this->assertSame(403, $this->decodeContent($result)['status']);
    }

    public function testAWriteScopedOAuthTokenCanReadTheConsoleEndToEnd(): void
    {
        [$user, $server] = $this->generateTestAccount();
        $this->actingAsOAuthUser($user, [OAuthScopeAcl::CLIENT_WRITE]);

        $this->mock(DaemonServerRepository::class, function (MockInterface $mock) {
            $mock->expects('setServer->getConsoleLogs')->with(100)->andReturn(['ready']);
        });

        $result = $this->toolResult('panel_client_servers_console_logs', ['serverId' => $server->uuid]);

        $this->assertArrayNotHasKey('isError', $result);
        $this->assertSame(['ready'], $this->decodeContent($result)['attributes']['lines']);
    }

    /**
     * Console output routinely carries secrets, so reading it needs client:write like
     * acting on the server does, and every one of these tools is annotated destructive so
     * a client asks before running it. A read-only token keeps the power state, and
     * nothing else here.
     */
    public function testScopesAndAnnotationsOfTheServerControlTools(): void
    {
        [$user, $server] = $this->generateTestAccount();
        $this->actingAsOAuthUser($user, [OAuthScopeAcl::CLIENT_READ]);

        $names = $this->toolNames();
        $this->assertContains('panel_client_servers_resources', $names);
        foreach (['panel_client_servers_console_logs', 'panel_client_servers_power', 'panel_client_servers_command'] as $name) {
            $this->assertNotContains($name, $names);
        }

        $this->mock(DaemonServerRepository::class)->shouldNotReceive('setServer');
        $this->callTool('panel_client_servers_console_logs', ['serverId' => $server->uuid])
            ->assertOk()
            ->assertJsonPath('error.code', -32602);

        $this->actingAsOAuthUser($user, [OAuthScopeAcl::CLIENT_READ, OAuthScopeAcl::CLIENT_WRITE]);

        $tools = collect($this->listTools())->keyBy('name');
        foreach (['panel_client_servers_console_logs', 'panel_client_servers_power', 'panel_client_servers_command'] as $name) {
            $this->assertSame(['readOnlyHint' => false, 'destructiveHint' => true], $tools[$name]['annotations'], $name);
        }
    }

    /**
     * The server view tool stays a read, but a read-only token sees its startup command
     * with every variable value hidden and no variables, the same as over REST.
     */
    public function testServerViewToolWithholdsVariableValuesFromAReadOnlyToken(): void
    {
        [$user, $server] = $this->generateTestAccount();

        $variable = $server->egg->variables()->where('user_viewable', true)->firstOrFail();
        ServerVariable::query()->updateOrCreate(
            ['server_id' => $server->id, 'variable_id' => $variable->id],
            ['variable_value' => 'rcon-s3cret-value']
        );
        $server->forceFill(['startup' => 'java -jar {{' . $variable->env_variable . '}}'])->save();

        $this->actingAsOAuthUser($user, [OAuthScopeAcl::CLIENT_READ]);

        $result = $this->toolResult('panel_client_servers_view', ['serverId' => $server->uuid]);

        $this->assertArrayNotHasKey('isError', $result);
        $this->assertStringNotContainsString('rcon-s3cret-value', $result['content'][0]['text']);
        $this->assertStringContainsString('[hidden]', $this->decodeContent($result)['attributes']['invocation']);
    }

    /**
     * The application API withholds the same values from admin:read: the admin server
     * tool returns the environment keys with their values hidden.
     */
    public function testAdminServerViewToolWithholdsEnvironmentValuesFromAdminRead(): void
    {
        [$user, $server] = $this->generateTestAccount();
        $user->update(['root_admin' => true]);

        $variable = $server->egg->variables()->orderBy('id')->firstOrFail();
        ServerVariable::query()->updateOrCreate(
            ['server_id' => $server->id, 'variable_id' => $variable->id],
            ['variable_value' => 'rcon-s3cret-value']
        );

        $this->actingAsOAuthUser($user, [OAuthScopeAcl::ADMIN_READ]);

        $result = $this->toolResult('panel_admin_servers_view', ['serverId' => $server->id]);

        $this->assertArrayNotHasKey('isError', $result);
        $this->assertStringNotContainsString('rcon-s3cret-value', $result['content'][0]['text']);
        $this->assertSame('[hidden]', $this->decodeContent($result)['attributes']['container']['environment'][$variable->env_variable]);
    }

    /**
     * Every tool that returns a file's contents, a signed download link or the startup
     * variables needs the write scope: none of them is offered to a read-only token, and
     * each is annotated destructive. Listing a directory returns no contents and stays a
     * read.
     */
    public function testToolsThatHandOverFileContentsNeedTheWriteScope(): void
    {
        $contentTools = [
            'panel_client_servers_files_contents',
            'panel_client_servers_files_download',
            'panel_client_servers_files_fetch',
            'panel_client_servers_backups_download',
            'panel_client_servers_startup_view',
        ];

        [$user] = $this->generateTestAccount();
        $this->actingAsOAuthUser($user, [OAuthScopeAcl::CLIENT_READ]);

        $names = $this->toolNames();
        $this->assertContains('panel_client_servers_files_list', $names);
        $this->assertEmpty(array_intersect($contentTools, $names));

        $this->actingAsOAuthUser($user, [OAuthScopeAcl::CLIENT_READ, OAuthScopeAcl::CLIENT_WRITE]);

        $tools = collect($this->listTools())->keyBy('name');
        foreach ($contentTools as $name) {
            $this->assertSame(['readOnlyHint' => false, 'destructiveHint' => true], $tools[$name]['annotations'], $name);
        }
    }

    /**
     * The folder flag has to survive the query builder: http_build_query() turns true into
     * "1", which is one of the spellings FileController::download() reads as a folder.
     */
    public function testFileDownloadToolForwardsTheFolderFlag(): void
    {
        $row = $this->app->make(EndpointRegistry::class)->get('panel_client_servers_files_download');
        $outer = Request::create(rtrim(config('app.url'), '/') . '/mcp', 'POST');

        $built = $this->app->make(InternalApiDispatcher::class)->build($row, [
            'serverId' => 'abc12345',
            'file' => '/world',
            'directory' => true,
        ], $outer);

        $this->assertSame('1', $built->query->get('directory'));
        $this->assertTrue($built->boolean('directory'));
    }

    public function testFileDownloadToolReturnsAFolderUrlAndItsExpiry(): void
    {
        [$user, $server] = $this->generateTestAccount();
        $this->actingAsApiKeyUser($user);

        $configuration = $this->mock(DaemonConfigurationRepository::class);
        $configuration->shouldReceive('setNode')->andReturnSelf();
        $configuration->shouldReceive('getSystemInformation')->andReturn(['features' => [NodeFeatureService::FEATURE_FOLDER_DOWNLOAD]]);

        $result = $this->toolResult('panel_client_servers_files_download', ['serverId' => $server->uuid, 'file' => '/world', 'directory' => true]);

        $this->assertArrayNotHasKey('isError', $result);
        $decoded = $this->decodeContent($result);
        $this->assertStringContainsString('/download/file?token=', $decoded['attributes']['url']);
        $this->assertNotEmpty($decoded['attributes']['expires_at']);
    }
}
