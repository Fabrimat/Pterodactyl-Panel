<?php

namespace Pterodactyl\Services\Mcp;

use Illuminate\Support\Str;
use Pterodactyl\Models\User;
use Pterodactyl\Models\ApiKey;
use Pterodactyl\Services\Acl\Api\OAuthScopeAcl;
use Pterodactyl\Http\Middleware\Api\Client\AuthenticateOAuthScopes;

class ToolCatalog
{
    public function __construct(private EndpointRegistry $registry)
    {
    }

    /**
     * The tool descriptors the given caller is allowed to see, in table order.
     *
     * @return array<int, array<string, mixed>>
     */
    public function descriptors(User $user, mixed $token): array
    {
        $tools = [];
        foreach ($this->registry->all() as $row) {
            if ($this->allows($row, $user, $token)) {
                $tools[] = self::describe($row);
            }
        }

        return $tools;
    }

    /**
     * Resolves a tool name to the row backing it, or null when this caller may not use it.
     *
     * tools/call resolves through here rather than trusting that a client only ever calls
     * what tools/list handed it. The listing is a convenience; this is the gate.
     *
     * @return array<string, mixed>|null
     */
    public function find(string $name, User $user, mixed $token): ?array
    {
        $row = $this->registry->get($name);

        return $row !== null && $this->allows($row, $user, $token) ? $row : null;
    }

    /**
     * Whether a tool of this name exists at all, regardless of who is asking. Only used to
     * tell a client that mistyped a name apart from one that asked for something it is not
     * allowed to have.
     */
    public function exists(string $name): bool
    {
        return $this->registry->get($name) !== null;
    }

    /**
     * @param array<string, mixed> $row
     */
    protected function allows(array $row, User $user, mixed $token): bool
    {
        // A composite row that declares no steps has nothing it could be checked against,
        // so it is never offered rather than being waved through as a read by default.
        if (EndpointRegistry::routes($row) === []) {
            return false;
        }

        $application = ($row['api'] ?? null) === 'application';

        // The application API is administrators only, re-checked on every request by the
        // AuthenticateApplicationUser middleware. Advertising those tools to anybody else
        // would only produce a wall of 403s.
        if ($application && !$user->root_admin) {
            return false;
        }

        // Same reasoning in the other direction: the client API refuses an application API
        // key outright, so a caller holding one has no use for the client tools.
        if (!$application && $token instanceof ApiKey && $token->key_type === ApiKey::TYPE_APPLICATION) {
            return false;
        }

        // API key and session authenticated callers carry no scopes at all, exactly as the
        // client API itself treats them, so there is nothing further to check for them.
        if (!OAuthScopeAcl::isOAuthRequest()) {
            return true;
        }

        // Every scope any route of the row needs has to be held, not only the strongest:
        // client:write does not imply client:read, and the REST API checks each request's
        // own scope, so a composite needing a read and a write step (archiving, then
        // signing the archive's download link) is only usable by a token holding both.
        foreach (self::scopes($row) as $scope) {
            if (!OAuthScopeAcl::tokenCan($token, $scope)) {
                return false;
            }
        }

        // The routes that hand out or replace account credentials are refused for OAuth
        // tokens by the client API middleware. Deriving the list from that constant rather
        // than keeping a second copy is what stops the two from drifting apart and leaving
        // a tool advertised that the Panel would never actually run.
        //
        // Every route a composite row can reach is checked, not just one of them, so that
        // a composite could never be used to smuggle a credential route in behind a step
        // that would have been allowed on its own.
        foreach (self::uris($row) as $uri) {
            if (Str::startsWith($uri, AuthenticateOAuthScopes::PROTECTED_ROUTES)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The route URIs a row resolves to, in the form the router stores them in. One for
     * an ordinary row, one per step for a composite row.
     *
     * @param array<string, mixed> $row
     *
     * @return array<int, string>
     */
    protected static function uris(array $row): array
    {
        return array_map(
            fn (array $route) => ltrim(EndpointRegistry::basePath($row), '/') . $route['path'],
            EndpointRegistry::routes($row)
        );
    }

    /**
     * The distinct OAuth scopes the routes of a row require, one per route, the way the
     * REST API would ask for them request by request.
     *
     * @param array<string, mixed> $row
     *
     * @return array<int, string>
     */
    protected static function scopes(array $row): array
    {
        $application = ($row['api'] ?? null) === 'application';

        $scopes = array_map(function (array $route) use ($row, $application) {
            $read = self::isRead(['api' => $row['api'] ?? null, 'scope' => $row['scope'] ?? null] + $route);

            return match (true) {
                $application && $read => OAuthScopeAcl::ADMIN_READ,
                $application => OAuthScopeAcl::ADMIN_WRITE,
                $read => OAuthScopeAcl::CLIENT_READ,
                default => OAuthScopeAcl::CLIENT_WRITE,
            };
        }, EndpointRegistry::routes($row));

        return array_values(array_unique($scopes));
    }

    /**
     * Whether a row counts as a read for scope and annotation purposes. A GET row is not
     * automatically read-only: the client routes that hand out write capability despite
     * the verb are matched against the same list the OAuth middleware enforces, and the
     * application row that does the same (fetching a node's daemon token) is flagged
     * directly on the table with 'scope' => 'write', mirroring the permission its
     * FormRequest declares rather than duplicating a second route list here.
     *
     * @param array<string, mixed> $row
     */
    protected static function isRead(array $row): bool
    {
        // A composite row is a read only when every one of its steps is. One write step,
        // such as the compress request behind the archive tool, makes the whole tool a
        // write, for scope and annotations alike.
        foreach (EndpointRegistry::routes($row) as $route) {
            if ($route['method'] !== 'GET') {
                return false;
            }

            if (($row['api'] ?? null) === 'application') {
                if (($row['scope'] ?? null) === 'write') {
                    return false;
                }

                continue;
            }

            if (AuthenticateOAuthScopes::isWriteRoute(ltrim(EndpointRegistry::basePath($row), '/') . $route['path'])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Builds the MCP tool descriptor for a row.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    public static function describe(array $row): array
    {
        // "input" is only used by composite rows, whose arguments are not forwarded to a
        // single request verbatim and so belong to neither the query nor the body.
        $properties = array_merge(
            $row['path_params'] ?? [],
            $row['query'] ?? [],
            $row['input'] ?? [],
            ($row['body_type'] ?? null) === 'text'
                ? [($row['text_field'] ?? 'content') => ['type' => 'string', 'description' => 'Raw contents to send as the request body.']]
                : ($row['body'] ?? [])
        );

        // Cast so that a tool taking no input still encodes "properties" as an object; an
        // empty PHP array would come out as [] and clients reject that as a schema.
        $schema = ['type' => 'object', 'properties' => (object) $properties];
        if (!empty($row['required'])) {
            $schema['required'] = array_values($row['required']);
        }

        return [
            'name' => $row['name'],
            'description' => $row['description'] ?? '',
            'inputSchema' => $schema,
            // The spec defaults destructiveHint to true when the key is absent, so emitting
            // destructiveHint: false actively tells a client that no confirmation is needed.
            // Every row that is not read-only therefore carries true: the "destructive" flag
            // in the table documents why a particular row is dangerous, it does not decide this.
            'annotations' => self::isRead($row)
                ? ['readOnlyHint' => true]
                : ['readOnlyHint' => false, 'destructiveHint' => true],
        ];
    }
}
