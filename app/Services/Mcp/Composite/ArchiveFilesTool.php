<?php

namespace Pterodactyl\Services\Mcp\Composite;

use Illuminate\Http\Request;

/**
 * Compresses files and folders into a new archive on the server and hands back a signed
 * download link for it, in one call. Built from two existing Client API requests: the
 * compress request, then a download link for the archive it reports having written.
 */
class ArchiveFilesTool extends CompositeTool
{
    public function call(array $row, array $arguments, Request $request): array
    {
        $root = self::absolutePath('root', $arguments['root'] ?? '/');
        $files = $arguments['files'] ?? null;

        if (!is_array($files) || $files === [] || !array_is_list($files)) {
            throw new \InvalidArgumentException('The "files" argument must be a non-empty list of file or folder names, relative to "root".');
        }

        $files = array_map(fn ($file) => self::relativePath('files', $file), $files);
        $server = ['serverId' => $arguments['serverId'] ?? null];

        $compress = $this->dispatcher->step($row, 'compress', $server + ['root' => $root, 'files' => $files], $request);
        if (!self::succeeded($compress)) {
            // A 5xx usually means the daemon or a proxy gave up waiting, not that nothing
            // happened: Wings can still be writing the archive. Say so, or a model would
            // retry and leave a second archive behind.
            return $this->refused('compress', $compress, $compress->getStatusCode() >= 500
                ? ['hint' => 'The archive may still be created. List root before retrying.']
                : []);
        }

        $archive = self::decode($compress)['attributes'] ?? null;
        $name = is_array($archive) ? ($archive['name'] ?? null) : null;

        // The name comes from the daemon and becomes part of the path the download link is
        // signed for, so it has to be one plain path segment and nothing else.
        if (!is_string($name) || $name === '' || $name === '.' || $name === '..'
            || str_contains($name, '/') || str_contains($name, "\0")) {
            return $this->dispatcher->json([
                'step' => 'compress',
                'status' => 502,
                'errors' => [['detail' => 'The archive was requested but the Panel did not report a usable archive name; list the folder to find it.']],
            ], true);
        }

        // Built only from the root this call was given and the name the daemon reported,
        // never from anything else in the response.
        $path = rtrim($root, '/') . '/' . $name;

        $result = [
            'archive' => [
                'name' => $name,
                'path' => $path,
                'size' => $archive['size'] ?? null,
                'mimetype' => $archive['mimetype'] ?? null,
            ],
        ];

        $download = $this->dispatcher->step($row, 'download', $server + ['file' => self::encodeForDownload($path)], $request);

        // The archive exists at this point whatever happens next, so a refused download
        // link is reported alongside it rather than as a failure of the whole call: a
        // model told the call failed would compress again and leave a second archive.
        if (!self::succeeded($download)) {
            return $this->dispatcher->json($result + [
                'download' => null,
                'download_error' => $this->dispatcher->refusal($download),
            ]);
        }

        $result['download'] = self::download(self::decode($download));

        return $this->dispatcher->json($result);
    }
}
