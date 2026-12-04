<?php

namespace Pterodactyl\Tests\Integration\Api\OAuth;

use Pterodactyl\Models\User;
use Pterodactyl\Models\ApiKey;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\EggVariable;
use Pterodactyl\Models\ServerVariable;
use Pterodactyl\Services\Acl\Api\AdminAcl;
use Pterodactyl\Services\Acl\Api\OAuthScopeAcl;

/**
 * A server read through the application API carries its startup command, the full
 * container environment and, as an include, its variables, and some of those values
 * are passwords such as Rust's RCON_PASS. A caller that may read servers but not write
 * them gets the keys with the values hidden: an OAuth token with admin:read only, or a
 * legacy application API key whose servers permission is read-only.
 */
class ApplicationServerSecretsTest extends OAuthIntegrationTestCase
{
    private const SECRET = 'rcon-s3cret-value';

    public function testAdminReadScopeIsWithheldTheStartupAndEnvironmentValues(): void
    {
        $server = $this->serverWithSecret();
        $this->actingAsOAuthUser($this->createAdministrator(), [OAuthScopeAcl::ADMIN_READ]);

        $view = $this->getJson("/api/application/servers/$server->id")->assertOk();
        $this->assertStringNotContainsString(self::SECRET, $view->getContent());
        $this->assertSame('[hidden]', $view->json('attributes.container.startup_command'));
        $this->assertSame('[hidden]', $view->json('attributes.container.environment.' . $this->variable($server)->env_variable));

        foreach (['/api/application/servers', "/api/application/servers/external/{$server->external_id}"] as $path) {
            $this->assertStringNotContainsString(self::SECRET, $this->getJson($path)->assertOk()->getContent(), $path);
        }
    }

    /**
     * A server nested under another resource goes through the same transformer.
     */
    public function testAdminReadScopeIsWithheldTheValuesOfNestedServers(): void
    {
        $server = $this->serverWithSecret();
        $this->actingAsOAuthUser($this->createAdministrator(), [OAuthScopeAcl::ADMIN_READ]);

        $response = $this->getJson("/api/application/users/$server->owner_id?include=servers")->assertOk();

        $this->assertStringNotContainsString(self::SECRET, $response->getContent());
    }

    public function testAdminWriteScopeSeesTheValues(): void
    {
        $server = $this->serverWithSecret();
        $this->actingAsOAuthUser($this->createAdministrator(), [OAuthScopeAcl::ADMIN_READ, OAuthScopeAcl::ADMIN_WRITE]);

        $view = $this->getJson("/api/application/servers/$server->id")->assertOk();

        $this->assertSame(self::SECRET, $view->json('attributes.container.environment.' . $this->variable($server)->env_variable));
        $this->assertSame($server->startup, $view->json('attributes.container.startup_command'));
    }

    public function testReadOnlyApplicationKeyIsWithheldTheValuesAndTheVariablesInclude(): void
    {
        $server = $this->serverWithSecret();
        $this->actingAsApplicationKey(AdminAcl::READ);

        $view = $this->getJson("/api/application/servers/$server->id?include=variables")->assertOk();

        $this->assertStringNotContainsString(self::SECRET, $view->getContent());
        $this->assertSame('[hidden]', $view->json('attributes.container.startup_command'));
        $this->assertEmpty($view->json('attributes.relationships.variables.data'));
    }

    public function testReadWriteApplicationKeySeesTheValuesAndTheVariablesInclude(): void
    {
        $server = $this->serverWithSecret();
        $this->actingAsApplicationKey(AdminAcl::READ | AdminAcl::WRITE);

        $view = $this->getJson("/api/application/servers/$server->id?include=variables")->assertOk();

        $this->assertSame(self::SECRET, $view->json('attributes.container.environment.' . $this->variable($server)->env_variable));
        $this->assertStringContainsString(self::SECRET, json_encode($view->json('attributes.relationships.variables')));
    }

    /**
     * An administrator's account API key is unscoped on the application API, the same as
     * everywhere else.
     */
    public function testAdministratorAccountKeySeesTheValues(): void
    {
        $server = $this->serverWithSecret();
        $this->actingAsApiKeyUser($this->createAdministrator());

        $view = $this->getJson("/api/application/servers/$server->id")->assertOk();

        $this->assertSame(self::SECRET, $view->json('attributes.container.environment.' . $this->variable($server)->env_variable));
    }

    private function actingAsApplicationKey(int $servers): void
    {
        $key = ApiKey::factory()->create([
            'user_id' => $this->createAdministrator()->id,
            'key_type' => ApiKey::TYPE_APPLICATION,
            'identifier' => ApiKey::generateTokenIdentifier(ApiKey::TYPE_APPLICATION),
            'r_servers' => $servers,
            'r_users' => AdminAcl::READ,
        ]);

        $this->withHeader('Authorization', 'Bearer ' . $key->identifier . decrypt($key->token));
    }

    private function serverWithSecret(): Server
    {
        [, $server] = $this->generateTestAccount();
        $server->forceFill(['external_id' => 'ext-' . $server->id])->save();

        ServerVariable::query()->updateOrCreate(
            ['server_id' => $server->id, 'variable_id' => $this->variable($server)->id],
            ['variable_value' => self::SECRET]
        );

        return $server->refresh();
    }

    private function variable(Server $server): EggVariable
    {
        /** @var EggVariable $variable */
        $variable = $server->egg->variables()->orderBy('id')->firstOrFail();

        return $variable;
    }

    private function createAdministrator(): User
    {
        /** @var User $user */
        $user = User::factory()->create(['root_admin' => true]);

        return $user;
    }
}
