<?php

namespace Pterodactyl\Tests\Integration\Api\Mcp;

use Mockery\MockInterface;
use Pterodactyl\Models\Permission;
use GuzzleHttp\Exception\TransferException;
use Pterodactyl\Services\Acl\Api\OAuthScopeAcl;
use Pterodactyl\Services\Nodes\NodeFeatureService;
use Pterodactyl\Repositories\Wings\DaemonFileRepository;
use Pterodactyl\Repositories\Wings\DaemonConfigurationRepository;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;

/**
 * panel_client_servers_files_fetch and panel_client_servers_files_archive chain several
 * Client API requests into one call. The daemon is mocked at the repository boundary, so
 * every request still runs through the real routes, permission checks and validation;
 * only the download link is minted for real, the same way the REST tests do it.
 */
class CompositeFileToolsTest extends McpIntegrationTestCase
{
    public function testFetchReturnsADownloadUrlAndSmallTextContentInline(): void
    {
        [$user, $server] = $this->generateTestAccount();
        $this->actingAsApiKeyUser($user);

        $files = $this->mockFiles([$this->entry('server.properties', 19, 'text/plain')], '/config');
        $files->expects('getContent')->with('/config/server.properties', \Mockery::any())->andReturn("motd=Hello\npvp=on\n");

        $decoded = $this->fetch($server->uuid, ['file' => '/config/server.properties', 'include_content' => true]);

        $this->assertSame('/config/server.properties', $decoded['file']);
        $this->assertSame('file', $decoded['type']);
        $this->assertSame(19, $decoded['size']);
        $this->assertSame("motd=Hello\npvp=on\n", $decoded['content']);
        $this->assertStringContainsString('/download/file?token=', $decoded['download']['url']);
        $this->assertNotEmpty($decoded['download']['expires_at']);
        $this->assertTrue($decoded['download']['single_use']);
    }

    public function testFetchDoesNotReadContentUnlessAskedTo(): void
    {
        [$user, $server] = $this->generateTestAccount();
        $this->actingAsApiKeyUser($user);

        $files = $this->mockFiles([$this->entry('server.properties', 19, 'text/plain')]);
        $files->shouldNotReceive('getContent');

        $decoded = $this->fetch($server->uuid, ['file' => '/server.properties']);

        $this->assertArrayNotHasKey('content', $decoded);
        $this->assertArrayNotHasKey('content_omitted', $decoded);
        $this->assertArrayHasKey('url', $decoded['download']);
    }

    /**
     * A file over the cap is never read at all: the size from the listing decides it, so
     * a large log is not pulled through the Panel only to be thrown away.
     */
    public function testFetchOmitsContentLargerThanTheCapWithoutReadingIt(): void
    {
        [$user, $server] = $this->generateTestAccount();
        $this->actingAsApiKeyUser($user);

        $files = $this->mockFiles([$this->entry('latest.log', 5000, 'text/plain')]);
        $files->shouldNotReceive('getContent');

        $decoded = $this->fetch($server->uuid, ['file' => '/latest.log', 'include_content' => true, 'max_bytes' => 4096]);

        $this->assertArrayNotHasKey('content', $decoded);
        $this->assertStringContainsString('5000 bytes', $decoded['content_omitted']);
        $this->assertArrayHasKey('url', $decoded['download']);
    }

    /**
     * The listing can be stale by the time the file is read, so what actually came back
     * is measured against the cap again.
     */
    public function testFetchOmitsContentThatGrewPastTheCapAfterTheListing(): void
    {
        [$user, $server] = $this->generateTestAccount();
        $this->actingAsApiKeyUser($user);

        $files = $this->mockFiles([$this->entry('latest.log', 10, 'text/plain')]);
        $files->expects('getContent')->andReturn(str_repeat('a', 200));

        $decoded = $this->fetch($server->uuid, ['file' => '/latest.log', 'include_content' => true, 'max_bytes' => 100]);

        $this->assertArrayNotHasKey('content', $decoded);
        $this->assertStringContainsString('100 byte inline limit', $decoded['content_omitted']);
    }

    /**
     * Neither invalid UTF-8 nor a NUL byte can be carried faithfully in a JSON text
     * result. Without this check json_encode() would fail on the former and hand the
     * caller an empty result.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('binaryContentDataProvider')]
    public function testFetchOmitsContentThatIsNotUtf8Text(string $content): void
    {
        [$user, $server] = $this->generateTestAccount();
        $this->actingAsApiKeyUser($user);

        $files = $this->mockFiles([$this->entry('level.dat', strlen($content), 'application/octet-stream')]);
        $files->expects('getContent')->andReturn($content);

        $decoded = $this->fetch($server->uuid, ['file' => '/level.dat', 'include_content' => true]);

        $this->assertArrayNotHasKey('content', $decoded);
        $this->assertStringContainsString('not UTF-8 text', $decoded['content_omitted']);
        $this->assertArrayHasKey('url', $decoded['download']);
    }

    public static function binaryContentDataProvider(): array
    {
        return [
            'invalid UTF-8' => ["\x1f\x8b\x08\x00\xff\xfe"],
            'a NUL byte' => ["abc\0def"],
        ];
    }

    public function testFetchOfAFolderReturnsATarGzUrlAndNoContent(): void
    {
        [$user, $server] = $this->generateTestAccount();
        $this->actingAsApiKeyUser($user);

        $files = $this->mockFiles([$this->entry('world', 4096, 'inode/directory', false)]);
        $files->shouldNotReceive('getContent');
        $this->mockNodeFeatures([NodeFeatureService::FEATURE_FOLDER_DOWNLOAD]);

        $decoded = $this->fetch($server->uuid, ['file' => '/world', 'include_content' => true]);

        $this->assertSame('directory', $decoded['type']);
        $this->assertSame('tar.gz', $decoded['download']['format']);
        $this->assertArrayNotHasKey('size', $decoded);
        $this->assertStringContainsString('folder', $decoded['content_omitted']);
    }

    /**
     * A node running a Wings without folder download is refused by the REST endpoint,
     * and the tool passes that refusal on, naming the step that failed.
     */
    public function testFetchOfAFolderOnANodeWithoutFolderDownloadIsRefused(): void
    {
        [$user, $server] = $this->generateTestAccount();
        $this->actingAsApiKeyUser($user);

        $this->mockFiles([$this->entry('world', 4096, 'inode/directory', false)]);
        $this->mockNodeFeatures([]);

        $result = $this->toolResult('panel_client_servers_files_fetch', ['serverId' => $server->uuid, 'file' => '/world']);

        $this->assertTrue($result['isError']);
        $decoded = $this->decodeContent($result);
        $this->assertSame('download', $decoded['step']);
        $this->assertSame(400, $decoded['status']);
        $this->assertSame('directory', $decoded['type']);
    }

    public function testFetchOfAMissingFileIsAnError(): void
    {
        [$user, $server] = $this->generateTestAccount();
        $this->actingAsApiKeyUser($user);

        $this->mockFiles([$this->entry('other.txt', 1, 'text/plain')]);

        $result = $this->toolResult('panel_client_servers_files_fetch', ['serverId' => $server->uuid, 'file' => '/missing.txt']);

        $this->assertTrue($result['isError']);
        $decoded = $this->decodeContent($result);
        $this->assertSame('list', $decoded['step']);
        $this->assertSame(404, $decoded['status']);
    }

    /**
     * A subuser who may list files but not read their contents is refused the download
     * link by the REST API, so the tool hands back nothing it could not have had anyway.
     */
    public function testFetchIsRefusedTheDownloadWithoutTheReadContentPermission(): void
    {
        [$user, $server] = $this->generateTestAccount([Permission::ACTION_FILE_READ]);
        $this->actingAsApiKeyUser($user);

        $files = $this->mockFiles([$this->entry('server.properties', 19, 'text/plain')]);
        $files->shouldNotReceive('getContent');

        $result = $this->toolResult('panel_client_servers_files_fetch', ['serverId' => $server->uuid, 'file' => '/server.properties', 'include_content' => true]);

        $this->assertTrue($result['isError']);
        $decoded = $this->decodeContent($result);
        $this->assertSame('download', $decoded['step']);
        $this->assertSame(403, $decoded['status']);
        $this->assertArrayNotHasKey('content', $decoded);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badFetchArgumentsDataProvider')]
    public function testFetchRefusesBadPathArgumentsBeforeReachingThePanel(array $arguments, string $message): void
    {
        [$user, $server] = $this->generateTestAccount();
        $this->actingAsApiKeyUser($user);

        $this->mock(DaemonFileRepository::class)->shouldNotReceive('setServer');

        $response = $this->callTool('panel_client_servers_files_fetch', ['serverId' => $server->uuid] + $arguments)->assertOk();

        $this->assertArrayNotHasKey('result', $response->json());
        $response->assertJsonPath('error.code', -32602);
        $this->assertStringContainsString($message, $response->json('error.message'));
    }

    public static function badFetchArgumentsDataProvider(): array
    {
        return [
            'a parent directory segment' => [['file' => '/../../etc/passwd'], '".." segment'],
            'a nested parent segment' => [['file' => '/world/../../secret'], '".." segment'],
            'a percent-encoded parent segment' => [['file' => '/%2e%2e/secret'], '".." segment'],
            'a NUL byte' => [['file' => "/server.properties\0.txt"], 'NUL byte'],
            'no path at all' => [['file' => ''], 'non-empty string'],
            'a non-string path' => [['file' => ['/a']], 'non-empty string'],
            'a cap above the maximum' => [['file' => '/a', 'max_bytes' => 2097152], 'max_bytes'],
            'a cap of zero' => [['file' => '/a', 'max_bytes' => 0], 'max_bytes'],
        ];
    }

    public function testArchiveCompressesAndReturnsTheArchiveAndADownloadUrl(): void
    {
        [$user, $server] = $this->generateTestAccount();
        $this->actingAsApiKeyUser($user);

        $files = $this->mock(DaemonFileRepository::class);
        $files->shouldReceive('setServer')->andReturnSelf();
        $files->expects('compressFiles')->with('/plugins', ['Essentials', 'config.yml'])->andReturn(
            $this->entry('archive-2026-12-04T120000Z.tar.gz', 2048, 'application/gzip')
        );

        $result = $this->toolResult('panel_client_servers_files_archive', [
            'serverId' => $server->uuid,
            'root' => '/plugins/',
            'files' => ['Essentials', './config.yml'],
        ]);

        $this->assertArrayNotHasKey('isError', $result);
        $decoded = $this->decodeContent($result);
        $this->assertSame('archive-2026-12-04T120000Z.tar.gz', $decoded['archive']['name']);
        $this->assertSame('/plugins/archive-2026-12-04T120000Z.tar.gz', $decoded['archive']['path']);
        $this->assertSame(2048, $decoded['archive']['size']);
        $this->assertStringContainsString('/download/file?token=', $decoded['download']['url']);
        $this->assertNotEmpty($decoded['download']['expires_at']);
    }

    /**
     * Once the archive exists, a refused download link must not be reported as a failure
     * of the whole call: a model told it failed would compress again and leave a second
     * archive behind.
     */
    public function testArchiveCreatedButDownloadRefusedIsReportedAsAPartialResult(): void
    {
        [$user, $server] = $this->generateTestAccount([Permission::ACTION_FILE_ARCHIVE]);
        $this->actingAsApiKeyUser($user);

        $files = $this->mock(DaemonFileRepository::class);
        $files->shouldReceive('setServer')->andReturnSelf();
        $files->expects('compressFiles')->andReturn($this->entry('archive-x.tar.gz', 10, 'application/gzip'));

        $result = $this->toolResult('panel_client_servers_files_archive', ['serverId' => $server->uuid, 'files' => ['world']]);

        $this->assertArrayNotHasKey('isError', $result);
        $decoded = $this->decodeContent($result);
        $this->assertSame('/archive-x.tar.gz', $decoded['archive']['path']);
        $this->assertNull($decoded['download']);
        $this->assertSame(403, $decoded['download_error']['status']);
    }

    public function testArchiveIsRefusedWithoutTheArchivePermission(): void
    {
        [$user, $server] = $this->generateTestAccount([Permission::ACTION_FILE_READ_CONTENT]);
        $this->actingAsApiKeyUser($user);

        $this->mock(DaemonFileRepository::class)->shouldNotReceive('compressFiles');

        $result = $this->toolResult('panel_client_servers_files_archive', ['serverId' => $server->uuid, 'files' => ['world']]);

        $this->assertTrue($result['isError']);
        $decoded = $this->decodeContent($result);
        $this->assertSame('compress', $decoded['step']);
        $this->assertSame(403, $decoded['status']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badArchiveArgumentsDataProvider')]
    public function testArchiveRefusesBadArgumentsBeforeReachingThePanel(array $arguments, string $message): void
    {
        [$user, $server] = $this->generateTestAccount();
        $this->actingAsApiKeyUser($user);

        $this->mock(DaemonFileRepository::class)->shouldNotReceive('setServer');

        $response = $this->callTool('panel_client_servers_files_archive', ['serverId' => $server->uuid] + $arguments)->assertOk();

        $this->assertArrayNotHasKey('result', $response->json());
        $response->assertJsonPath('error.code', -32602);
        $this->assertStringContainsString($message, $response->json('error.message'));
    }

    public static function badArchiveArgumentsDataProvider(): array
    {
        return [
            'no files' => [['files' => []], 'non-empty list'],
            'files as a map' => [['files' => ['a' => 'world']], 'non-empty list'],
            'a parent segment in a file' => [['files' => ['../other-server']], '".." segment'],
            'a parent segment in the root' => [['root' => '/..', 'files' => ['x']], '".." segment'],
            'a percent-encoded parent segment in the root' => [['root' => '/%2E%2e', 'files' => ['x']], '".." segment'],
            'a file naming the root itself' => [['files' => ['/']], 'not the directory'],
        ];
    }

    /**
     * FileController::download() rawurldecode()s its path because the browser encodes
     * each segment. The tool encodes the same way, so the link is signed for exactly the
     * file it looked up, even one whose name holds a literal "%".
     */
    public function testFetchSignsTheExactPathOfAFileWithAPercentInItsName(): void
    {
        [$user, $server] = $this->generateTestAccount();
        $this->actingAsApiKeyUser($user);

        $this->mockFiles([$this->entry('50%25 off.txt', 3, 'text/plain')], '/sale');

        $decoded = $this->fetch($server->uuid, ['file' => '/sale/50%25 off.txt']);

        parse_str((string) parse_url($decoded['download']['url'], PHP_URL_QUERY), $query);
        $claims = json_decode(base64_decode(strtr(explode('.', $query['token'])[1], '-_', '+/')), true);

        $this->assertSame('/sale/50%25 off.txt', $claims['file_path']);
    }

    /**
     * The design rests on every step passing the REST API's own scope check, so this
     * runs the fetch tool end to end with an OAuth token rather than only checking that
     * the tool is listed for one. Fetch lists the directory (a read) and signs a link and
     * reads contents (writes, since they hand over what the server holds), so the token
     * holds both scopes.
     */
    public function testAnOAuthTokenWithBothScopesCanRunFetchEndToEnd(): void
    {
        [$user, $server] = $this->generateTestAccount();
        $this->actingAsOAuthUser($user, [OAuthScopeAcl::CLIENT_READ, OAuthScopeAcl::CLIENT_WRITE]);

        $files = $this->mockFiles([$this->entry('eula.txt', 9, 'text/plain')]);
        $files->expects('getContent')->andReturn('eula=true');

        $decoded = $this->fetch($server->uuid, ['file' => '/eula.txt', 'include_content' => true]);

        $this->assertSame('eula=true', $decoded['content']);
        $this->assertArrayHasKey('url', $decoded['download']);
    }

    /**
     * client:write does not imply client:read, and the REST API checks each request on
     * its own. Fetch lists the directory (a read) before signing a link (a write), so a
     * write-only token is not offered it: every call would be refused at the listing.
     */
    public function testFetchNeedsBothTheReadAndTheWriteScope(): void
    {
        [$user, $server] = $this->generateTestAccount();
        $this->actingAsOAuthUser($user, [OAuthScopeAcl::CLIENT_WRITE]);

        $this->assertNotContains('panel_client_servers_files_fetch', $this->toolNames());

        $this->mock(DaemonFileRepository::class)->shouldNotReceive('setServer');

        $this->callTool('panel_client_servers_files_fetch', ['serverId' => $server->uuid, 'file' => '/eula.txt'])
            ->assertOk()
            ->assertJsonPath('error.code', -32602);
    }

    /**
     * Archive compresses and then signs a link, both writes, so a write-only token runs
     * it end to end.
     */
    public function testAWriteOnlyOAuthTokenCanRunArchiveEndToEnd(): void
    {
        [$user, $server] = $this->generateTestAccount();
        $this->actingAsOAuthUser($user, [OAuthScopeAcl::CLIENT_WRITE]);

        $files = $this->mock(DaemonFileRepository::class);
        $files->shouldReceive('setServer')->andReturnSelf();
        $files->expects('compressFiles')->andReturn($this->entry('archive-x.tar.gz', 10, 'application/gzip'));

        $result = $this->toolResult('panel_client_servers_files_archive', ['serverId' => $server->uuid, 'files' => ['world']]);

        $this->assertArrayNotHasKey('isError', $result);
        $this->assertArrayHasKey('url', $this->decodeContent($result)['download']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unusableArchiveNameDataProvider')]
    public function testArchiveWithAnUnusableNameFromTheDaemonIsReportedWithoutSigningALink(string $name): void
    {
        [$user, $server] = $this->generateTestAccount();
        $this->actingAsApiKeyUser($user);

        $files = $this->mock(DaemonFileRepository::class);
        $files->shouldReceive('setServer')->andReturnSelf();
        $files->expects('compressFiles')->andReturn($this->entry($name, 10, 'application/gzip'));

        $result = $this->toolResult('panel_client_servers_files_archive', ['serverId' => $server->uuid, 'files' => ['world']]);

        $this->assertTrue($result['isError']);
        $decoded = $this->decodeContent($result);
        $this->assertSame('compress', $decoded['step']);
        $this->assertStringContainsString('list the folder', $decoded['errors'][0]['detail']);
        $this->assertArrayNotHasKey('download', $decoded);
    }

    public static function unusableArchiveNameDataProvider(): array
    {
        return [['..'], ['.'], ['../escape.tar.gz'], ["archive\0.tar.gz"], ['']];
    }

    /**
     * A daemon that times out compressing a large folder can still finish writing the
     * archive, so the failure says to look before retrying.
     */
    public function testArchiveTimingOutOnTheDaemonSaysTheArchiveMayStillAppear(): void
    {
        [$user, $server] = $this->generateTestAccount();
        $this->actingAsApiKeyUser($user);

        $files = $this->mock(DaemonFileRepository::class);
        $files->shouldReceive('setServer')->andReturnSelf();
        $files->expects('compressFiles')->andThrow(new DaemonConnectionException(new TransferException('timed out')));

        $result = $this->toolResult('panel_client_servers_files_archive', ['serverId' => $server->uuid, 'files' => ['world']]);

        $this->assertTrue($result['isError']);
        $decoded = $this->decodeContent($result);
        $this->assertGreaterThanOrEqual(500, $decoded['status']);
        $this->assertStringContainsString('may still be created', $decoded['hint']);
    }

    /**
     * Fetching signs a download link even without include_content, and that link hands
     * over the file, so fetch needs the write scope as well as the read scope its listing
     * step needs. Archiving writes a new file to the server and signs a link too. Neither
     * is visible to or callable by a read-only token, and both are annotated destructive.
     */
    public function testScopesAndAnnotationsOfTheCompositeTools(): void
    {
        [$user, $server] = $this->generateTestAccount();
        $this->actingAsOAuthUser($user, [OAuthScopeAcl::CLIENT_READ]);

        $names = $this->toolNames();
        $this->assertNotContains('panel_client_servers_files_fetch', $names);
        $this->assertNotContains('panel_client_servers_files_archive', $names);

        $files = $this->mock(DaemonFileRepository::class);
        $files->shouldNotReceive('setServer');

        foreach ([
            'panel_client_servers_files_fetch' => ['file' => '/server.properties'],
            'panel_client_servers_files_archive' => ['files' => ['world']],
        ] as $name => $arguments) {
            $response = $this->callTool($name, ['serverId' => $server->uuid] + $arguments)->assertOk();
            $response->assertJsonPath('error.code', -32602);
            $this->assertArrayNotHasKey('result', $response->json());
        }

        $this->actingAsOAuthUser($user, [OAuthScopeAcl::CLIENT_READ, OAuthScopeAcl::CLIENT_WRITE]);

        $tools = collect($this->listTools())->keyBy('name');
        foreach (['panel_client_servers_files_fetch', 'panel_client_servers_files_archive'] as $name) {
            $this->assertSame(['readOnlyHint' => false, 'destructiveHint' => true], $tools[$name]['annotations'], $name);
        }
    }

    /**
     * Calls the fetch tool and returns its decoded result, asserting it succeeded.
     *
     * @return array<string, mixed>
     */
    private function fetch(string $serverId, array $arguments): array
    {
        $result = $this->toolResult('panel_client_servers_files_fetch', ['serverId' => $serverId] + $arguments);

        $this->assertArrayNotHasKey('isError', $result, (string) ($result['content'][0]['text'] ?? ''));

        return $this->decodeContent($result);
    }

    /**
     * Mocks the daemon's file repository, expecting exactly one listing of the parent
     * directory the tool should have derived from the path it was given.
     */
    private function mockFiles(array $listing, string $directory = '/'): MockInterface
    {
        $files = $this->mock(DaemonFileRepository::class);
        $files->shouldReceive('setServer')->andReturnSelf();
        $files->expects('getDirectory')->with($directory)->andReturn($listing);

        return $files;
    }

    /**
     * A directory entry in the shape Wings returns it in.
     */
    private function entry(string $name, int $size, string $mime, bool $file = true): array
    {
        return [
            'name' => $name,
            'created' => '2026-12-04T12:00:00Z',
            'modified' => '2026-12-04T12:00:00Z',
            'mode' => $file ? '-rw-r--r--' : 'drwxr-xr-x',
            'mode_bits' => $file ? '644' : '755',
            'size' => $size,
            'directory' => !$file,
            'file' => $file,
            'symlink' => false,
            'mime' => $mime,
        ];
    }

    private function mockNodeFeatures(array $features): void
    {
        $configuration = $this->mock(DaemonConfigurationRepository::class);
        $configuration->shouldReceive('setNode')->andReturnSelf();
        $configuration->shouldReceive('getSystemInformation')->andReturn(['features' => $features]);
    }
}
