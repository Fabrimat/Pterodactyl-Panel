<?php

namespace Pterodactyl\Tests\Integration\Api\Client\Server;

use Mockery\MockInterface;
use Pterodactyl\Models\Permission;
use Pterodactyl\Repositories\Wings\DaemonServerRepository;
use Pterodactyl\Tests\Integration\Api\Client\ClientApiIntegrationTestCase;

class ConsoleLogControllerTest extends ClientApiIntegrationTestCase
{
    /**
     * Reading the console is gated on websocket.connect, the permission the browser needs
     * to open the console at all. A subuser holding only the permission to send commands
     * is refused, and so is an unauthenticated request.
     */
    public function testEndpointRequiresAuthorization(): void
    {
        [$user, $server] = $this->generateTestAccount([Permission::ACTION_CONTROL_CONSOLE]);

        $this->getJson($this->link($server, '/logs'))->assertUnauthorized();

        $this->actingAs($user)->getJson($this->link($server, '/logs'))->assertForbidden();
    }

    public function testLinesDefaultToOneHundredAndAreReturnedVerbatim(): void
    {
        [$user, $server] = $this->generateTestAccount([Permission::ACTION_WEBSOCKET_CONNECT]);

        $this->mock(DaemonServerRepository::class, function (MockInterface $mock) {
            $mock->expects('setServer->getConsoleLogs')->with(100)->andReturn(["\e[33mstarting\e[0m", 'Done (1.2s)!']);
        });

        $this->actingAs($user)
            ->getJson($this->link($server, '/logs'))
            ->assertOk()
            ->assertJsonPath('object', 'console_log')
            ->assertJsonPath('attributes.lines', ["\e[33mstarting\e[0m", 'Done (1.2s)!']);
    }

    public function testTheRequestedNumberOfLinesIsPassedToTheDaemon(): void
    {
        [$user, $server] = $this->generateTestAccount();

        $this->mock(DaemonServerRepository::class, function (MockInterface $mock) {
            $mock->expects('setServer->getConsoleLogs')->with(25)->andReturn([]);
        });

        $this->actingAs($user)
            ->getJson($this->link($server, '/logs') . '?lines=25')
            ->assertOk()
            ->assertJsonPath('attributes.lines', []);
    }

    /**
     * Wings clamps the count to 100 on its own side; validating against the same ceiling
     * tells a caller up front instead of silently returning fewer lines than asked for.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidLinesDataProvider')]
    public function testLinesOutsideTheDaemonsRangeAreRejected(string $lines): void
    {
        [$user, $server] = $this->generateTestAccount();

        $this->mock(DaemonServerRepository::class)->shouldNotReceive('setServer');

        $this->actingAs($user)
            ->getJson($this->link($server, '/logs') . '?lines=' . $lines)
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.meta.source_field', 'lines');
    }

    public static function invalidLinesDataProvider(): array
    {
        return [['0'], ['101'], ['ten']];
    }
}
