<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Services;

use App\Config\Model\Library;
use App\Config\Model\LibraryKind;
use App\Config\Model\LibraryPath;
use App\Config\Registry\LibraryRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Servarr\Services\ServarrContextProcessor;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\MediaManager\Models\MediaManagerPathConnection;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;

/**
 * Tests for {@see ServarrContextProcessor}. The one builder of a {@see \App\Connections\Servarr\Models\ServarrContext}
 * from a title path.
 *
 * Why the DB branch gets its own test
 *
 * The processor resolves a connection two ways: the `connections` TABLE first, config.json
 * second. The table carries neither the path mappings nor `scan_requests`, so a context
 * built from it reads both off config.json by key. A context that skipped that step reported
 * every *arr as opted out of file-change updates, which grays out
 * "Update Sonarr/Radarr/Lidarr" on the move, copy, rename and Edit Tracks dialogs and skips
 * the rescan on a run that asked for one. For a user who had checked the box.
 */
final class ServarrContextProcessorTest extends TestCase
{
    private ConnectionRegistry&Stub $connectionRegistry;
    private LibraryRegistry&Stub $libraryRegistry;
    private MediaManagerSatelliteRepository&Stub $mediaRepository;

    protected function setUp(): void
    {
        $this->connectionRegistry = self::createStub(ConnectionRegistry::class);
        $this->libraryRegistry = self::createStub(LibraryRegistry::class);
        $this->mediaRepository = self::createStub(MediaManagerSatelliteRepository::class);
        $this->connectionRegistry->method('buildConnectionBaseUrl')
            ->willReturn('http://sonarr.test:8989');
    }

    private function processor(): ServarrContextProcessor
    {
        return new ServarrContextProcessor(
            $this->connectionRegistry,
            $this->libraryRegistry,
            $this->mediaRepository,
            self::createStub(LoggerInterface::class),
        );
    }

    /** A row as `library_paths ⋈ connections` produces it: no mappings, no notify flag. */
    private function dbConnection(): MediaManagerPathConnection
    {
        return new MediaManagerPathConnection(
            candidatePath: '/media/tv',
            id           : 7,
            configKey    : 'sonarr_main',
            name         : 'Sonarr Main',
            type         : 'sonarr',
            address      : 'sonarr.test',
            port         : 8989,
            ssl          : false,
            baseUrl      : '',
            apiKey       : 'key',
            mediaType    : 'tv',
        );
    }

    private function configConnection(bool $notifyOnChanges): Connection
    {
        return new Connection(
            'sonarr_main',
            'Sonarr Main',
            'sonarr',
            true,
            'sonarr.test',
            8989,
            false,
            '',
            'key',
            '',
            [],
            ($notifyOnChanges ? \App\Connections\Registry\ScanRequests::All : \App\Connections\Registry\ScanRequests::Off),
        );
    }

    public function testADatabaseResolvedConnectionTakesTheNotifyFlagFromConfig(): void
    {
        $this->mediaRepository->method('resolveMediaManagerConnectionForPath')
            ->willReturn($this->dbConnection());
        $this->connectionRegistry->method('getConnection')
            ->willReturn($this->configConnection(true));

        $context = $this->processor()->create('/media/tv/Show');

        self::assertNotNull($context);
        self::assertTrue($context->notifiesOnChanges());
    }

    public function testTheFlagStaysOffWhenConfigHasItOff(): void
    {
        $this->mediaRepository->method('resolveMediaManagerConnectionForPath')
            ->willReturn($this->dbConnection());
        $this->connectionRegistry->method('getConnection')
            ->willReturn($this->configConnection(false));

        $context = $this->processor()->create('/media/tv/Show');

        self::assertNotNull($context);
        self::assertFalse($context->notifiesOnChanges());
    }

    /**
     * A connection the config no longer knows keeps whatever the resolved value object
     * says rather than falling to a hardcoded answer, so the table branch degrades to the
     * same result it had before config.json is consulted.
     */
    public function testAnUnknownConfigKeyFallsBackToTheResolvedConnection(): void
    {
        $this->mediaRepository->method('resolveMediaManagerConnectionForPath')->willReturn(null);
        $this->libraryRegistry->method('resolveConnectionForPath')
            ->willReturn($this->configConnection(true));
        $this->connectionRegistry->method('getConnection')->willReturn(null);
        $this->mediaRepository->method('getConnectionIdByConfigKey')
            ->willReturn(Result::successWithInt(7));

        $context = $this->processor()->create('/media/tv/Show');

        self::assertNotNull($context);
        self::assertTrue($context->notifiesOnChanges());
    }
    /**
     * A work folder is never matched against Sonarr, Radarr or Lidarr. Its entry names a
     * connection here, so only its kind keeps the context from being built.
     */
    public function testAWorkFolderPathGetsNoServarrContext(): void
    {
        $this->mediaRepository->method('resolveMediaManagerConnectionForPath')->willReturn(null);
        $processor = new ServarrContextProcessor(
            $this->connectionRegistry,
            FixedLibraryRegistry::of([
                new Library('downloads', 'Downloads', '', [new LibraryPath('/downloads', 'series', 1, 'sonarr_main', false)], LibraryKind::WorkFolder),
            ]),
            $this->mediaRepository,
            self::createStub(LoggerInterface::class),
        );

        self::assertNull($processor->create('/downloads/Show'));
    }

    /**
     * The covered paths come from both sources create() resolves through, limited to the
     * type asked for, and a path with no enabled connection is not among them.
     */
    public function testCoveredLibraryPathsReadBothSourcesForOneType(): void
    {
        $this->mediaRepository->method('getLibraryPathConnections')->willReturn(Result::successWithArray([$this->dbConnection()]));
        $radarr = new Connection('radarr_main', 'Radarr', 'radarr', true, 'radarr.test', 7878, false, '', 'key', '');
        $disabled = new Connection('sonarr_old', 'Sonarr Old', 'sonarr', false, 'sonarr.test', 8989, false, '', 'key', '');
        $connections = ['sonarr_main' => $this->configConnection(false), 'radarr_main' => $radarr, 'sonarr_old' => $disabled];
        $this->connectionRegistry->method('getConnection')
            ->willReturnCallback(static fn(?string $id): ?Connection => $connections[$id ?? ''] ?? null);
        $processor = new ServarrContextProcessor(
            $this->connectionRegistry,
            FixedLibraryRegistry::of([
                new Library('media', 'Media', '', [
                    new LibraryPath('/media/tv', 'series', 1, 'sonarr_main', false),
                    new LibraryPath('/media/anime', 'series', 1, 'sonarr_main', false),
                    new LibraryPath('/media/movies', 'movie', 1, 'radarr_main', false),
                    new LibraryPath('/media/old', 'series', 1, 'sonarr_old', false),
                    new LibraryPath('/media/other', 'movie', 1, null, false),
                ]),
            ]),
            $this->mediaRepository,
            self::createStub(LoggerInterface::class),
        );

        self::assertSame(['/media/tv', '/media/anime'], $processor->coveredLibraryPaths('sonarr'));
        self::assertSame(['/media/movies'], $processor->coveredLibraryPaths('radarr'));
        self::assertSame(['/media/tv', '/media/anime', '/media/movies'], $processor->coveredLibraryPaths());
    }

    /** Library path rows that do not read leave the paths config.json names, never none. */
    public function testRowsThatDoNotReadLeaveTheConfiguredPaths(): void
    {
        $this->mediaRepository->method('getLibraryPathConnections')->willReturn(Result::databaseFailure('database is locked'));
        $this->connectionRegistry->method('getConnection')->willReturn($this->configConnection(false));
        $processor = new ServarrContextProcessor(
            $this->connectionRegistry,
            FixedLibraryRegistry::of([new Library('media', 'Media', '', [new LibraryPath('/media/tv', 'series', 1, 'sonarr_main', false)])]),
            $this->mediaRepository,
            self::createStub(LoggerInterface::class),
        );

        self::assertSame(['/media/tv'], $processor->coveredLibraryPaths('sonarr'));
    }

    /**
     * The assigned paths come from both sources create() resolves through, and only a usable
     * connection counts: one that is off, has no API key, or has no address assigns nothing.
     * A path config.json assigns before the database does is among them.
     */
    public function testAssignedLibraryPathsReadTheUsableConnectionsOfBothSources(): void
    {
        $row = static fn(string $path, string $address, string $key): MediaManagerPathConnection => new MediaManagerPathConnection($path, 7, 'sonarr_main', 'Sonarr', 'Sonarr', $address, 8989, false, '', $key, 'tv');
        $this->mediaRepository->method('getLibraryPathConnections')->willReturn(Result::successWithArray([
            $row('/media/stale', 'sonarr.test', 'key'),
            $row('/media/noaddress', '', 'key'),
        ]));
        $connections = [
            'sonarr_main' => $this->configConnection(false),
            'sonarr_4k' => new Connection('sonarr_4k', 'Sonarr 4K', 'sonarr', true, 'sonarr.test', 8990, false, '', 'key', ''),
            'sonarr_off' => new Connection('sonarr_off', 'Sonarr Off', 'sonarr', false, 'sonarr.test', 8989, false, '', 'key', ''),
            'sonarr_keyless' => new Connection('sonarr_keyless', 'Sonarr Keyless', 'sonarr', true, 'sonarr.test', 8989, false, '', '', ''),
            'radarr_main' => new Connection('radarr_main', 'Radarr', 'radarr', true, 'radarr.test', 7878, false, '', 'key', ''),
        ];
        $this->connectionRegistry->method('getConnection')
            ->willReturnCallback(static fn(?string $id): ?Connection => $connections[$id ?? ''] ?? null);
        $paths = [];
        foreach (['just assigned' => 'sonarr_main', '4k' => 'sonarr_4k', 'off' => 'sonarr_off', 'keyless' => 'sonarr_keyless', 'movies' => 'radarr_main', 'none' => null] as $folder => $id) {
            $paths[] = new LibraryPath('/media/' . $folder, 'series', 1, $id, false);
        }
        $processor = new ServarrContextProcessor($this->connectionRegistry, FixedLibraryRegistry::withPaths($paths), $this->mediaRepository, self::createStub(LoggerInterface::class));

        self::assertSame(['/media/stale', '/media/just assigned', '/media/4k'], $processor->assignedLibraryPaths('sonarr'));
        self::assertSame(['/media/movies'], $processor->assignedLibraryPaths('radarr'));
        self::assertSame([], $processor->assignedLibraryPaths('lidarr'));
    }

    /**
     * The usable connections of one type give their database ids, which key a connection's
     * stored read pace, and a connection the database does not hold yet gives none.
     */
    public function testUsableConnectionIdsAreTheDatabaseIdsOfOneTypesUsableConnections(): void
    {
        $this->connectionRegistry->method('getConnections')->willReturn([
            new Connection('lidarr_main', 'Lidarr', 'lidarr', true, 'lidarr.test', 8686, false, '', 'key', ''),
            new Connection('lidarr_new', 'Lidarr New', 'lidarr', true, 'lidarr.test', 8687, false, '', 'key', ''),
            new Connection('lidarr_off', 'Lidarr Off', 'lidarr', false, 'lidarr.test', 8688, false, '', 'key', ''),
            new Connection('radarr_main', 'Radarr', 'radarr', true, 'radarr.test', 7878, false, '', 'key', ''),
        ]);
        $this->mediaRepository->method('getConnectionIdByConfigKey')->willReturnCallback(
            static fn(string $key): Result => match ($key) {
                'lidarr_main' => Result::successWithInt(4),
                'radarr_main' => Result::successWithInt(2),
                'lidarr_off' => Result::successWithInt(9),
                default => Result::successWithInt(0, 'No connection for this config key.'),
            },
        );

        self::assertSame([4], $this->processor()->usableConnectionIds('lidarr'));
        self::assertSame([2], $this->processor()->usableConnectionIds('radarr'));
    }

    public function testExtractExternalIdReturnsTvdbId(): void
    {
        $path = '/media/Series/Example Show (2024) {tvdb-123456}';
        self::assertSame('123456', $this->processor()->extractExternalId($path, 'tvdb'));
    }

    public function testExtractExternalIdReturnsTmdbId(): void
    {
        $path = '/media/Movies/Some Movie (2024) {tmdb-789}';
        self::assertSame('789', $this->processor()->extractExternalId($path, 'tmdb'));
    }

    public function testExtractExternalIdReturnsImdbId(): void
    {
        $path = '/media/Movies/Title {imdb-tt1234567}';
        self::assertSame('tt1234567', $this->processor()->extractExternalId($path, 'imdb'));
    }

    public function testExtractExternalIdCaseInsensitive(): void
    {
        $path = '/media/Series/Show {TVDB-999}';
        self::assertSame('999', $this->processor()->extractExternalId($path, 'tvdb'));
    }

    public function testExtractExternalIdReturnsNullWhenNotFound(): void
    {
        $path = '/media/Series/Show (2024)';
        self::assertNull($this->processor()->extractExternalId($path, 'tvdb'));
    }

    public function testExtractExternalIdReturnsNullForEmptyPath(): void
    {
        self::assertNull($this->processor()->extractExternalId('', 'tvdb'));
    }

    public function testExtractExternalIdReturnsFirstMatch(): void
    {
        $path = '/media/Series/{tvdb-111} Extra {tvdb-222}';
        self::assertSame('111', $this->processor()->extractExternalId($path, 'tvdb'));
    }

    public function testTheServiceIdWinsBeforeImdbAndImdbIsTheSecondChoice(): void
    {
        $processor = $this->processor();
        $path = '/media/Title [tvdbid=81189] [tmdbid-603] [imdbid=tt0133093]';
        self::assertSame('81189', $processor->extractExternalId($path, 'tvdb'));
        self::assertSame('603', $processor->extractExternalId($path, 'tmdb'));
        self::assertSame('tt0133093', $processor->extractExternalId('/media/Title [imdbid=tt0133093]', 'tvdb'));
        self::assertSame('tt0133093', $processor->extractExternalId('/media/Title [imdbid=tt0133093]', 'tmdb'));
        self::assertNull($processor->extractExternalId($path, 'musicbrainz'));
    }

    public function testAParentTokenAndAnOverlongIdAreRefused(): void
    {
        self::assertNull($this->processor()->extractExternalId('/media/{tvdb-81189}/Title', 'tvdb'));
        self::assertNull($this->processor()->extractExternalId('/media/Title [tmdbid=' . str_repeat('9', 40) . ']', 'tmdb'));
    }

}
