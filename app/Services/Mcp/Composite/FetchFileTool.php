<?php

namespace Pterodactyl\Services\Mcp\Composite;

use Illuminate\Http\Request;

/**
 * Hands back a signed download link for a file or folder, and optionally the contents of
 * a small text file inline, in one call. Built from three existing Client API requests:
 * listing the parent directory (to learn whether the path is a file or a folder and how
 * large it is), signing a download link, and, only when asked for and only under the
 * size cap, reading the file's contents.
 */
class FetchFileTool extends CompositeTool
{
    /**
     * The inline content cap used when the caller does not choose one.
     */
    public const DEFAULT_MAX_BYTES = 65536;

    /**
     * The largest inline content cap a caller may ask for. The contents endpoint applies
     * its own, separately configured limit (pterodactyl.files.max_edit_size) as well, so
     * the effective cap is whichever of the two is lower.
     */
    public const MAX_BYTES = 1048576;

    public function call(array $row, array $arguments, Request $request): array
    {
        $file = self::absolutePath('file', $arguments['file'] ?? null);
        $includeContent = filter_var($arguments['include_content'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $maxBytes = self::maxBytes($arguments['max_bytes'] ?? null);
        $server = ['serverId' => $arguments['serverId'] ?? null];

        $result = ['file' => $file];

        if ($file === '/') {
            // The server root has no parent directory to look it up in, and it is always
            // a folder.
            $result['type'] = 'directory';
        } else {
            $directory = dirname($file);
            $name = basename($file);

            $listing = $this->dispatcher->step($row, 'list', $server + ['directory' => $directory], $request);
            if (!self::succeeded($listing)) {
                return $this->refused('list', $listing, $result);
            }

            $entry = null;
            foreach ((self::decode($listing)['data'] ?? []) as $item) {
                if (($item['attributes']['name'] ?? null) === $name) {
                    $entry = $item['attributes'];
                    break;
                }
            }

            if ($entry === null) {
                return $this->dispatcher->json($result + [
                    'step' => 'list',
                    'status' => 404,
                    'errors' => [['detail' => sprintf('There is no file or folder named "%s" in "%s".', $name, $directory)]],
                ], true);
            }

            $result['type'] = ($entry['is_file'] ?? false) ? 'file' : 'directory';
            if ($result['type'] === 'file') {
                $result['size'] = $entry['size'] ?? null;
                $result['mimetype'] = $entry['mimetype'] ?? null;
            }
            $result['modified_at'] = $entry['modified_at'] ?? null;
        }

        $isDirectory = $result['type'] === 'directory';

        // A folder is streamed back by Wings as a tar.gz built on the fly, which only a
        // node advertising the folder-download feature can do. The download endpoint
        // checks that itself and refuses with a message naming the node otherwise.
        $download = $this->dispatcher->step($row, 'download', $server + [
            'file' => self::encodeForDownload($file),
            'directory' => $isDirectory ? 1 : null,
        ], $request);

        if (!self::succeeded($download)) {
            return $this->refused('download', $download, $result);
        }

        $result['download'] = self::download(self::decode($download), $isDirectory ? 'tar.gz' : null);

        if ($includeContent) {
            $result = array_merge($result, $this->content($row, $server, $file, $result, $maxBytes, $request));
        }

        return $this->dispatcher->json($result);
    }

    /**
     * Either ['content' => ...] or ['content_omitted' => reason]. Inline content is only
     * ever returned for a file that is no larger than the cap, contains no NUL byte and is
     * valid UTF-8: anything else cannot be carried in a JSON text result faithfully, and
     * the download link is the way to get it instead.
     *
     * @param array<string, mixed> $server
     * @param array<string, mixed> $result
     *
     * @return array<string, mixed>
     */
    protected function content(array $row, array $server, string $file, array $result, int $maxBytes, Request $request): array
    {
        if ($result['type'] !== 'file') {
            return ['content_omitted' => 'This is a folder; use the download URL to fetch it as a tar.gz archive.'];
        }

        $size = $result['size'] ?? null;
        if (is_int($size) && $size > $maxBytes) {
            return ['content_omitted' => sprintf('The file is %d bytes, larger than the %d byte inline limit; use the download URL instead.', $size, $maxBytes)];
        }

        $response = $this->dispatcher->step($row, 'contents', $server + ['file' => $file], $request);
        if (!self::succeeded($response)) {
            return [
                'content_omitted' => 'The Panel refused to return the contents of this file; the download URL may still work.',
                'content_error' => $this->dispatcher->refusal($response),
            ];
        }

        $content = (string) $response->getContent();

        // Checked again against what actually came back, since the file can have grown
        // between the directory listing and the read.
        if (strlen($content) > $maxBytes) {
            return ['content_omitted' => sprintf('The file is larger than the %d byte inline limit; use the download URL instead.', $maxBytes)];
        }

        if (str_contains($content, "\0") || !mb_check_encoding($content, 'UTF-8')) {
            return ['content_omitted' => 'The file is not UTF-8 text; use the download URL instead.'];
        }

        return ['content' => $content];
    }

    /**
     * @throws \InvalidArgumentException
     */
    protected static function maxBytes(mixed $value): int
    {
        if ($value === null) {
            return self::DEFAULT_MAX_BYTES;
        }

        $int = filter_var($value, FILTER_VALIDATE_INT);
        if ($int === false || $int < 1 || $int > self::MAX_BYTES) {
            throw new \InvalidArgumentException(sprintf('The "max_bytes" argument must be an integer between 1 and %d.', self::MAX_BYTES));
        }

        return $int;
    }
}
