<?php

namespace Pterodactyl\Tests\Integration\Api\OAuth;

use Pterodactyl\Models\Task;
use Illuminate\Http\Response;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Schedule;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\EggVariable;
use Pterodactyl\Models\ServerVariable;
use Pterodactyl\Services\Acl\Api\OAuthScopeAcl;

/**
 * Startup variables, the console commands a server's schedules run and the values its
 * activity log records can hold passwords, such as Rust's RCON_PASS. A read-only OAuth
 * token is refused the startup route outright and sees those values as "[hidden]" in
 * the responses that are otherwise reads. A token holding client:write, an API key and
 * a session see them as before.
 */
class ServerSecretsTest extends OAuthIntegrationTestCase
{
    private const SECRET = 'rcon-s3cret-value';

    public function testReadScopeCannotReachTheStartupRoute(): void
    {
        [$user, $server] = $this->generateTestAccount();
        $this->actingAsOAuthUser($user, [OAuthScopeAcl::CLIENT_READ]);

        $this->getJson("/api/client/servers/$server->uuid/startup")
            ->assertStatus(Response::HTTP_FORBIDDEN)
            ->assertJsonPath('errors.0.detail', 'This OAuth access token was not granted the "client:write" scope required to make this request.');
    }

    public function testWriteScopeCanReadTheStartupRoute(): void
    {
        [$user, $server] = $this->generateTestAccount();
        $this->withSecretVariable($server);
        $this->actingAsOAuthUser($user, [OAuthScopeAcl::CLIENT_WRITE]);

        $response = $this->getJson("/api/client/servers/$server->uuid/startup")->assertOk();

        $this->assertStringContainsString(self::SECRET, $response->getContent());
    }

    /**
     * The server listing and a single server embed the variables and the startup command
     * with values substituted, so a read-only token gets neither the variables nor their
     * values in the command.
     */
    public function testReadScopeIsWithheldVariableValuesInServerResponses(): void
    {
        [$user, $server] = $this->generateTestAccount();
        $this->withSecretVariable($server);
        $this->actingAsOAuthUser($user, [OAuthScopeAcl::CLIENT_READ]);

        $view = $this->getJson("/api/client/servers/$server->uuid")->assertOk();
        $this->assertStringNotContainsString(self::SECRET, $view->getContent());
        $this->assertStringContainsString('[hidden]', $view->json('attributes.invocation'));
        $this->assertEmpty($view->json('attributes.relationships.variables.data'));

        $list = $this->getJson('/api/client')->assertOk();
        $this->assertStringNotContainsString(self::SECRET, $list->getContent());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unscopedOrWriteDataProvider')]
    public function testVariableValuesStayVisibleToWriteTokensAndApiKeys(string $as): void
    {
        [$user, $server] = $this->generateTestAccount();
        $this->withSecretVariable($server);

        $as === 'api key'
            ? $this->actingAsApiKeyUser($user)
            : $this->actingAsOAuthUser($user, [OAuthScopeAcl::CLIENT_READ, OAuthScopeAcl::CLIENT_WRITE]);

        $view = $this->getJson("/api/client/servers/$server->uuid")->assertOk();

        $this->assertStringContainsString(self::SECRET, $view->json('attributes.invocation'));
        $this->assertNotEmpty($view->json('attributes.relationships.variables.data'));
    }

    public static function unscopedOrWriteDataProvider(): array
    {
        return [['api key'], ['write token']];
    }

    /**
     * A command task's payload is a console command; a power or backup task's is not a
     * secret and stays visible.
     */
    public function testReadScopeIsWithheldScheduleCommandPayloads(): void
    {
        [$user, $server] = $this->generateTestAccount();
        $schedule = Schedule::factory()->create(['server_id' => $server->id]);
        Task::factory()->create(['schedule_id' => $schedule->id, 'sequence_id' => 1, 'action' => Task::ACTION_COMMAND, 'payload' => 'rcon.password ' . self::SECRET]);
        Task::factory()->create(['schedule_id' => $schedule->id, 'sequence_id' => 2, 'action' => Task::ACTION_POWER, 'payload' => 'restart']);

        $this->actingAsOAuthUser($user, [OAuthScopeAcl::CLIENT_READ]);

        $response = $this->getJson("/api/client/servers/$server->uuid/schedules/$schedule->id?include=tasks")->assertOk();
        $tasks = collect($response->json('attributes.relationships.tasks.data'))->pluck('attributes.payload', 'attributes.action');

        $this->assertSame('[hidden]', $tasks['command']);
        $this->assertSame('restart', $tasks['power']);
        $this->assertStringNotContainsString(self::SECRET, $response->getContent());
    }

    public function testWriteScopeSeesScheduleCommandPayloads(): void
    {
        [$user, $server] = $this->generateTestAccount();
        $schedule = Schedule::factory()->create(['server_id' => $server->id]);
        Task::factory()->create(['schedule_id' => $schedule->id, 'action' => Task::ACTION_COMMAND, 'payload' => 'say ' . self::SECRET]);

        $this->actingAsOAuthUser($user, [OAuthScopeAcl::CLIENT_READ, OAuthScopeAcl::CLIENT_WRITE]);

        $response = $this->getJson("/api/client/servers/$server->uuid/schedules/$schedule->id?include=tasks")->assertOk();

        $this->assertSame('say ' . self::SECRET, $response->json('attributes.relationships.tasks.data.0.attributes.payload'));
    }

    /**
     * The activity entry stays, with what happened and to which variable; only the values
     * it recorded are hidden from a read-only token.
     */
    public function testReadScopeIsWithheldSecretActivityProperties(): void
    {
        [$user, $server] = $this->generateTestAccount();

        Activity::event('server:startup.edit')->actor($user)->subject($server)
            ->property(['variable' => 'RCON_PASS', 'old' => self::SECRET, 'new' => self::SECRET . '2'])->log();
        Activity::event('server:console.command')->actor($user)->subject($server)
            ->property('command', 'rcon.password ' . self::SECRET)->log();

        $this->actingAsOAuthUser($user, [OAuthScopeAcl::CLIENT_READ]);

        $response = $this->getJson("/api/client/servers/$server->uuid/activity")->assertOk();
        $this->assertStringNotContainsString(self::SECRET, $response->getContent());

        $entries = collect($response->json('data'))->keyBy('attributes.event');
        $this->assertSame('RCON_PASS', $entries['server:startup.edit']['attributes']['properties']['variable']);
        $this->assertSame('[hidden]', $entries['server:startup.edit']['attributes']['properties']['old']);
        $this->assertSame('[hidden]', $entries['server:startup.edit']['attributes']['properties']['new']);
        $this->assertSame('[hidden]', $entries['server:console.command']['attributes']['properties']['command']);
    }

    public function testWriteScopeSeesSecretActivityProperties(): void
    {
        [$user, $server] = $this->generateTestAccount();

        Activity::event('server:console.command')->actor($user)->subject($server)
            ->property('command', 'say ' . self::SECRET)->log();

        $this->actingAsOAuthUser($user, [OAuthScopeAcl::CLIENT_READ, OAuthScopeAcl::CLIENT_WRITE]);

        $response = $this->getJson("/api/client/servers/$server->uuid/activity")->assertOk();

        $this->assertSame('say ' . self::SECRET, $response->json('data.0.attributes.properties.command'));
    }

    /**
     * The remaining recorded values: a task's payload and the URL a file was pulled from,
     * here on the account's own activity rather than a server's.
     */
    public function testReadScopeIsWithheldTaskPayloadsAndPullUrlsInAccountActivity(): void
    {
        [$user, $server] = $this->generateTestAccount();

        Activity::event('server:task.create')->actor($user)->subject($server)->subject($user)
            ->property(['name' => 'nightly', 'action' => 'command', 'payload' => 'rcon.password ' . self::SECRET])->log();
        Activity::event('server:file.pull')->actor($user)->subject($server)->subject($user)
            ->property(['directory' => '/', 'url' => 'https://example.com/a.jar?token=' . self::SECRET])->log();

        $this->actingAsOAuthUser($user, [OAuthScopeAcl::CLIENT_READ]);

        $response = $this->getJson('/api/client/account/activity')->assertOk();
        $this->assertStringNotContainsString(self::SECRET, $response->getContent());

        $entries = collect($response->json('data'))->keyBy('attributes.event');
        $this->assertSame('[hidden]', $entries['server:task.create']['attributes']['properties']['payload']);
        $this->assertSame('nightly', $entries['server:task.create']['attributes']['properties']['name']);
        $this->assertSame('[hidden]', $entries['server:file.pull']['attributes']['properties']['url']);
    }

    /**
     * The browser authenticates with a session, which is not scoped and is never
     * withheld anything.
     */
    public function testASessionSeesEverything(): void
    {
        [$user, $server] = $this->generateTestAccount();
        $this->withSecretVariable($server);

        Activity::event('server:console.command')->actor($user)->subject($server)
            ->property('command', 'say ' . self::SECRET)->log();

        $this->actingAs($user);

        $this->assertStringContainsString(self::SECRET, $this->getJson("/api/client/servers/$server->uuid")->assertOk()->json('attributes.invocation'));
        $this->assertStringContainsString(self::SECRET, $this->getJson("/api/client/servers/$server->uuid/startup")->assertOk()->getContent());
        $this->assertSame('say ' . self::SECRET, $this->getJson("/api/client/servers/$server->uuid/activity")->assertOk()->json('data.0.attributes.properties.command'));
    }

    /**
     * Gives the server's startup command a user-viewable variable holding the secret.
     */
    private function withSecretVariable(Server $server): void
    {
        /** @var EggVariable $variable */
        $variable = $server->egg->variables()->where('user_viewable', true)->firstOrFail();

        ServerVariable::query()->updateOrCreate(
            ['server_id' => $server->id, 'variable_id' => $variable->id],
            ['variable_value' => self::SECRET]
        );

        $server->forceFill(['startup' => 'java -jar {{' . $variable->env_variable . '}}'])->save();
    }
}
