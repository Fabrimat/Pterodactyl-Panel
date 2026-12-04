<?php

namespace Pterodactyl\Http\Requests\Api\Client\Servers;

use Pterodactyl\Models\Permission;
use Pterodactyl\Http\Requests\Api\Client\ClientApiRequest;

class GetConsoleLogsRequest extends ClientApiRequest
{
    /**
     * The most lines Wings will hand back from a server's console log in one request.
     * Anything larger is clamped by the daemon itself, so validating against the same
     * ceiling here tells a caller up front instead of silently returning fewer lines.
     */
    public const MAX_LINES = 100;

    /**
     * Reading the console is gated on the same permission the browser needs to open the
     * console at all: the websocket hands its holder the live console output under
     * websocket.connect and nothing more specific, so requiring anything narrower here
     * would refuse a subuser what they can already watch in the Panel.
     */
    public function permission(): string
    {
        return Permission::ACTION_WEBSOCKET_CONNECT;
    }

    public function rules(): array
    {
        return [
            'lines' => 'sometimes|integer|min:1|max:' . self::MAX_LINES,
        ];
    }
}
