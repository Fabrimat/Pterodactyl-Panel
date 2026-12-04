<?php

namespace Pterodactyl\Services\Mcp\Composite;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Pterodactyl\Services\Mcp\InternalApiDispatcher;

/**
 * A tool that answers a single call by chaining several existing REST requests, for the
 * cases where a model would otherwise have to make two or three calls in the right order
 * and carry values from one to the next. It adds no capability of its own: every request
 * it makes goes through InternalApiDispatcher::step(), and therefore through the same
 * authentication, permission checks and validation as the REST API, and it can only make
 * the requests its row declares under "steps".
 */
abstract class CompositeTool
{
    public function __construct(protected InternalApiDispatcher $dispatcher)
    {
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     *
     * @throws \InvalidArgumentException
     */
    abstract public function call(array $row, array $arguments, Request $request): array;

    /**
     * Whether a step's response is a success.
     */
    protected static function succeeded(Response $response): bool
    {
        return $response->getStatusCode() >= 200 && $response->getStatusCode() < 300;
    }

    /**
     * Decodes a step's JSON response, or null when it is not a JSON object.
     *
     * @return array<string, mixed>|null
     */
    protected static function decode(Response $response): ?array
    {
        $decoded = json_decode((string) $response->getContent(), true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * The result reported when a step the call cannot do without was refused. Carries the
     * name of the step alongside the same status and errors an ordinary tool reports, so
     * that a model can tell which part of the chain the Panel said no to.
     *
     * @param array<string, mixed> $context what had already been done before the refusal
     *
     * @return array<string, mixed>
     */
    protected function refused(string $step, Response $response, array $context = []): array
    {
        return $this->dispatcher->json(array_merge(
            $context,
            ['step' => $step],
            $this->dispatcher->refusal($response)
        ), true);
    }

    /**
     * Normalises a path argument into an absolute path on the server, refusing anything
     * that could not be a plain path inside it. Wings already confines every file
     * operation to the server's own directory, so this is not what keeps a caller in;
     * it exists so a model that produced a ".." or a NUL byte hears about it as a bad
     * argument instead of having the daemon decide what it meant.
     *
     * @throws \InvalidArgumentException
     */
    protected static function absolutePath(string $key, mixed $value): string
    {
        return '/' . implode('/', self::segments($key, $value));
    }

    /**
     * Normalises a path argument that names something relative to another directory,
     * such as an entry of the "files" list sent to the compress endpoint.
     *
     * @throws \InvalidArgumentException
     */
    protected static function relativePath(string $key, mixed $value): string
    {
        $segments = self::segments($key, $value);

        if ($segments === []) {
            throw new \InvalidArgumentException(sprintf('The "%s" argument must name a file or folder, not the directory it is relative to.', $key));
        }

        return implode('/', $segments);
    }

    /**
     * @return string[]
     *
     * @throws \InvalidArgumentException
     */
    private static function segments(string $key, mixed $value): array
    {
        if (!is_string($value) || trim($value) === '') {
            throw new \InvalidArgumentException(sprintf('The "%s" argument must be a non-empty string path.', $key));
        }

        if (str_contains($value, "\0")) {
            throw new \InvalidArgumentException(sprintf('The "%s" argument may not contain a NUL byte.', $key));
        }

        $segments = [];
        foreach (explode('/', $value) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            // Checked decoded as well: the download endpoint rawurldecode()s its path, so
            // a "%2e%2e" would otherwise turn into ".." after this check had passed it.
            if ($segment === '..' || rawurldecode($segment) === '..') {
                throw new \InvalidArgumentException(sprintf('The "%s" argument may not contain a ".." segment. Paths are relative to the server\'s own directory and cannot leave it.', $key));
            }

            $segments[] = $segment;
        }

        return $segments;
    }

    /**
     * A path in the form the download endpoint expects it: FileController::download()
     * rawurldecode()s the "file" it is given, because the browser encodes each segment
     * before sending it. Encoding the same way here makes that decode give back exactly
     * the path this tool checked, so a file named "50%25.txt" is not signed as "50%.txt".
     */
    protected static function encodeForDownload(string $path): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    /**
     * The "download" member of a composite result, built from the signed_url document the
     * download endpoint answers with.
     *
     * @param array<string, mixed>|null $document
     *
     * @return array<string, mixed>|null
     */
    protected static function download(?array $document, ?string $format = null): ?array
    {
        $url = $document['attributes']['url'] ?? null;

        if (!is_string($url) || $url === '') {
            return null;
        }

        return array_filter([
            'url' => $url,
            'expires_at' => $document['attributes']['expires_at'] ?? null,
            // Wings marks every download token as one-time on its side, so a second GET
            // of the same URL is refused even before it expires.
            'single_use' => true,
            'format' => $format,
        ], fn ($value) => $value !== null);
    }
}
