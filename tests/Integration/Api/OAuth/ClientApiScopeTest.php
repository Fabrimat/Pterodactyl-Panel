<?php

namespace Pterodactyl\Tests\Integration\Api\OAuth;

use Mockery\MockInterface;
use Carbon\CarbonImmutable;
use Pterodactyl\Models\User;
use Illuminate\Http\Response;
use Pterodactyl\Models\Backup;
use Pterodactyl\Models\Permission;
use Pterodactyl\Services\Acl\Api\OAuthScopeAcl;
use Pterodactyl\Repositories\Wings\DaemonServerRepository;

class ClientApiScopeTest extends OAuthIntegrationTestCase
{
    /**
     * The client API is the widest surface an OAuth token can reach, so this asserts
     * that a request authenticated by the Passport guard survives every middleware in
     * the "api" and "client-api" groups. It also proves that the User model does not
     * need Passport's HasApiTokens trait, which would collide with the Sanctum trait
     * the model already uses.
     */
    public function testOAuthTokenTraversesTheEntireApiMiddlewareChain(): void
    {
        [$user] = $this->generateTestAccount();

        $this->actingAsOAuthUser($user, [OAuthScopeAcl::CLIENT_READ]);

        $this->getJson('/api/client')->assertOk();
    }

    /**
     * A read scope is enough for a GET request.
     */
    public function testReadScopeCanReadServerDetails(): void
    {
        [$user, $server] = $this->generateTestAccount();

        $this->actingAsOAuthUser($user, [OAuthScopeAcl::CLIENT_READ]);

        $this->getJson("/api/client/servers/$server->uuid")
            ->assertOk()
            ->assertJsonPath('attributes.uuid', $server->uuid);
    }

    /**
     * A read scope must not be usable for anything that changes state, even though the
     * user themselves has permission to perform the action.
     */
    public function testReadScopeCannotPerformWriteRequests(): void
    {
        [$user, $server] = $this->generateTestAccount();

        $this->actingAsOAuthUser($user, [OAuthScopeAcl::CLIENT_READ]);

        $this->postJson("/api/client/servers/$server->uuid/schedules", $this->scheduleAttributes())
            ->assertStatus(Response::HTTP_FORBIDDEN);

        $this->assertDatabaseMissing('schedules', ['server_id' => $server->id]);
    }

    /**
     * A write scope is required for anything that is not a GET or HEAD request.
     */
    public function testWriteScopeCanPerformWriteRequests(): void
    {
        [$user, $server] = $this->generateTestAccount();

        $this->actingAsOAuthUser($user, [OAuthScopeAcl::CLIENT_WRITE]);

        $this->postJson("/api/client/servers/$server->uuid/schedules", $this->scheduleAttributes())
            ->assertOk();

        $this->assertDatabaseHas('schedules', ['server_id' => $server->id, 'name' => 'Test Schedule']);
    }

    /**
     * A write scope does not imply a read scope, the two are granted independently.
     */
    public function testWriteScopeCannotPerformReadRequests(): void
    {
        [$user, $server] = $this->generateTestAccount();

        $this->actingAsOAuthUser($user, [OAuthScopeAcl::CLIENT_WRITE]);

        $this->getJson("/api/client/servers/$server->uuid")->assertStatus(Response::HTTP_FORBIDDEN);
    }

    /**
     * files/upload and websocket are GET routes that hand out write capability rather
     * than merely describing state: the first returns a signed Wings URL that accepts
     * arbitrary file writes, the second a node JWT carrying the user's full permission
     * set for the server. A client:read token must not reach either despite the verb.
     * The permission each route needs is granted directly so a 403 here can only mean
     * the scope check fired, never a missing server permission.
     *
     * The two routes are asserted in separate tests, and they have to stay that way.
     * Handler::render() rolls every open transaction back to level 0 so that session
     * data persists, which under DatabaseTransactions discards the account the test
     * just created. A second request in the same test would be made against a server
     * that no longer exists, and the route binding would answer 404 before the scope
     * check it is meant to be exercising ever ran.
     */
    public function testReadScopeCannotReachTheFileUploadRoute(): void
    {
        [$user, $server] = $this->generateTestAccount([Permission::ACTION_FILE_CREATE]);

        $this->actingAsOAuthUser($user, [OAuthScopeAcl::CLIENT_READ]);

        $this->getJson("/api/client/servers/$server->uuid/files/upload")->assertStatus(Response::HTTP_FORBIDDEN);
    }

    /**
     * The websocket half of the same rule, in its own test for the reason given above.
     */
    public function testReadScopeCannotReachTheWebsocketRoute(): void
    {
        [$user, $server] = $this->generateTestAccount([Permission::ACTION_WEBSOCKET_CONNECT]);

        $this->actingAsOAuthUser($user, [OAuthScopeAcl::CLIENT_READ]);

        $this->getJson("/api/client/servers/$server->uuid/websocket")->assertStatus(Response::HTTP_FORBIDDEN);
    }

    /**
     * Reading a file's contents, signing a file or backup download link and reading the
     * console all hand over what a server holds, secrets included, so a client:read
     * token is refused them despite the verb. The account owns the server, so a 403 can
     * only come from the scope check. One route per data set, for the transaction reason
     * given above.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('contentGetRouteDataProvider')]
    public function testReadScopeCannotReachRoutesThatHandOverServerContents(string $path): void
    {
        [$user, $server] = $this->generateTestAccount();
        $backup = Backup::factory()->create(['server_id' => $server->id, 'completed_at' => CarbonImmutable::now()]);

        $this->actingAsOAuthUser($user, [OAuthScopeAcl::CLIENT_READ]);

        $this->getJson("/api/client/servers/$server->uuid/" . str_replace('{backup}', $backup->uuid, $path))
            ->assertStatus(Response::HTTP_FORBIDDEN)
            ->assertJsonPath('errors.0.detail', 'This OAuth access token was not granted the "client:write" scope required to make this request.');
    }

    /**
     * Laravel registers HEAD alongside every GET route, and the middleware classifies by
     * route before verb so that HEAD cannot slip past as an unclassified method.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('contentGetRouteDataProvider')]
    public function testReadScopeCannotReachRoutesThatHandOverServerContentsWithHead(string $path): void
    {
        [$user, $server] = $this->generateTestAccount();
        $backup = Backup::factory()->create(['server_id' => $server->id, 'completed_at' => CarbonImmutable::now()]);

        $this->actingAsOAuthUser($user, [OAuthScopeAcl::CLIENT_READ]);

        $this->call('HEAD', "/api/client/servers/$server->uuid/" . str_replace('{backup}', $backup->uuid, $path))
            ->assertStatus(Response::HTTP_FORBIDDEN);
    }

    public static function contentGetRouteDataProvider(): array
    {
        return [
            'file contents' => ['files/contents?file=/server.properties'],
            'file download' => ['files/download?file=/server.properties'],
            'backup download' => ['backups/{backup}/download'],
            'console logs' => ['logs'],
            'startup variables' => ['startup'],
        ];
    }

    public function testWriteScopeCanReadTheConsole(): void
    {
        [$user, $server] = $this->generateTestAccount();

        $this->mock(DaemonServerRepository::class, function (MockInterface $mock) {
            $mock->expects('setServer->getConsoleLogs')->andReturn(['ready']);
        });

        $this->actingAsOAuthUser($user, [OAuthScopeAcl::CLIENT_WRITE]);

        $this->getJson("/api/client/servers/$server->uuid/logs")->assertOk()->assertJsonPath('attributes.lines', ['ready']);
    }

    /**
     * A client:write token can reach both write-capable GET routes.
     */
    public function testWriteScopeCanReachWriteCapableGetRoutes(): void
    {
        [$user, $server] = $this->generateTestAccount([
            Permission::ACTION_FILE_CREATE,
            Permission::ACTION_WEBSOCKET_CONNECT,
        ]);

        $this->actingAsOAuthUser($user, [OAuthScopeAcl::CLIENT_WRITE]);

        $this->getJson("/api/client/servers/$server->uuid/files/upload")->assertOk();
        $this->getJson("/api/client/servers/$server->uuid/websocket")->assertOk();
    }

    /**
     * A token that only carries the application API scopes has no business on the
     * client API and must be refused.
     */
    public function testTokenWithoutClientScopesIsRefused(): void
    {
        [$user] = $this->generateTestAccount();

        $this->actingAsOAuthUser($user, [OAuthScopeAcl::ADMIN_READ, OAuthScopeAcl::ADMIN_WRITE]);

        $this->getJson('/api/client')->assertStatus(Response::HTTP_FORBIDDEN);
    }

    /**
     * The two factor requirement is enforced on API requests for every authentication
     * method, so an account that is locked out of the Panel is locked out of its OAuth
     * tokens as well.
     */
    public function testOAuthTokenIsRefusedWhenTwoFactorEnrollmentIsPending(): void
    {
        [$user] = $this->generateTestAccount();
        $user->update(['use_totp' => false, 'require_2fa' => true]);

        $this->actingAsOAuthUser($user, [OAuthScopeAcl::CLIENT_READ]);

        $this->getJson('/api/client')->assertStatus(Response::HTTP_BAD_REQUEST);
    }

    /**
     * A client API key is not scoped and must keep working exactly as it did before
     * the OAuth guard was added to the API middleware group.
     */
    public function testClientApiKeyIsUnaffectedByScopeEnforcement(): void
    {
        [$user, $server] = $this->generateTestAccount();

        $this->actingAsApiKeyUser($user);

        $this->getJson('/api/client')->assertOk();
        $this->getJson("/api/client/servers/$server->uuid")->assertOk();
        $this->postJson("/api/client/servers/$server->uuid/schedules", $this->scheduleAttributes())->assertOk();
    }

    /**
     * A session authenticated request carries a transient token and must also be left
     * alone by the scope enforcement.
     */
    public function testSessionRequestIsUnaffectedByScopeEnforcement(): void
    {
        [$user, $server] = $this->generateTestAccount();

        $this->actingAs($user);

        $this->getJson('/api/client')->assertOk();
        $this->postJson("/api/client/servers/$server->uuid/schedules", $this->scheduleAttributes())->assertOk();
    }

    /**
     * A session authenticated request does not always arrive with a transient token
     * attached. Once an earlier request has switched the default guard, actingAs() sets
     * the user on that guard directly and the next request carries no access token at
     * all. Those requests were still authenticated by the rest of the chain and must
     * reach the permission checks untouched rather than being refused for having no
     * scopes.
     */
    public function testSessionRequestWithoutAnAccessTokenIsUnaffected(): void
    {
        [$first, $server] = $this->generateTestAccount();

        /** @var User $second */
        $second = User::factory()->create();

        $this->actingAs($first)->getJson('/api/client')->assertOk();
        $this->actingAs($second)->getJson('/api/client')->assertOk();

        $this->actingAs($first)
            ->postJson("/api/client/servers/$server->uuid/schedules", $this->scheduleAttributes())
            ->assertOk();
    }

    /**
     * Returns a valid payload for creating a schedule, used as a state changing request
     * that does not need to reach out to a daemon.
     */
    private function scheduleAttributes(): array
    {
        return [
            'name' => 'Test Schedule',
            'is_active' => false,
            'minute' => '0',
            'hour' => '*/2',
            'day_of_week' => '2',
            'month' => '1',
            'day_of_month' => '*',
        ];
    }
}
