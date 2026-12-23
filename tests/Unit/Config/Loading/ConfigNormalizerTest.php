<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Loading;

use App\Config\Loading\ConfigNormalizer;
use App\Config\Model\Library;
use App\Config\Model\LibraryDefaultView;
use App\Config\Model\LibraryKind;
use App\Config\Model\LibraryPath;
use App\Connections\Registry\Connection;
use App\Connections\Registry\DetailsKept;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class ConfigNormalizerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private ConfigNormalizer $normalizer;
    private string $tempDir;

    protected function setUp(): void
    {
        $this->normalizer = new ConfigNormalizer();
        $this->tempDir = $this->createTemporaryDirectory('normalizer') . '/normalizer';
        mkdir($this->tempDir . '/movies', 0777, true);
        mkdir($this->tempDir . '/shows', 0777, true);
    }

    protected function tearDown(): void
    {
        @rmdir($this->tempDir . '/movies');
        @rmdir($this->tempDir . '/shows');
    }

    public function testARetiredFollowUpReadsKeyIsNotReadAndNotSaved(): void
    {
        $plain = $this->normalizer->normalizeConnections(['server' => ['type' => 'jellyfin', 'address' => 'host', 'api_key' => 'key']]);
        self::assertTrue($plain->isSuccess());
        $expected = $plain->getValue()['server'];

        $normalized = $this->normalizer->normalizeConnections(['server' => ['type' => 'jellyfin', 'address' => 'host', 'api_key' => 'key', 'follow_up_reads' => false]]);
        self::assertTrue($normalized->isSuccess());
        $connection = $normalized->getValue()['server'];
        self::assertEquals($expected, $connection);
        self::assertArrayNotHasKey('follow_up_reads', $connection->toArray());
        self::assertArrayNotHasKey('follow_up_reads', $connection->toConfigArray());
    }

    public function testNormalizesConnectionsKeyedByIdShape(): void
    {
        $result = $this->normalizer->normalizeConnections([
            'radarr_main' => ['type' => 'radarr', 'address' => 'localhost', 'api_key' => 'k'],
        ]);

        $this->assertTrue($result->isSuccess());
        $connections = $result->getValue();
        $this->assertArrayHasKey('radarr_main', $connections);
        $this->assertInstanceOf(Connection::class, $connections['radarr_main']);
        $this->assertSame(7878, $connections['radarr_main']->port, 'radarr should default to 7878');
    }

    public function testNormalizesConnectionsListShapeWithInnerId(): void
    {
        $result = $this->normalizer->normalizeConnections([
            ['id' => 'sonarr_main', 'type' => 'sonarr', 'address' => 'localhost'],
        ]);

        $this->assertTrue($result->isSuccess());
        $connections = $result->getValue();
        $this->assertArrayHasKey('sonarr_main', $connections);
        $this->assertSame(8989, $connections['sonarr_main']->port, 'sonarr should default to 8989');
    }

    public function testTdarrPortDefault(): void
    {
        $result = $this->normalizer->normalizeConnections([
            'tdarr_main' => ['type' => 'tdarr', 'address' => 'localhost'],
        ]);
        $this->assertTrue($result->isSuccess());
        $this->assertSame(8265, $result->getValue()['tdarr_main']->port);
    }

    public function testDuplicateConnectionIdFails(): void
    {
        $result = $this->normalizer->normalizeConnections([
            ['id' => 'dup', 'type' => 'radarr', 'address' => 'a'],
            ['id' => 'dup', 'type' => 'sonarr', 'address' => 'b'],
        ]);
        $this->assertTrue($result->isFailure());
        $this->assertStringContainsString('Duplicate connection id', $result->getMessage());
    }

    /**
     * The fixture is a type that is not a product name at all, so widening the allowed
     * set cannot disarm it. `emby` is a valid product and cannot stand in for unsupported.
 */
    public function testInvalidConnectionTypeFails(): void
    {
        $result = $this->normalizer->normalizeConnections([
            'x' => ['type' => 'notatype', 'address' => 'a'],
        ]);
        $this->assertTrue($result->isFailure());
        $this->assertStringContainsString('Invalid connection type', $result->getMessage());
    }

    public function testMissingAddressFails(): void
    {
        $result = $this->normalizer->normalizeConnections([
            'x' => ['type' => 'radarr'],
        ]);
        $this->assertTrue($result->isFailure());
        $this->assertStringContainsString('Missing connection address', $result->getMessage());
    }

    public function testHappyPathLibrariesWithConnectionReference(): void
    {
        $connections = $this->normalizer->normalizeConnections([
            'radarr_main' => ['type' => 'radarr', 'address' => 'localhost'],
        ])->getValue();

        $result = $this->normalizer->normalizeLibraries([
            [
                'id'    => 'movies',
                'name'  => 'Movies',
                'paths' => [
                    ['path' => $this->tempDir . '/movies', 'media_type' => 'movie', 'connection_id' => 'radarr_main'],
                ],
            ],
        ], $connections);

        $this->assertTrue($result->isSuccess());
        $libraries = $result->getValue();
        $this->assertCount(1, $libraries);
        $this->assertSame('movies', $libraries[0]->id);
        $this->assertCount(1, $libraries[0]->paths);
        $this->assertSame('radarr_main', $libraries[0]->paths[0]->connectionId);
    }

    public function testMediaTypeMustMatchConnectionType(): void
    {
        $connections = $this->normalizer->normalizeConnections([
            'radarr_main' => ['type' => 'radarr', 'address' => 'localhost'],
        ])->getValue();

        $result = $this->normalizer->normalizeLibraries([
            ['id' => 'x', 'name' => 'X', 'paths' => [
                ['path' => $this->tempDir . '/shows', 'media_type' => 'series', 'connection_id' => 'radarr_main'],
            ]],
        ], $connections);

        $this->assertTrue($result->isFailure());
        $this->assertStringContainsString(NameMark::fromStars('holds movies, so *Media Type* of'), $result->getMessage());
        $this->assertStringEndsWith('must be Movie.', $result->getMessage());
    }

    public function testUnknownConnectionReferenceFails(): void
    {
        $result = $this->normalizer->normalizeLibraries([
            ['id' => 'x', 'name' => 'X', 'paths' => [
                ['path' => $this->tempDir . '/movies', 'media_type' => 'movie', 'connection_id' => 'nope'],
            ]],
        ], []);

        $this->assertTrue($result->isFailure());
        $this->assertStringContainsString('Unknown connection_id', $result->getMessage());
    }

    /** A stored config.json that lost a connection loads, and its paths go on naming it. */
    public function testAStoredPathMayNameAConnectionTheFileLost(): void
    {
        $definitions = [
            ['id' => 'x', 'name' => 'X', 'paths' => [
                ['path' => $this->tempDir . '/shows', 'media_type' => 'series', 'connection_id' => 'Sonarr_Gone', 'media_servers' => ['plex_gone', 'sonarr_main']],
            ]],
        ];
        $any = $this->normalizer->normalizeLibraries($definitions, [], missingConnections: null);
        $this->assertTrue($any->isSuccess(), $any->getMessage());
        $path = $any->getValue()[0]->paths[0];
        $this->assertSame(['sonarr_gone', ['plex_gone', 'sonarr_main']], [$path->connectionId, $path->mediaServers]);
        $this->assertSame(['sonarr_gone', 'plex_gone', 'sonarr_main'], $any->getValue()[0]->connectionIds());

        $named = $this->normalizer->normalizeLibraries($definitions, [], missingConnections: ['sonarr_gone', 'sonarr_main']);
        $this->assertTrue($named->isFailure());
        $this->assertSame('Unknown media_servers entry "plex_gone" in library x', $named->getMessage(), 'Only the ids a stored path names are let through.');

        $connections = $this->normalizer->normalizeConnections(['sonarr_main' => ['type' => 'sonarr', 'address' => 'localhost']])->getValue();
        $present = $this->normalizer->normalizeLibraries($definitions, $connections, missingConnections: null);
        $this->assertTrue($present->isFailure());
        $this->assertStringContainsString('"sonarr_main" is not a media server', $present->getMessage(), 'A connection that is there is still checked.');
    }

    // Per-path media servers (media_servers)

    public function testMediaServersRoundTripAndAnEmptyListMeansNone(): void
    {
        $connections = $this->normalizer->normalizeConnections([
            'jf_main' => ['type' => 'jellyfin', 'address' => 'localhost', 'api_key' => 'k'],
        ])->getValue();

        $result = $this->normalizer->normalizeLibraries([
            ['id' => 'x', 'name' => 'X', 'paths' => [
                // Duplicate entry on purpose: the normalizer must dedupe, not fail.
                ['path' => $this->tempDir . '/movies', 'media_type' => 'movie', 'media_servers' => ['jf_main', 'jf_main']],
                ['path' => $this->tempDir . '/shows', 'media_type' => 'series', 'media_servers' => []],
            ]],
        ], $connections);

        $this->assertTrue($result->isSuccess());
        $paths = $result->getValue()[0]->paths;
        $this->assertSame(['jf_main'], $paths[0]->mediaServers);
        $this->assertSame([], $paths[1]->mediaServers, 'an empty list is None');
    }

    /**
     * A path without `media_servers` is one the boot migration could not migrate, and it reads
     * its retired keys as they read before. It is never None while it was Automatic, or every
     * server would stop syncing it until a restart.
     */
    public function testAnUnmigratedPathReadsItsRetiredKeys(): void
    {
        $connections = $this->normalizer->normalizeConnections([
            'plex_main'   => ['type' => 'plex', 'address' => 'localhost'],
            'jf_main'     => ['type' => 'jellyfin', 'address' => 'localhost', 'api_key' => 'k'],
            'sonarr_main' => ['type' => 'sonarr', 'address' => 'localhost', 'api_key' => 'k'],
        ])->getValue();

        $result = $this->normalizer->normalizeLibraries([
            ['id' => 'series', 'name' => 'Series', 'paths' => [
                ['path' => '/media/Series/Automatic', 'media_type' => 'series'],
                ['path' => '/media/Series/Listed', 'media_type' => 'series', 'media_server_connection_ids' => [' JF_main ', 'gone', 'sonarr_main']],
                ['path' => '/media/Series/Off', 'media_type' => 'series', 'media_servers_disabled' => true, 'media_server_connection_ids' => ['plex_main']],
            ]],
            ['id' => 'work', 'name' => 'Work', 'kind' => 'work_folder', 'paths' => [
                ['path' => '/work', 'media_type' => 'unknown'],
            ]],
        ], $connections);

        $this->assertTrue($result->isSuccess(), (string) $result->getMessage());
        $lists = [];
        foreach ($result->getValue() as $library) {
            foreach ($library->paths as $path) {
                $lists[$path->path] = $path->mediaServers;
            }
        }
        $this->assertSame([
            '/media/Series/Automatic' => ['plex_main', 'jf_main'],
            '/media/Series/Listed'    => ['jf_main'],
            '/media/Series/Off'       => [],
            '/work'                   => [],
        ], $lists);
    }

    public function testUnknownMediaServerBindingFails(): void
    {
        $result = $this->normalizer->normalizeLibraries([
            ['id' => 'x', 'name' => 'X', 'paths' => [
                ['path' => $this->tempDir . '/movies', 'media_type' => 'movie', 'media_servers' => ['nope']],
            ]],
        ], []);

        $this->assertTrue($result->isFailure());
        $this->assertStringContainsString('Unknown media_servers', $result->getMessage());
    }

    public function testServarrConnectionCannotBeBoundAsMediaServer(): void
    {
        $connections = $this->normalizer->normalizeConnections([
            'radarr_main' => ['type' => 'radarr', 'address' => 'localhost'],
        ])->getValue();

        $result = $this->normalizer->normalizeLibraries([
            ['id' => 'x', 'name' => 'X', 'paths' => [
                ['path' => $this->tempDir . '/movies', 'media_type' => 'movie', 'media_servers' => ['radarr_main']],
            ]],
        ], $connections);

        $this->assertTrue($result->isFailure());
        $this->assertStringContainsString('not a media server', $result->getMessage());
        $this->assertStringEndsWith('client[' . PathNormalizer::normalize($this->tempDir . '/movies') . ']', ReaderMessage::of($result, self::clientSpelling()));
    }

    /** A path spelled `client[...]`, as a speller for Client Paths spells it, so a test sees each path the message carries. */
    private static function clientSpelling(): \Closure
    {
        return static fn(string $path): string => 'client[' . $path . ']';
    }

    public function testOverlappingPathsAcrossLibrariesFails(): void
    {
        mkdir($this->tempDir . '/movies/sub', 0777, true);
        $result = $this->normalizer->normalizeLibraries([
            ['id' => 'a', 'name' => 'A', 'paths' => [['path' => $this->tempDir . '/movies', 'media_type' => 'movie']]],
            ['id' => 'b', 'name' => 'B', 'paths' => [['path' => $this->tempDir . '/movies/sub', 'media_type' => 'movie']]],
        ], []);
        @rmdir($this->tempDir . '/movies/sub');

        $this->assertTrue($result->isFailure());
        $this->assertSame(
            sprintf(
                'The path "%s" of the library "A" holds "%s", which is already a path of the library "B", and one library path cannot hold another.',
                PathNormalizer::forDisplay($this->tempDir . '/movies'),
                PathNormalizer::forDisplay($this->tempDir . '/movies/sub'),
            ),
            $result->getMessage(),
        );
    }

    public function testInvalidMediaTypeFails(): void
    {
        $result = $this->normalizer->normalizeLibraries([
            ['id' => 'a', 'name' => 'A', 'paths' => [['path' => $this->tempDir . '/movies', 'media_type' => 'bluray']]],
        ], []);
        $this->assertTrue($result->isFailure());
        $this->assertSame(
            'A path of library a has media_type "bluray", which may be movie, series, music, or unknown: ' . PathNormalizer::forDisplay($this->tempDir . '/movies'),
            $result->getMessage(),
        );
    }

    public function testRequirePathsExistRejectsMissingDirectory(): void
    {
        $result = $this->normalizer->normalizeLibraries([
            ['id' => 'a', 'name' => 'A', 'paths' => [['path' => $this->tempDir . '/does-not-exist', 'media_type' => 'movie']]],
        ], [], requirePathsExist: true);
        $this->assertTrue($result->isFailure());
        $this->assertStringContainsString('cannot use the path', $result->getMessage());
    }

    /** A missing Windows folder is named with backslashes, as the Libraries page shows it. */
    public function testAMissingWindowsFolderIsNamedAsTheLibrariesPageShowsIt(): void
    {
        $result = $this->normalizer->normalizeLibraries([
            ['id' => 'a', 'name' => 'A', 'paths' => [['path' => 'S:/no-such-folder-502/Foreign Shows', 'media_type' => 'series']]],
        ], [], requirePathsExist: true);

        $this->assertTrue($result->isFailure());
        $this->assertStringStartsWith('The library "A" cannot use the path "S:\\no-such-folder-502\\Foreign Shows". ', $result->getMessage());
    }

    /** A missing folder's message names its library by the name a person gave it, never by its key. */
    public function testAMissingFolderNamesItsLibraryByItsName(): void
    {
        $result = $this->normalizer->normalizeLibraries([
            ['config_key' => 'foreign-shows-q', 'name' => 'Foreign Shows Q', 'paths' => [['path' => $this->tempDir . '/No Such Folder', 'media_type' => 'series']]],
        ], [], requirePathsExist: true);

        $this->assertTrue($result->isFailure());
        $this->assertStringStartsWith(
            'The library "Foreign Shows Q" cannot use the path "' . PathNormalizer::forDisplay($this->tempDir . '/No Such Folder') . '". The folder does not exist, though the folder above it (',
            $result->getMessage(),
        );
        $this->assertStringNotContainsString('foreign-shows-q', $result->getMessage());
    }

    /**
     * A missing folder's message keeps its path and the folder above it apart from the words, so
     * the answer spells both, as the Libraries page shows a path through the mount map.
     */
    public function testAMissingFolderCarriesItsPathAndTheFolderAboveIt(): void
    {
        $missing = $this->tempDir . '/missing-506';
        $result = $this->normalizer->normalizeLibraries([
            ['id' => 'a', 'name' => 'A', 'paths' => [['path' => $missing, 'media_type' => 'series']]],
        ], [], requirePathsExist: true);

        $this->assertTrue($result->isFailure());
        $spelled = ReaderMessage::of($result, static fn(string $path): string => 'client[' . $path . ']');
        $this->assertStringStartsWith('The library "A" cannot use the path "client[' . PathNormalizer::normalize($missing) . ']". ', $spelled);
        $this->assertStringContainsString('the folder above it (client[' . PathNormalizer::normalize($this->tempDir) . ']) does.', $spelled);
    }

    /**
 * The escape hatch behind "Add anyway": a path this machine cannot open is not the
 * same claim as a path that is wrong. A NAS asleep right now, or a drive only the
     * user's own login session can see, is a real library. The save must not be a wall
     * in front of it.
 */
    public function testAnAcknowledgedPathIsAcceptedDespiteNotExisting(): void
    {
        $missing = $this->tempDir . '/does-not-exist';

        $result = $this->normalizer->normalizeLibraries([
            ['id' => 'a', 'name' => 'A', 'paths' => [['path' => $missing, 'media_type' => 'movie']]],
        ], [], requirePathsExist: true, acknowledgedPaths: [$missing]);

        $this->assertTrue($result->isSuccess());
    }

    /**
 * The exemption is per PATH, not a mode. Acknowledging one unreachable path must
 * not wave through the typo sitting next to it in the same save. That would turn a
 * deliberate override into a blanket "stop checking".
 */
    public function testAcknowledgingOnePathDoesNotExemptAnother(): void
    {
        $acknowledged = $this->tempDir . '/on-a-sleeping-nas';
        $typo = $this->tempDir . '/mvoies';

        $result = $this->normalizer->normalizeLibraries([
            ['id' => 'a', 'name' => 'A', 'paths' => [
                ['path' => $acknowledged, 'media_type' => 'movie'],
            ]],
            ['id' => 'b', 'name' => 'B', 'paths' => [
                ['path' => $typo, 'media_type' => 'movie'],
            ]],
        ], [], requirePathsExist: true, acknowledgedPaths: [$acknowledged]);

        $this->assertTrue($result->isFailure());
        $this->assertStringContainsString('mvoies', $result->getMessage());
    }

    /**
 * The acknowledgment travels back from the browser as the string the user was shown,
 * and a path is matched on filesystem identity. Which on Windows is case-insensitive.
 * Comparing bytes would silently refuse an override the user did give.
 */
    public function testAnAcknowledgmentMatchesTheSamePathSpelledDifferently(): void
    {
        $missing = $this->tempDir . '/Media/Anime';

        $result = $this->normalizer->normalizeLibraries([
            ['id' => 'a', 'name' => 'A', 'paths' => [['path' => $missing, 'media_type' => 'movie']]],
        ], [], requirePathsExist: true, acknowledgedPaths: [str_replace('/', DIRECTORY_SEPARATOR, $missing) . '/']);

        $this->assertTrue($result->isSuccess());
    }

    /** An empty acknowledgment is not a wildcard. It is the absence of one. */
    public function testAnEmptyAcknowledgmentExemptsNothing(): void
    {
        $result = $this->normalizer->normalizeLibraries([
            ['id' => 'a', 'name' => 'A', 'paths' => [['path' => $this->tempDir . '/nope', 'media_type' => 'movie']]],
        ], [], requirePathsExist: true, acknowledgedPaths: ['']);

        $this->assertTrue($result->isFailure());
        $this->assertStringContainsString('cannot use the path', $result->getMessage());
    }

    public function testConnectionConfigKeyAliasIsAccepted(): void
    {
        $connections = $this->normalizer->normalizeConnections([
            'radarr_main' => ['type' => 'radarr', 'address' => 'localhost'],
        ])->getValue();

        // The settings UI sends 'connection_config_key' rather than 'connection_id'.
        $result = $this->normalizer->normalizeLibraries([
            ['config_key' => 'movies', 'name' => 'Movies', 'paths' => [
                ['path' => $this->tempDir . '/movies', 'media_type' => 'movie', 'connection_config_key' => 'radarr_main'],
            ]],
        ], $connections);

        $this->assertTrue($result->isSuccess());
        $this->assertSame('radarr_main', $result->getValue()[0]->paths[0]->connectionId);
    }

    public function testSanitizeKeyLowercasesAndSlugs(): void
    {
        $this->assertSame('sonarr-main', ConfigNormalizer::sanitizeKey('  Sonarr Main!! '));
    }

    public function testNormalizeBaseUrlPath(): void
    {
        $this->assertSame('', ConfigNormalizer::normalizeBaseUrlPath('/'));
        $this->assertSame('/sonarr', ConfigNormalizer::normalizeBaseUrlPath('sonarr/'));
        $this->assertSame('/a/b', ConfigNormalizer::normalizeBaseUrlPath('\\a\\b'));
        // What 0.2 and 0.3 saved of `\sonarr` on Linux and macOS becomes right when it is read.
        $this->assertSame('/sonarr', ConfigNormalizer::normalizeBaseUrlPath('/\\sonarr'));
    }

    public function testNormalizeMountMapAbsentSectionYieldsEmptyMap(): void
    {
        $this->assertTrue(ConfigNormalizer::normalizeMountMap(null)->isEmpty());
    }

    public function testNormalizeMountMapPresentButEmptyYieldsEmptyMap(): void
    {
        $this->assertTrue(ConfigNormalizer::normalizeMountMap([])->isEmpty());
    }

    public function testNormalizeMountMapValidatesAndCanonicalises(): void
    {
        $map = ConfigNormalizer::normalizeMountMap([
            'Z:'  => '/srv/library/media/',   // upper-cased key + trailing slash
            'x:'  => str_replace('/', DIRECTORY_SEPARATOR, '/media/dl'), // the system's own slashes
            'zz:' => '/bad',                  // not a single-letter drive to dropped
            'y:'  => 'relative/path',         // not absolute to dropped
        ]);

        $this->assertSame([
            'Z:' => '/srv/library/media',
            'X:' => '/media/dl',
        ], $map->all());
    }

    public function testNormalizeMountMapUsesExplicitPosixClientRules(): void
    {
        $map = ConfigNormalizer::normalizeMountMap([
            '/mnt/media/' => 'D:\\Media\\',
            'Z:'          => '/not/a/posix/client/root',
        ], 'posix');

        $this->assertSame(['/mnt/media' => 'D:/Media'], $map->all());
        $this->assertSame('posix', $map->clientFilesystem()->value);
    }

    public function testInvalidClientFilesystemFallsBackToWindows(): void
    {
        $map = ConfigNormalizer::normalizeMountMap(['z:' => '/srv/media'], 'unknown');

        $this->assertSame(['Z:' => '/srv/media'], $map->all());
        $this->assertSame('windows', $map->clientFilesystem()->value);
    }


    // What a connection's optional keys mean when they are absent.

    // Every optional field on a connection carries a declared default, and none of them had a
    // test: eleven mutants sat on the seven `??` expressions alone. A `Coalesce` mutant swaps
    // the operands, so `$definition['name'] ?? $id` becomes `$id ?? $definition['name']` and the
    // explicit value is what disappears, which is why each field is asserted from both sides
    // below.


    /**
 * Kills the `TrueValue` at 139 (`enabled`), the `FalseValue` at 142 (`ssl`), and the
 * `Coalesce` at 137 (`name` falls back to the id).
 */
    public function testAConnectionsOmittedFieldsTakeTheirDeclaredDefaults(): void
    {
        $result = $this->normalizer->normalizeConnections([
            'radarr_main' => ['type' => 'radarr', 'address' => 'localhost'],
        ]);

        $this->assertTrue($result->isSuccess());
        $connection = $result->getValue()['radarr_main'];

        $this->assertSame('radarr_main', $connection->name, 'an omitted name falls back to the id');
        $this->assertTrue($connection->enabled, 'a connection is enabled unless it says otherwise');
        $this->assertFalse($connection->ssl);
        $this->assertSame('', $connection->baseUrl);
        $this->assertSame('', $connection->apiKey);
        $this->assertSame('', $connection->webUrl);
    }

    /** Media managers without a scan choice use their All Changes type default. */
    public function testAServarrConnectionWithoutAScanChoiceDefaultsToAll(): void
    {
        $result = $this->normalizer->normalizeConnections([
            'sonarr_main' => ['type' => 'sonarr', 'address' => 'localhost'],
        ]);

        $this->assertTrue($result->isSuccess());
        $this->assertSame(\App\Connections\Registry\ScanRequests::All, $result->getValue()['sonarr_main']->scanRequests);
    }

    /**
     * A TMDB or TheTVDB connection reads its Details to Keep, and a blank, unknown, or missing
     * choice is Standard. Only those types write the choice back.
     */
    public function testAProviderConnectionReadsItsDetailsToKeep(): void
    {
        $result = $this->normalizer->normalizeConnections([
            'tmdb'    => ['type' => 'themoviedb', 'details_kept' => 'detailed'],
            'tvdb'    => ['type' => 'thetvdb', 'details_kept' => ' Detailed '],
            'tmdb_2'  => ['type' => 'themoviedb', 'details_kept' => 'everything'],
            'tvdb_2'  => ['type' => 'thetvdb'],
            'sonarr'  => ['type' => 'sonarr', 'address' => 'localhost', 'details_kept' => 'detailed'],
        ]);

        $this->assertTrue($result->isSuccess());
        $connections = $result->getValue();
        $this->assertSame(DetailsKept::Detailed, $connections['tmdb']->detailsKept);
        $this->assertSame(DetailsKept::Detailed, $connections['tvdb']->detailsKept);
        $this->assertSame(DetailsKept::Standard, $connections['tmdb_2']->detailsKept);
        $this->assertSame(DetailsKept::Standard, $connections['tvdb_2']->detailsKept);
        $this->assertTrue($connections['tmdb']->keepsDetails());
        $this->assertFalse($connections['sonarr']->keepsDetails());
        $this->assertSame('detailed', $connections['tmdb']->toArray()['details_kept'] ?? null);
        $this->assertSame('standard', $connections['tvdb_2']->toArray()['details_kept'] ?? null);
        $this->assertArrayNotHasKey('details_kept', $connections['sonarr']->toArray());
    }

    /** A Plex connection sets folder times unless config.json turns it off, and no other type offers it. */
    public function testAPlexConnectionSetsFolderTimesUnlessTurnedOff(): void
    {
        $result = $this->normalizer->normalizeConnections([
            'plex'     => ['type' => 'plex', 'address' => 'plex', 'api_key' => 'k'],
            'plex_off' => ['type' => 'plex', 'address' => 'plex2', 'api_key' => 'k', 'folder_times' => false],
            'jf'       => ['type' => 'jellyfin', 'address' => 'jf', 'api_key' => 'k'],
        ]);

        $this->assertTrue($result->isSuccess());
        $connections = $result->getValue();
        $this->assertTrue($connections['plex']->setsFolderTimes());
        $this->assertFalse($connections['plex_off']->setsFolderTimes());
        $this->assertFalse($connections['plex_off']->toConfigArray()['folder_times'] ?? null);
        $this->assertFalse($connections['jf']->setsFolderTimes());
    }

    /** Media servers without a scan choice use their Off type default. */
    public function testAMediaServerConnectionWithoutAScanChoiceDefaultsToOff(): void
    {
        $result = $this->normalizer->normalizeConnections([
            'plex_main' => ['type' => 'plex', 'address' => 'localhost'],
        ]);

        $this->assertTrue($result->isSuccess());
        $this->assertSame(\App\Connections\Registry\ScanRequests::Off, $result->getValue()['plex_main']->scanRequests);
    }

    /** An explicit Off survives the media manager type default. */
    public function testAServarrConnectionKeepsAnExplicitOffChoice(): void
    {
        $result = $this->normalizer->normalizeConnections([
            'sonarr_main' => [
                'type'              => 'sonarr',
                'address'           => 'localhost',
                'scan_requests' => 'off',
            ],
        ]);

        $this->assertTrue($result->isSuccess());
        $this->assertSame(\App\Connections\Registry\ScanRequests::Off, $result->getValue()['sonarr_main']->scanRequests);
    }

    /** Every configured connection field survives normalization. */
    /** A Web URL becomes a link, so a file that holds another kind of address brings none. */
    #[DataProvider('webUrls')]
    public function testAWebUrlIsKeptOnlyWhenABrowserOpensItAsAPage(string $url, string $expected): void
    {
        $result = $this->normalizer->normalizeConnections([
            'radarr_main' => ['type' => 'radarr', 'address' => 'localhost', 'web_url' => $url],
        ]);

        self::assertTrue($result->isSuccess());
        self::assertSame($expected, $result->getValue()['radarr_main']->webUrl);
    }

    /** @return array<string, array{string, string}> */
    public static function webUrls(): array
    {
        return [
            'https'                       => ['https://radarr.example/radarr', 'https://radarr.example/radarr'],
            'http in capitals'            => ['HTTP://radarr.example', 'HTTP://radarr.example'],
            'no scheme'                   => ['radarr.example', 'radarr.example'],
            'a host and a port'           => ['nas.lan:7878/radarr', 'nas.lan:7878/radarr'],
            'script'                      => ['javascript:alert(1)', ''],
            'script with a tab'           => ["java\tscript:alert(1)", ''],
            'script with a leading space' => [' javascript:alert(1)', ''],
            'script that looks like a port' => ['javascript:1+alert(1)', ''],
            'data'                        => ['data:text/html,x', ''],
            'a file'                      => ['file:///etc/passwd', ''],
        ];
    }

    public function testEveryOptionalConnectionFieldKeepsAnExplicitValue(): void
    {
        $result = $this->normalizer->normalizeConnections([
            'radarr_main' => [
                'type'              => 'radarr',
                'address'           => 'localhost',
                'name'              => 'Radarr (4K)',
                'enabled'           => false,
                'ssl'               => true,
                'base_url'          => 'radarr',
                'api_key'           => 'abc123',
                'web_url'           => 'https://radarr.example',
                'scan_requests' => 'app',
            ],
        ]);

        $this->assertTrue($result->isSuccess());
        $connection = $result->getValue()['radarr_main'];

        $this->assertSame('Radarr (4K)', $connection->name);
        $this->assertFalse($connection->enabled);
        $this->assertTrue($connection->ssl);
        $this->assertSame('/radarr', $connection->baseUrl);
        $this->assertSame('abc123', $connection->apiKey);
        $this->assertSame('https://radarr.example', $connection->webUrl);
        $this->assertSame(\App\Connections\Registry\ScanRequests::App, $connection->scanRequests);
    }

    /**
 * A config.json hand-edited with stray whitespace still resolves. Kills
 * `107:UnwrapTrim` + `107:UnwrapStrToLower` (the type), `119:UnwrapTrim` (the
 * address) and `144`/`145:UnwrapTrim` (the api key and web URL). An untrimmed type
 * fails the allowlist outright, while an untrimmed api key is simply wrong forever.
 */
    public function testConnectionFieldsAreTrimmedAndTheTypeIsCaseFolded(): void
    {
        $result = $this->normalizer->normalizeConnections([
            'radarr_main' => [
                'type'    => '  RADARR  ',
                'address' => '  localhost  ',
                'api_key' => '  abc123  ',
                'web_url' => '  https://radarr.example  ',
            ],
        ]);

        $this->assertTrue($result->isSuccess(), (string) $result->getMessage());
        $connection = $result->getValue()['radarr_main'];

        $this->assertSame('radarr', $connection->type);
        $this->assertSame('localhost', $connection->address);
        $this->assertSame('abc123', $connection->apiKey);
        $this->assertSame('https://radarr.example', $connection->webUrl);
    }

    /**
 * The port range is inclusive at both ends. Kills `131:LessThan` (`< 1` to `<= 1`,
 * which refuses port 1) and `131:GreaterThan` (`> 65535` to `>= 65535`, which refuses
 * the top of the range). The edges are the only values that separate them.
 */
    public function testThePortBoundsAreInclusiveAtBothEnds(): void
    {
        foreach ([1, 65535] as $port) {
            $result = $this->normalizer->normalizeConnections([
                'radarr_main' => ['type' => 'radarr', 'address' => 'localhost', 'port' => $port],
            ]);
            $this->assertTrue($result->isSuccess(), "port {$port} must be accepted");
            $this->assertSame($port, $result->getValue()['radarr_main']->port);
        }

        $tooHigh = $this->normalizer->normalizeConnections([
            'radarr_main' => ['type' => 'radarr', 'address' => 'localhost', 'port' => 65536],
        ]);
        $this->assertTrue($tooHigh->isFailure(), 'port 65536 is out of range');
    }

    /**
 * The client filesystem is trimmed and case-folded before the enum lookup. Kills
 * `57:UnwrapTrim` and `57:UnwrapStrToLower`, both of which drop the value onto the
 * Windows fallback. Which is what {@see testInvalidClientFilesystemFallsBackToWindows}
 * already asserts for genuinely invalid input, so neither mutant showed there.
 */
    public function testTheClientFilesystemIsTrimmedAndCaseFolded(): void
    {
        $map = ConfigNormalizer::normalizeMountMap(['/mnt/media' => 'D:/Media'], '  POSIX  ');

        $this->assertSame('posix', $map->clientFilesystem()->value);
        $this->assertSame(['/mnt/media' => 'D:/Media'], $map->all());
    }

    /**
 * A mount entry the filesystem rejects is skipped, not fatal to the entries after it.
 * Kills `70:Continue_` (a bad prefix) and `75:Continue_` (a relative mount path),
 * both of which become `break` and drop every later mount on the floor.
 */
    public function testABadMountEntryIsSkippedWithoutDroppingTheOnesAfterIt(): void
    {
        $map = ConfigNormalizer::normalizeMountMap([
            '/not/a/windows/root' => 'D:/First',   // rejected prefix to line 70
            'Y:'                  => 'relative',   // rejected mount to line 75
            'Z:'                  => 'D:/Media',   // must still land
        ], 'windows');

        $this->assertSame(['Z:' => 'D:/Media'], $map->all());
    }

    // Path mappings: skipping an entry must not end the list

    /**
 * Kills `195:Continue_` (a non-array entry) and `199:Continue_` (an entry missing
 * either half). As `break`, each discards every mapping declared after it.
 */
    public function testABadPathMappingIsSkippedWithoutDroppingTheOnesAfterIt(): void
    {
        $mappings = ConfigNormalizer::normalizePathMappings([
            'not-an-array',
            ['remote' => '/remote/a', 'local' => ''],
            ['remote' => '/remote/b', 'local' => 'D:/local/b'],
        ]);

        $this->assertSame([['remote' => '/remote/b', 'local' => 'D:/local/b']], $mappings);
    }

    // Libraries

    /**
 * A library with no name borrows its id, and one with a name keeps it. Kills
 * `246:Identical` (`$name === ''` to `!==`), which inverts the rule so that a named
 * library is renamed to its id and an unnamed one keeps its empty name.
 */
    public function testALibraryWithoutANameBorrowsItsIdAndOneWithANameKeepsIt(): void
    {
        $result = $this->normalizer->normalizeLibraries([
            ['config_key' => 'movies', 'paths' => []],
            ['config_key' => 'shows', 'name' => 'TV Shows', 'paths' => []],
        ], []);

        $this->assertTrue($result->isSuccess());
        $libraries = $result->getValue();
        $this->assertSame('movies', $libraries[0]->name);
        $this->assertSame('TV Shows', $libraries[1]->name);
    }

    /**
 * The description defaults to empty and is trimmed. Kills `256:Coalesce` (the swap
 * pins it to `''`) and `256:UnwrapTrim`.
 */
    public function testALibraryDescriptionDefaultsToEmptyAndIsTrimmed(): void
    {
        $result = $this->normalizer->normalizeLibraries([
            ['config_key' => 'movies', 'paths' => []],
            ['config_key' => 'shows', 'description' => '  Everything else  ', 'paths' => []],
        ], []);

        $this->assertTrue($result->isSuccess());
        $libraries = $result->getValue();
        $this->assertSame('', $libraries[0]->description);
        $this->assertSame('Everything else', $libraries[1]->description);
    }

    /** A library names the view the Media page switches to, and a value it does not know reads as Last Used. */
    public function testALibraryReadsItsDefaultViewAndFallsBackToLastUsed(): void
    {
        $result = $this->normalizer->normalizeLibraries([
            ['config_key' => 'movies', 'default_view' => 'flat', 'paths' => []],
            ['config_key' => 'shows', 'default_view' => 'titles', 'paths' => []],
            ['config_key' => 'music', 'paths' => []],
        ], []);

        $this->assertTrue($result->isSuccess());
        $this->assertSame(
            [LibraryDefaultView::Flat, LibraryDefaultView::LastUsed, LibraryDefaultView::LastUsed],
            array_map(static fn(Library $library): LibraryDefaultView => $library->defaultView, $result->getValue()),
        );
    }

    /** NFO files are read only where a path says so, and a save keeps it. */
    public function testReadNfoIsOffUnlessAPathTurnsItOn(): void
    {
        $result = $this->normalizer->normalizeLibraries([
            ['config_key' => 'movies', 'paths' => [
                ['path' => $this->tempDir . '/absent', 'media_type' => 'movie'],
                ['path' => $this->tempDir . '/on', 'media_type' => 'movie', 'read_nfo' => true],
                ['path' => $this->tempDir . '/off', 'media_type' => 'movie', 'read_nfo' => false],
            ]],
        ], []);

        $this->assertTrue($result->isSuccess(), (string) $result->getMessage());
        $paths = $result->getValue()[0]->paths;
        $this->assertSame([false, true, false], array_map(static fn(LibraryPath $path): bool => $path->readsNfo(), $paths));
        $this->assertTrue($paths[1]->toConfigArray()['read_nfo']);
    }

    /**
     * A path's metadata choices are kept as they are written, in the spelling a provider takes, and a value
     * that names nothing reads as none. A config.json from before the keys reads as no choice.
     */
    public function testMetadataChoicesAreKeptAndAnUnknownValueReadsAsNone(): void
    {
        $chosen = static fn(array $keys): array => ['media_type' => 'series', ...$keys];
        $result = $this->normalizer->normalizeLibraries([
            ['config_key' => 'tv', 'paths' => [
                ['path' => $this->tempDir . '/absent', ...$chosen([])],
                ['path' => $this->tempDir . '/chosen', ...$chosen(['metadata_source' => 'TheMovieDB', 'provider_language' => 'ES-mx', 'certification_country' => 'mx', 'use_original_title' => true])],
                ['path' => $this->tempDir . '/wrong', ...$chosen(['metadata_source' => 'nowhere', 'provider_language' => 'Spanish', 'certification_country' => 'Mexico', 'use_original_title' => false])],
            ]],
        ], []);

        $this->assertTrue($result->isSuccess(), (string) $result->getMessage());
        $this->assertSame(
            [['', '', '', null], ['themoviedb', 'es-MX', 'MX', true], ['', '', '', false]],
            array_map(static fn(LibraryPath $path): array => [$path->metadataSource, $path->providerLanguage, $path->certificationCountry, $path->useOriginalTitle], $result->getValue()[0]->paths),
        );
    }

    /**
     * `episode_notations` is strict unless a path spells `extended`, and anything it does not
     * recognize is strict too.
     *
     * The direction of the fallback is the point. A typo, a truncated value or a key from a
     * future version must not switch a library into reading notations that write an episode
     * number the name does not carry. Turning it on has to be deliberate and spelled right.
     */
    public function testEpisodeNotationsDefaultsToStrictAndOnlyExtendedTurnsItOn(): void
    {
        $result = $this->normalizer->normalizeLibraries([
            ['config_key' => 'shows', 'paths' => [
                ['path' => $this->tempDir . '/absent', 'media_type' => 'series'],
                ['path' => $this->tempDir . '/extended', 'media_type' => 'series', 'episode_notations' => 'extended'],
                ['path' => $this->tempDir . '/shouty', 'media_type' => 'series', 'episode_notations' => '  EXTENDED '],
                ['path' => $this->tempDir . '/typo', 'media_type' => 'series', 'episode_notations' => 'extedned'],
                ['path' => $this->tempDir . '/empty', 'media_type' => 'series', 'episode_notations' => ''],
                ['path' => $this->tempDir . '/strict', 'media_type' => 'series', 'episode_notations' => 'strict'],
            ]],
        ], []);

        $this->assertTrue($result->isSuccess(), (string) $result->getMessage());
        $paths = $result->getValue()[0]->paths;

        $this->assertSame('strict', $paths[0]->episodeNotations, 'absent means strict');
        $this->assertSame('extended', $paths[1]->episodeNotations);
        $this->assertSame('extended', $paths[2]->episodeNotations, 'case and padding do not decide');
        $this->assertSame('strict', $paths[3]->episodeNotations, 'a typo must not turn it on');
        $this->assertSame('strict', $paths[4]->episodeNotations);
        $this->assertSame('strict', $paths[5]->episodeNotations);

        // It survives the round trip to config.json, or a save would silently reset it.
        $this->assertSame('extended', $paths[1]->toConfigArray()['episode_notations']);
    }

    /**
 * `title_depth` defaults to 1 and is clamped up to 1. Kills `367:Coalesce` (an
 * explicit depth is discarded), `367:IncrementInteger` on the `max()` floor (which
 * makes the minimum 2) and `367:DecrementInteger` on it (which lets 0 through).
 */
    public function testTitleDepthDefaultsToOneAndNeverDropsBelowIt(): void
    {
        $result = $this->normalizer->normalizeLibraries([
            ['config_key' => 'movies', 'paths' => [
                ['path' => $this->tempDir . '/movies', 'media_type' => 'movie'],
                ['path' => $this->tempDir . '/shows', 'media_type' => 'movie', 'title_depth' => 0],
            ]],
        ], []);

        $this->assertTrue($result->isSuccess(), (string) $result->getMessage());
        $paths = $result->getValue()[0]->paths;
        $this->assertSame(1, $paths[0]->titleDepth, 'absent means 1');
        $this->assertSame(1, $paths[1]->titleDepth, '0 is clamped up to 1');

        // Separate call: a deeper path under the same root would trip the overlap check.
        $deep = $this->normalizer->normalizeLibraries([
            ['config_key' => 'deep', 'paths' => [
                ['path' => $this->tempDir . '/movies', 'media_type' => 'movie', 'title_depth' => 5],
            ]],
        ], []);

        $this->assertTrue($deep->isSuccess(), (string) $deep->getMessage());
        $this->assertSame(5, $deep->getValue()[0]->paths[0]->titleDepth, 'an explicit depth is kept');
    }

    /**
 * `inotify_enabled` is off unless asked for, and on when it is. Kills
 * `369:FalseValue` and `369:Coalesce`.
 */
    public function testInotifyIsOffByDefaultAndOnWhenDeclared(): void
    {
        $result = $this->normalizer->normalizeLibraries([
            ['config_key' => 'movies', 'paths' => [
                ['path' => $this->tempDir . '/movies', 'media_type' => 'movie'],
                ['path' => $this->tempDir . '/shows', 'media_type' => 'movie', 'inotify_enabled' => true],
            ]],
        ], []);

        $this->assertTrue($result->isSuccess());
        $paths = $result->getValue()[0]->paths;
        $this->assertFalse($paths[0]->inotifyEnabled);
        $this->assertTrue($paths[1]->inotifyEnabled);
    }

    /** The retired opt-out flag is no longer read, so it cannot hide a checked server. */
    public function testTheRetiredOptOutFlagIsIgnored(): void
    {
        $connections = $this->normalizer->normalizeConnections([
            'plex_main' => ['type' => 'plex', 'address' => 'localhost'],
        ])->getValue();

        $result = $this->normalizer->normalizeLibraries([
            ['config_key' => 'movies', 'paths' => [
                ['path' => $this->tempDir . '/movies', 'media_type' => 'movie', 'media_servers_disabled' => true, 'media_servers' => ['plex_main']],
            ]],
        ], $connections);

        $this->assertTrue($result->isSuccess(), (string) $result->getMessage());
        $this->assertSame(['plex_main'], $result->getValue()[0]->paths[0]->mediaServers);
    }

    /**
 * A library path is trimmed before it is normalized, and the media type is trimmed
 * and case-folded. Kills `442:UnwrapTrim` (a leading space survives into the stored
 * path, which is the silent-prefix-miss shape) and `451:UnwrapTrim` +
 * `451:UnwrapStrToLower` (` MOVIE ` would fail the allowlist outright).
 */
    public function testALibraryPathIsTrimmedAndTheMediaTypeIsCaseFolded(): void
    {
        $result = $this->normalizer->normalizeLibraries([
            ['config_key' => 'movies', 'paths' => [
                ['path' => '  ' . $this->tempDir . '/movies  ', 'media_type' => '  MOVIE  '],
            ]],
        ], []);

        $this->assertTrue($result->isSuccess(), (string) $result->getMessage());
        $path = $result->getValue()[0]->paths[0];
        $this->assertSame(PathNormalizer::normalize($this->tempDir . '/movies'), $path->path);
        $this->assertSame('movie', $path->mediaType);
    }

    /**
 * A path may be bound to a connection that is not a Servarr at all. A media server
 * has no expected media type, so the cross-check is skipped rather than applied.
 * Kills `323:NullSafePropertyCall`: without the `?->` the null meta is dereferenced
 * and the normalizer fatals on a perfectly legal document.
 */
    public function testAPathBoundToANonServarrConnectionSkipsTheMediaTypeCrossCheck(): void
    {
        $connections = $this->normalizer->normalizeConnections([
            'plex_main' => ['type' => 'plex', 'address' => 'localhost'],
        ])->getValue();

        $result = $this->normalizer->normalizeLibraries([
            ['config_key' => 'movies', 'paths' => [
                ['path' => $this->tempDir . '/movies', 'media_type' => 'series', 'connection_id' => 'plex_main'],
            ]],
        ], $connections);

        $this->assertTrue($result->isSuccess(), (string) $result->getMessage());
        $this->assertSame('plex_main', $result->getValue()[0]->paths[0]->connectionId);
    }

    /**
 * The overlap check compares every pair, not just adjacent ones. Kills
 * `418:Continue_`: as `break`, the inner loop abandons the row at its first
 * non-overlapping partner, so an overlap between the first and third paths goes
 * unreported.
 */
    public function testAnOverlapIsFoundBetweenNonAdjacentPathsToo(): void
    {
        mkdir($this->tempDir . '/movies/sub', 0777, true);

        try {
            $result = $this->normalizer->normalizeLibraries([
                ['config_key' => 'a', 'paths' => [['path' => $this->tempDir . '/movies', 'media_type' => 'movie']]],
                ['config_key' => 'b', 'paths' => [['path' => $this->tempDir . '/shows', 'media_type' => 'movie']]],
                ['config_key' => 'c', 'paths' => [['path' => $this->tempDir . '/movies/sub', 'media_type' => 'movie']]],
            ], []);

            $this->assertTrue($result->isFailure(), 'the first and third paths overlap');
            $this->assertStringEndsWith('which is already a path of the library "c", and one library path cannot hold another.', (string) $result->getMessage());
        } finally {
            @rmdir($this->tempDir . '/movies/sub');
        }
    }

    /**
 * `normalizeBaseUrlPath()` treats a whitespace-only value as empty. Kills
 * `476:UnwrapTrim`. Untrimmed, `' '` is neither `''` nor `'/'`, so it comes back as
 * the nonsense path `'/'` with the spaces still inside it.
 */
    public function testAWhitespaceOnlyBaseUrlPathIsEmpty(): void
    {
        $this->assertSame('', ConfigNormalizer::normalizeBaseUrlPath('   '));
        $this->assertSame('', ConfigNormalizer::normalizeBaseUrlPath(' / '));
    }

    /**
 * A repeated mapping is skipped, and the list carries on. Kills `199:Continue_`,
 * which as `break` throws away every mapping declared after the first duplicate.
 */
    public function testADuplicatePathMappingIsSkippedWithoutDroppingTheOnesAfterIt(): void
    {
        $mappings = ConfigNormalizer::normalizePathMappings([
            ['remote' => '/remote/a', 'local' => 'D:/local/a'],
            ['remote' => '/remote/a', 'local' => 'D:/local/a'],
            ['remote' => '/remote/b', 'local' => 'D:/local/b'],
        ]);

        $this->assertSame([
            ['remote' => '/remote/a', 'local' => 'D:/local/a'],
            ['remote' => '/remote/b', 'local' => 'D:/local/b'],
        ], $mappings);
    }

    /**
 * Boot-time loading does NOT require a library path to exist. That check belongs to
 * `DirectoryValidator`, and `$requirePathsExist` defaults to false so a machine with
 * an unplugged drive still boots. Kills `226:FalseValue`, which flips the default and
 * turns every boot on a temporarily-missing path into a refusal.
 */
    public function testLoadingDoesNotRequireLibraryPathsToExistByDefault(): void
    {
        $result = $this->normalizer->normalizeLibraries([
            ['config_key' => 'movies', 'paths' => [
                ['path' => $this->tempDir . '/not-plugged-in', 'media_type' => 'movie'],
            ]],
        ], []);

        $this->assertTrue($result->isSuccess(), (string) $result->getMessage());
    }

    /**
 * A library id falls back through `config_key` to `id` to the name, and the name it
 * falls back to is the trimmed one. Kills `239:Coalesce` (both swaps, each of which
 * pins the id to the wrong source) and `238:UnwrapTrim` (an untrimmed name is stored
 * on the model with its whitespace intact).
 */
    public function testTheLibraryIdFallsBackThroughConfigKeyThenIdThenTheTrimmedName(): void
    {
        $result = $this->normalizer->normalizeLibraries([
            ['config_key' => 'from-config-key', 'id' => 'from-id', 'name' => 'From Name', 'paths' => []],
            ['id' => 'from-id-only', 'name' => 'From Name', 'paths' => []],
            ['name' => '  From Name Only  ', 'paths' => []],
        ], []);

        $this->assertTrue($result->isSuccess(), (string) $result->getMessage());
        $libraries = $result->getValue();
        $this->assertSame('from-config-key', $libraries[0]->id);
        $this->assertSame('from-id-only', $libraries[1]->id);
        $this->assertSame('from-name-only', $libraries[2]->id);
        $this->assertSame('From Name Only', $libraries[2]->name, 'the name is stored trimmed');
    }

    /**
 * The path's connection reference falls back from `connection_config_key` to
 * `connection_id`, and is trimmed. Kills `317:Coalesce` (the swap pins it to the
 * legacy key) and `317:UnwrapTrim` (an untrimmed reference is sanitized into a
 * different key and then fails the lookup).
 */
    public function testTheConnectionReferenceFallsBackToTheLegacyKeyAndIsTrimmed(): void
    {
        $connections = $this->normalizer->normalizeConnections([
            'radarr_main' => ['type' => 'radarr', 'address' => 'localhost'],
            'radarr_alt'  => ['type' => 'radarr', 'address' => 'localhost'],
        ])->getValue();

        $result = $this->normalizer->normalizeLibraries([
            ['config_key' => 'a', 'paths' => [
                // Both keys present: the modern one wins.
                ['path' => $this->tempDir . '/movies', 'media_type' => 'movie',
                    'connection_config_key' => 'radarr_main', 'connection_id' => 'radarr_alt'],
            ]],
            ['config_key' => 'b', 'paths' => [
                // Only the legacy key, and padded.
                ['path' => $this->tempDir . '/shows', 'media_type' => 'movie', 'connection_id' => '  radarr_alt  '],
            ]],
        ], $connections);

        $this->assertTrue($result->isSuccess(), (string) $result->getMessage());
        $libraries = $result->getValue();
        $this->assertSame('radarr_main', $libraries[0]->paths[0]->connectionId);
        $this->assertSame('radarr_alt', $libraries[1]->paths[0]->connectionId);
    }

    /**
 * A media-server binding is trimmed before it is looked up. Kills `335:UnwrapTrim`:
 * untrimmed, `' plex_main '` sanitizes to a key no connection has and the document
 * is refused as naming an unknown media server.
 */
    public function testAMediaServerBindingIsTrimmedBeforeItIsResolved(): void
    {
        $connections = $this->normalizer->normalizeConnections([
            'plex_main' => ['type' => 'plex', 'address' => 'localhost'],
        ])->getValue();

        $result = $this->normalizer->normalizeLibraries([
            ['config_key' => 'movies', 'paths' => [
                ['path' => $this->tempDir . '/movies', 'media_type' => 'movie',
                    'media_servers' => ['  plex_main  ']],
            ]],
        ], $connections);

        $this->assertTrue($result->isSuccess(), (string) $result->getMessage());
        $this->assertSame(['plex_main'], $result->getValue()[0]->paths[0]->mediaServers);
    }

    /**
 * Two paths that differ only in case are the same path, and are reported as a
 * duplicate rather than as an overlap. Kills `359:UnwrapStrToLower`: without the
 * fold the dedupe misses, and the pair falls through to the *overlap* check instead.
 * Still a failure, but the wrong diagnosis, which is why the message is asserted.
 */
    public function testTwoPathsDifferingOnlyInCaseAreOneDuplicatePath(): void
    {
        $result = $this->normalizer->normalizeLibraries([
            ['config_key' => 'movies', 'paths' => [
                ['path' => $this->tempDir . '/movies', 'media_type' => 'movie'],
                ['path' => $this->tempDir . '/MOVIES', 'media_type' => 'movie'],
            ]],
        ], []);

        $this->assertTrue($result->isFailure());
        $this->assertSame(
            sprintf(
                'The path "client[%s]" of the library "movies" differs only by case from "client[%s]", which is already a path of the library "movies", and Tabularr reads two paths that differ only by case as one folder.',
                PathNormalizer::normalize($this->tempDir . '/MOVIES'),
                PathNormalizer::normalize($this->tempDir . '/movies'),
            ),
            ReaderMessage::of($result, self::clientSpelling()),
        );
    }

    /**
 * A whitespace-only reference is *absent*, not a key to look up.
 *
 * `sanitizeKey()` trims too, so for any real value the trim at 317/335 is redundant.
 * The round-3 double-normalization shape. The one input that separates them is blank
 * space: trimmed it becomes `''` and takes the "no reference" branch, untrimmed it
 * survives the emptiness test, sanitizes to `''`, and is then refused as naming a
 * connection that does not exist. Kills `317:UnwrapTrim` and `335:UnwrapTrim`.
 */
    public function testAWhitespaceOnlyConnectionReferenceCountsAsAbsent(): void
    {
        $connections = $this->normalizer->normalizeConnections([
            'plex_main' => ['type' => 'plex', 'address' => 'localhost'],
        ])->getValue();

        $result = $this->normalizer->normalizeLibraries([
            ['config_key' => 'movies', 'paths' => [
                [
                    'path'          => $this->tempDir . '/movies',
                    'media_type'    => 'movie',
                    'connection_id' => '   ',
                    'media_servers' => ['   '],
                ],
            ]],
        ], $connections);

        $this->assertTrue($result->isSuccess(), (string) $result->getMessage());
        $path = $result->getValue()[0]->paths[0];
        $this->assertNull($path->connectionId);
        $this->assertSame([], $path->mediaServers);
    }

    /** An entry with no kind is a library, and `work_folder` in any case is a work folder. */
    public function testAnEntryWithNoKindIsALibraryAndAWorkFolderReadsAsOne(): void
    {
        $result = $this->normalizer->normalizeLibraries([
            ['config_key' => 'movies', 'paths' => [['path' => $this->tempDir . '/movies']]],
            ['config_key' => 'plain', 'kind' => '', 'paths' => []],
            ['config_key' => 'shows', 'kind' => ' Work_Folder ', 'paths' => [['path' => $this->tempDir . '/shows']]],
        ], []);

        $this->assertTrue($result->isSuccess(), $result->getMessage());
        $libraries = $result->getValue();
        $this->assertSame(LibraryKind::Library, $libraries[0]->kind);
        $this->assertSame(LibraryKind::Library, $libraries[1]->kind);
        $this->assertSame(LibraryKind::WorkFolder, $libraries[2]->kind);
    }

    /** A kind the app does not know is refused rather than read as a library, which scans. */
    public function testAnUnknownKindIsRefused(): void
    {
        $result = $this->normalizer->normalizeLibraries([
            ['config_key' => 'shows', 'kind' => 'workfolder', 'paths' => [['path' => $this->tempDir . '/shows']]],
        ], []);

        $this->assertTrue($result->isFailure());
        $this->assertSame('Invalid kind "workfolder" for library shows.', $result->getMessage());
    }

    /** A work folder is the one folder a task was pointed at, so none or two paths is refused. */
    public function testAWorkFolderHasExactlyOnePath(): void
    {
        foreach ([[], [['path' => $this->tempDir . '/movies'], ['path' => $this->tempDir . '/shows']]] as $paths) {
            $result = $this->normalizer->normalizeLibraries([
                ['config_key' => 'downloads', 'kind' => 'work_folder', 'paths' => $paths],
            ], []);

            $this->assertTrue($result->isFailure(), count($paths) . ' paths');
            $this->assertSame('The work folder downloads must have exactly one path.', $result->getMessage());
        }
    }

    /** A library that contains, sits inside or equals a work folder is refused, naming the work folder. */
    public function testALibraryOverlappingAWorkFolderNamesTheWorkFolder(): void
    {
        mkdir($this->tempDir . '/movies/sub');
        try {
            // Paths compare case-folded on every host. On a case-insensitive filesystem two
            // spellings are one folder, and on a case-sensitive one they are two.
            $caseOnly = DIRECTORY_SEPARATOR === '\\' ? 'is' : 'differs only by case from';
            $cases = [
                ['contains', $this->tempDir . '/movies', $this->tempDir . '/movies/sub'],
                ['is inside', $this->tempDir . '/movies/sub', $this->tempDir . '/movies'],
                ['is', $this->tempDir . '/movies', $this->tempDir . '/movies'],
                [$caseOnly, $this->tempDir . '/movies', $this->tempDir . '/MOVIES'],
            ];
            foreach ($cases as [$relation, $libraryPath, $workFolderPath]) {
                // The work folder comes first, so the refusal does not depend on the order.
                $result = $this->normalizer->normalizeLibraries([
                    ['config_key' => 'downloads', 'name' => 'Downloads', 'kind' => 'work_folder', 'paths' => [['path' => $workFolderPath]]],
                    ['config_key' => 'films', 'name' => 'Films', 'paths' => [['path' => $libraryPath, 'media_type' => 'movie']]],
                ], []);

                $this->assertTrue($result->isFailure(), $relation);
                $this->assertSame(
                    sprintf(
                        'The path "client[%s]" (Films) %s the work folder "Downloads" at "client[%s]". Remove the work folder first.',
                        PathNormalizer::normalize($libraryPath),
                        $relation,
                        PathNormalizer::normalize($workFolderPath),
                    ),
                    ReaderMessage::of($result, self::clientSpelling()),
                    $relation,
                );
            }
        } finally {
            @rmdir($this->tempDir . '/movies/sub');
        }
    }

    public function testPathMappingIdentityKeepsBothHalvesAndTheirBoundary(): void
    {
        self::assertSame([
            ['remote' => '/a', 'local' => '/bc'],
            ['remote' => '/ab', 'local' => '/c'],
            ['remote' => '/different', 'local' => '/bc'],
        ], ConfigNormalizer::normalizePathMappings([
            ['remote' => '/a', 'local' => '/bc'],
            ['remote' => '/ab', 'local' => '/c'],
            ['remote' => '/different', 'local' => '/bc'],
        ]));
    }

    public function testAnEmptyMediaServerIdDoesNotDiscardTheFollowingBinding(): void
    {
        $connections = $this->normalizer->normalizeConnections([
            'jf' => ['type' => 'jellyfin', 'address' => 'localhost'],
        ]);
        self::assertTrue($connections->isSuccess());
        $result = $this->normalizer->normalizeLibraries([
            ['id' => 'films', 'paths' => [[
                'path' => $this->tempDir . '/movies',
                'media_servers' => [' ', 'jf'],
            ]]],
        ], $connections->getValue());

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['jf'], $result->getValue()[0]->paths[0]->mediaServers);
    }

    public function testAnOverlapNamesTheWorkFolderWhenItIsTheSecondEntry(): void
    {
        $path = $this->tempDir . '/movies';
        $result = $this->normalizer->normalizeLibraries([
            ['id' => 'films', 'name' => 'Films', 'paths' => [['path' => $path]]],
            ['id' => 'work', 'name' => 'Work', 'kind' => 'work_folder', 'paths' => [['path' => $path]]],
        ], []);

        self::assertTrue($result->isFailure());
        self::assertSame(
            sprintf('The path "%s" (Films) is the work folder "Work" at "%s". Remove the work folder first.', PathNormalizer::forDisplay($path), PathNormalizer::forDisplay($path)),
            $result->getMessage(),
        );
    }

    /** Both plan examples load, and an absent key is no exceptions. */
    public function testTitleFolderExceptionsLoadAndAnAbsentKeyIsNone(): void
    {
        $result = $this->normalizer->normalizeLibraries([
            ['config_key' => 'tv', 'paths' => [
                ['path' => $this->tempDir . '/shows', 'media_type' => 'series', 'title_depth' => 1, 'title_folder_exceptions' => [
                    ['folder' => 'Kids', 'title_depth' => 1],
                    ['folder' => 'Collections', 'title_depth' => '2'],
                ]],
                ['path' => $this->tempDir . '/movies', 'media_type' => 'movie'],
            ]],
        ], []);

        $this->assertTrue($result->isSuccess(), (string) $result->getMessage());
        $paths = $result->getValue()[0]->paths;
        $this->assertSame(
            [['folder' => 'Kids', 'title_depth' => 1], ['folder' => 'Collections', 'title_depth' => 2]],
            $paths[0]->toConfigArray()['title_folder_exceptions'],
        );
        $this->assertSame([], $paths[1]->titleFolderExceptions);
    }

    /** An entry equal to what the path's own depth gives is dropped, so only real exceptions stay. */
    public function testATitleFolderExceptionEqualToThePathDepthIsDropped(): void
    {
        $result = $this->exceptionsOf([
            ['folder' => 'Same', 'title_depth' => 1],
            ['folder' => 'Kids', 'title_depth' => 0],
        ], 2);

        $this->assertTrue($result->isSuccess(), (string) $result->getMessage());
        $this->assertSame(
            [['folder' => 'Kids', 'title_depth' => 0]],
            $result->getValue()[0]->paths[0]->toConfigArray()['title_folder_exceptions'],
        );
    }

    /** A folder name keeps its spaces, because a folder may begin or end with one. */
    public function testATitleFolderExceptionNameIsNotTrimmed(): void
    {
        $result = $this->exceptionsOf([['folder' => ' Kids ', 'title_depth' => 1]]);

        $this->assertTrue($result->isSuccess(), (string) $result->getMessage());
        $this->assertSame(' Kids ', $result->getValue()[0]->paths[0]->titleFolderExceptions[0]->folder);
    }

    /**
     * Each malformed entry is refused with a sentence naming the path.
     *
     * @return iterable<string, array{0: mixed, 1: string}>
     */
    public static function invalidTitleFolderExceptions(): iterable
    {
        yield 'not a list' => ['Kids', 'must be a list'];
        yield 'an entry that is not an object' => [['Kids'], 'must name a folder and a depth'];
        yield 'an empty name' => [[['folder' => '', 'title_depth' => 1]], 'names no folder'];
        yield 'a blank name' => [[['folder' => '   ', 'title_depth' => 1]], 'names no folder'];
        yield 'a missing name' => [[['title_depth' => 1]], 'names no folder'];
        yield 'a slash' => [[['folder' => 'Kids/Bluey', 'title_depth' => 1]], 'one folder directly under the path'];
        yield 'a backslash' => [[['folder' => 'Kids\\Bluey', 'title_depth' => 1]], 'one folder directly under the path'];
        yield 'a parent reference' => [[['folder' => '..', 'title_depth' => 1]], 'one folder directly under the path'];
        yield 'a current reference' => [[['folder' => '.', 'title_depth' => 1]], 'one folder directly under the path'];
        yield 'a negative depth' => [[['folder' => 'Kids', 'title_depth' => -1]], 'a depth from 0 to 3'];
        yield 'a depth past 3' => [[['folder' => 'Kids', 'title_depth' => 4]], 'a depth from 0 to 3'];
        yield 'a missing depth' => [[['folder' => 'Kids']], 'a depth from 0 to 3'];
        yield 'a word for a depth' => [[['folder' => 'Kids', 'title_depth' => 'two']], 'a depth from 0 to 3'];
        yield 'a fractional depth' => [[['folder' => 'Kids', 'title_depth' => 1.5]], 'a depth from 0 to 3'];
        yield 'one folder twice' => [[['folder' => 'Kids', 'title_depth' => 1], ['folder' => 'Kids', 'title_depth' => 2]], 'in two title folder exceptions'];
    }

    #[DataProvider('invalidTitleFolderExceptions')]
    public function testAnInvalidTitleFolderExceptionIsRefused(mixed $exceptions, string $reason): void
    {
        $result = $this->exceptionsOf($exceptions);

        $this->assertTrue($result->isFailure());
        $this->assertStringContainsString($reason, $result->getMessage());
        $this->assertStringContainsString(PathNormalizer::forDisplay($this->tempDir . '/shows'), $result->getMessage());
    }

    /** Two spellings of one folder are one folder exactly where two spellings of a path are. */
    public function testTitleFolderExceptionNamesCompareAsLibraryPathsDo(): void
    {
        $result = $this->exceptionsOf([['folder' => 'Kids', 'title_depth' => 1], ['folder' => 'kids', 'title_depth' => 2]]);

        $this->assertSame(HostPlatform::current()->isWindows(), $result->isFailure());
    }

    /** A folder that is not on disk is kept, because a share can be down. */
    public function testATitleFolderExceptionMissingOnDiskIsKept(): void
    {
        $this->assertDirectoryDoesNotExist($this->tempDir . '/shows/Nowhere');

        $result = $this->exceptionsOf([['folder' => 'Nowhere', 'title_depth' => 2]]);

        $this->assertTrue($result->isSuccess(), (string) $result->getMessage());
        $this->assertCount(1, $result->getValue()[0]->paths[0]->titleFolderExceptions);
    }

    /** @return Result<list<Library>> */
    private function exceptionsOf(mixed $exceptions, int $titleDepth = 1): Result
    {
        return $this->normalizer->normalizeLibraries([
            ['config_key' => 'tv', 'paths' => [
                ['path' => $this->tempDir . '/shows', 'media_type' => 'series', 'title_depth' => $titleDepth, 'title_folder_exceptions' => $exceptions],
            ]],
        ], [], requirePathsExist: true);
    }

    /** A save refuses the path, and a load keeps the entry as it stands. */
    public function testAPathThatNamesNoFolderIsRefusedUnlessItMayStay(): void
    {
        $definitions = [['id' => 'films', 'name' => 'Films', 'paths' => [['path' => ' /', 'media_type' => 'movie'], ['path' => '/media/films', 'media_type' => 'movie']]]];

        foreach ([[], ['films' => ['/']], ['other' => [' /']]] as $kept) {
            $refused = (new ConfigNormalizer())->normalizeLibraries($definitions, [], keptBlankPaths: $kept);
            self::assertTrue($refused->isFailure());
            self::assertSame('Library path cannot be empty for library: films', $refused->getMessage());
        }
        foreach ([null, ['films' => [' /']]] as $kept) {
            $loaded = (new ConfigNormalizer())->normalizeLibraries($definitions, [], keptBlankPaths: $kept);
            self::assertTrue($loaded->isSuccess(), $loaded->getMessage());
            self::assertSame('/media/films', $loaded->getValue()[0]->paths[0]->path);
            self::assertSame([['path' => ' /', 'media_type' => 'movie']], $loaded->getValue()[0]->refusedPaths);
        }
    }

    public function testAWorkFolderWhosePathNamesNoFolderLoads(): void
    {
        $loaded = (new ConfigNormalizer())->normalizeLibraries(
            [['id' => 'downloads', 'name' => 'Downloads', 'kind' => 'work_folder', 'paths' => [['path' => ' /', 'media_type' => 'unknown']]]],
            [],
            keptBlankPaths: null,
        );

        self::assertTrue($loaded->isSuccess(), $loaded->getMessage());
        self::assertSame([], $loaded->getValue()[0]->paths);
    }

    /** A record of a signed-in key is read only as a SHA-256, so a hand edit can never make it match a key. */
    public function testTheRecordOfASignedInKeyIsReadOnlyAsASha256(): void
    {
        $record = hash('sha256', 'key');
        foreach ([$record => $record, strtoupper($record) => $record, 'yes' => '', '' => ''] as $written => $read) {
            $normalized = $this->normalizer->normalizeConnections(['server' => ['type' => 'jellyfin', 'address' => 'host', 'api_key' => 'key', 'signed_in_key_sha256' => (string) $written]]);
            self::assertTrue($normalized->isSuccess());
            self::assertSame($read, $normalized->getValue()['server']->signedInKeySha256, 'written: ' . $written);
        }
    }

    /** The device a sign-in registered is read only as the 32 hex digits Tabularr makes it, so a hand edit names no device. */
    public function testTheDeviceOfASignInIsReadOnlyAsTabularrMakesIt(): void
    {
        $device = str_repeat('0a', 16);
        foreach ([$device => $device, strtoupper($device) => '', $device . 'f' => '', 'Tabularr' => '', '' => ''] as $written => $read) {
            $normalized = $this->normalizer->normalizeConnections(['server' => ['type' => 'plex', 'address' => 'host', 'api_key' => 'key', 'signed_in_device' => (string) $written]]);
            self::assertTrue($normalized->isSuccess());
            self::assertSame($read, $normalized->getValue()['server']->signedInDevice, 'written: ' . $written);
        }
    }
}
