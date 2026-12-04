<?php

namespace Pterodactyl\Http\Controllers\Api\Client\Servers;

use Pterodactyl\Models\Server;
use Pterodactyl\Repositories\Wings\DaemonServerRepository;
use Pterodactyl\Http\Controllers\Api\Client\ClientApiController;
use Pterodactyl\Http\Requests\Api\Client\Servers\GetConsoleLogsRequest;

class ConsoleLogController extends ClientApiController
{
    public function __construct(private DaemonServerRepository $repository)
    {
        parent::__construct();
    }

    /**
     * Returns the most recent lines of a server's console output, as Wings keeps them in
     * the container's log. This is the same backlog the websocket replays to a browser
     * when the console is opened, made available to callers that cannot hold a websocket
     * open, such as a script or an MCP client reading the result of a command it sent.
     *
     * Lines are returned exactly as the daemon recorded them, ANSI colour codes included.
     *
     * @throws \Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException
     */
    public function __invoke(GetConsoleLogsRequest $request, Server $server): array
    {
        $lines = $this->repository->setServer($server)->getConsoleLogs(
            (int) $request->input('lines', GetConsoleLogsRequest::MAX_LINES)
        );

        return [
            'object' => 'console_log',
            'attributes' => [
                'lines' => $lines,
            ],
        ];
    }
}
