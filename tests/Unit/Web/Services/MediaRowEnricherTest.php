<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Config\Config;
use App\Config\Registry\LibraryRegistry;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\ScanRequests;
use App\Connections\Servarr\ServarrDeepLink;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Kernel\Definitions\ConnectionsDefinitions;
use App\Kernel\Definitions\MediaManagerDefinitions;
use App\Kernel\Definitions\MediaServerDefinitions;
use App\Library\Libraries\LibraryRepository;
use App\MediaManager\MediaManagerDeepLinks;
use App\MediaServer\MediaServerDeepLinks;
use App\MediaServer\MediaServerService;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Presets\UiPreset;
use App\Tasks\Results\TaskResultRepository;
use App\Web\Models\MediaQueryState;
use App\Web\Models\MediaTableRow;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Repositories\MediaManagerLookupRepository;
use App\Web\Repositories\MediaRowEnrichmentRepository;
use App\Web\Services\MediaRowEnricher;
use App\Web\Services\MediaServerGroupVisibility;
use App\Web\Services\StyleEvaluator;
use DI\Container;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\FakeConnectionModule;
use Tests\Support\Connections\FakeMediaServerDeepLink;
use Tests\Support\StubConnectionRegistry;

/**
 * Covers the row-decoration pipeline (multi-track pivots + type-aware servarr
 * id to name resolution) extracted verbatim from MediaTableService into
 * MediaRowEnricher. These were previously exercised through the service via
 * reflection; the extraction makes them public and directly testable.
 */
final class MediaRowEnricherTest extends TestCase
{
    /** Unneeded enrichment preserves every row rather than returning only the first. */
    public function testNoEnrichmentKeepsAllRows(): void
    {
        $enricher = $this->makeEnricher(self::createStub(MediaRowEnrichmentRepository::class));
        $rows = [$this->makeRow(1), $this->makeRow(2)];
        self::assertSame($rows, $enricher->resolveMultiTrackColumns($rows, []));
        self::assertSame($rows, $enricher->resolveMultiTrackColumns($rows, ['file.filename']));
        self::assertSame($rows, $enricher->resolveFileColumnLookups($rows, []));
    }

    /**
     * A link to a connection that is off stays, so the detail panel keeps the source and says that its
     * values are not used, and says whether the connection is in use. A deleted connection has none.
     */
    public function testALinkToAConnectionThatIsOffStaysAndSaysSo(): void
    {
        $db = new SqliteConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $this->seedConnection($db, 5, 'lidarr', 'http://lidarr.test');
        $this->seedConnection($db, 7, 'jellyfin', 'http://jellyfin.test');
        self::assertTrue($db->exec('UPDATE connections SET enabled = 0'));
        $this->seedConnection($db, 8, 'jellyfin', 'http://gone.test');
        self::assertTrue($db->exec("UPDATE connections SET deleted_at = '2026-11-30 00:00:00' WHERE id = 8"));
        $enricher = $this->makeEnricher(self::createStub(MediaRowEnrichmentRepository::class), mainDatabase: $main);
        try {
            $manager = $enricher->buildMediaManagerLink(5, '', null, 'album-id');
            $server = $enricher->buildMediaServerLink(MediaServerService::from('jellyfin'), 7, 'item');
            self::assertSame([true, false], [$manager['available'], $manager['in_use']]);
            self::assertSame([true, false], [$server['available'], $server['in_use']]);
            self::assertFalse($enricher->buildMediaServerLink(MediaServerService::from('jellyfin'), 8, 'item')['available']);

            self::assertTrue($db->exec('UPDATE connections SET enabled = 1 WHERE id = 5'));
            self::assertTrue($enricher->buildMediaManagerLink(5, '', null, 'album-id')['in_use']);
        } finally {
            $db->close();
        }
    }

    /**
     * A connection whose Web URL is blank opens a title at its own address, with its port and its
     * base path, because the Web URL field in the connection's settings says that a blank one uses
     * the address above it. A Web URL that is filled in wins, and a connection with neither has no link.
     */
    public function testABlankWebUrlLinksToTheConnectionsOwnAddress(): void
    {
        $db = new SqliteConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $this->seedConnection($db, 1, 'sonarr', '');
        $this->seedConnection($db, 2, 'radarr', '');
        $this->seedConnection($db, 3, 'sonarr', 'https://sonarr.example.test/');
        $this->seedConnection($db, 4, 'sonarr', '');
        $this->seedConnection($db, 7, 'jellyfin', '');
        self::assertTrue($db->exec("UPDATE connections SET address = 'nas.lan', port = 8989, base_url = '/sonarr' WHERE id IN (1, 3)"));
        self::assertTrue($db->exec("UPDATE connections SET address = 'https://media.example.test', port = 443, ssl = 1, base_url = 'radarr/' WHERE id = 2"));
        self::assertTrue($db->exec("UPDATE connections SET address = '10.0.0.5', port = 8096 WHERE id = 7"));
        $enricher = $this->makeEnricher(self::createStub(MediaRowEnrichmentRepository::class), mainDatabase: $main);
        try {
            self::assertSame('http://nas.lan:8989/sonarr/series/the-wire', $enricher->buildMediaManagerLink(1, 'the-wire', null)['url']);
            self::assertSame('https://media.example.test:443/radarr/movie/heat-949', $enricher->buildMediaManagerLink(2, 'heat-949', null)['url']);
            self::assertSame('https://sonarr.example.test/series/the-wire', $enricher->buildMediaManagerLink(3, 'the-wire', null)['url'], 'A Web URL that is filled in wins.');
            self::assertFalse($enricher->buildMediaManagerLink(4, 'the-wire', null)['available'], 'Neither a Web URL nor an address gives no link.');
            self::assertSame('http://10.0.0.5:8096/web/index.html#/details?id=item', $enricher->buildMediaServerLink(MediaServerService::from('jellyfin'), 7, 'item')['url']);
        } finally {
            $db->close();
        }
    }

    /** Nonpositive connection ids suppress links and album ids retain trimmed values. */
    public function testLinkInputsUsePositiveConnectionsAndTrimmedAlbumIds(): void
    {
        $db = new SqliteConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $this->seedConnection($db, 0, 'jellyfin', 'http://zero.test');
        $this->seedConnection($db, 5, 'lidarr', 'http://lidarr.test');
        $this->seedConnection($db, 7, 'jellyfin', 'http://jellyfin.test');
        $enricher = $this->makeEnricher(self::createStub(MediaRowEnrichmentRepository::class), mainDatabase: $main);
        try {
            self::assertFalse($enricher->buildMediaServerLink(MediaServerService::from('jellyfin'), 0, 'item')['available']);
            self::assertFalse($enricher->buildMediaManagerLink(0, 'show', 1)['available']);
            self::assertFalse($enricher->buildMediaServerLink(MediaServerService::from('plex'), 7, '0')['available']);
            self::assertSame('http://lidarr.test/album/album-id', $enricher->buildMediaManagerLink(5, '', null, ' album-id ')['url']);
            self::assertFalse($enricher->buildMediaManagerLink(5, '', null, '  ')['available']);
            self::assertSame('http://jellyfin.test/web/index.html#/details?id=item', $enricher->buildMediaServerLink(MediaServerService::from('jellyfin'), 7, ' item ')['url']);
        } finally {
            $db->close();
        }
    }

    private function makeRow(int $id): MediaTableRow
    {
        return MediaTableRow::fromRow(['id' => $id, 'filename' => "file{$id}.mkv"]);
    }

    /** @param array<string, mixed> $extra */
    private function makeRowWithExtra(int $id, array $extra): MediaTableRow
    {
        return MediaTableRow::fromRow(array_merge(['id' => $id, 'filename' => "file{$id}.mkv"], $extra));
    }

    /**
     * @param MediaRowEnrichmentRepository $mediaTableRepository The real repository or a double providing the page's enrichment rows.
     * @param bool $friendlyLabels Value the enricher reads for `ui.mediainfo_friendly_labels`.
     *                             Defaults to false. The raw-mediainfo behavior every case
     *                             below the label tests asserts.
     */
    private function makeEnricher(
        MediaRowEnrichmentRepository $mediaTableRepository,
        ?MediaManagerLookupRepository $mediaManagerLookupRepository = null,
        ?MainDatabase $mainDatabase = null,
        bool $friendlyLabels = false,
    ): MediaRowEnricher {
        $logger = self::createStub(LoggerInterface::class);
        $resultHandler = new ResultHandler($logger);

        $config = self::createStub(Config::class);
        $config->method('settingBool')->willReturnCallback(
            static fn(string $key): bool => $key === 'ui.mediainfo_friendly_labels' && $friendlyLabels,
        );

        $container = new Container(array_merge(MediaManagerDefinitions::definitions(), MediaServerDefinitions::definitions()));
        $mediaManagerDeepLinks = $container->get(MediaManagerDeepLinks::class);
        $mediaServerDeepLinks = $container->get(MediaServerDeepLinks::class);
        self::assertInstanceOf(MediaManagerDeepLinks::class, $mediaManagerDeepLinks);
        self::assertInstanceOf(MediaServerDeepLinks::class, $mediaServerDeepLinks);

        return new MediaRowEnricher(
            $logger,
            $resultHandler,
            new \App\Web\Services\MediaRowColumnResolver(
                new \App\Core\Utils\SystemMonotonicClock(),
                $logger,
                $resultHandler,
                $mediaTableRepository,
                $mediaManagerLookupRepository ?? self::createStub(MediaManagerLookupRepository::class),
                new \App\Web\Query\FilterConditionBuilder(),
            ),
            self::createStub(LibraryRepository::class),
            self::createStub(TaskResultRepository::class),
            $mainDatabase ?? self::createStub(MainDatabase::class),
            new SqliteRunnerFactory(),
            self::createStub(LibraryRegistry::class),
            $config,
            // Real: the URL shape under test is the production one, and nothing
            // here needs to fake it.
            $mediaManagerDeepLinks,
            $mediaServerDeepLinks,
            self::createStub(\App\Web\Services\StyleWhenMatcher::class),
            self::createStub(\App\Web\Services\PlexNotSentColumnResolver::class),
            self::createStub(\App\Web\Services\TitleEpisodeOrderColumnResolver::class),
        );
    }

    // -------------------------------------------------------------------------
    // resolveMultiTrackColumns() keeps one displayed position per track.
    // -------------------------------------------------------------------------

    /** Missing and repeated tracks preserve one row per live file and the stream positions. */
    public function testSatelliteRowsDoNotMultiplyLiveFilesOrIncludeDeletedFiles(): void
    {
        $db = new SqliteConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $logger = self::createStub(LoggerInterface::class);
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        $db->exec("INSERT INTO media_files
            (id, file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at) VALUES
            (1, '/one.mkv', 'one.mkv', 'mkv', 1, 0, '2026-10-01', NULL),
            (2, '/two.mkv', 'two.mkv', 'mkv', 1, 0, '2026-10-01', NULL),
            (3, '/gone.mkv', 'gone.mkv', 'mkv', 1, 0, '2026-10-01', '2026-10-02')");
        $db->exec("INSERT INTO mediainfo_audio_tracks (id, media_file_id, stream_order, format) VALUES
            (10, 1, 2, 'AAC'), (11, 1, 0, 'DTS'), (12, 1, 1, 'AAC'), (13, 3, 0, 'FLAC')");
        $state = new MediaQueryState();
        $state->q = '';
        $state->type = 'all';
        $state->sort = 'filename';
        $state->dir = 'asc';
        $state->page = 1;
        $state->perPage = 25;
        $state->view = 'flat';
        $state->path = '';
        $state->filterPresetId = null;
        $state->columnPresetId = null;
        $state->mode = 'paged';
        $query = (new MediaTableQueryBuilder())->buildDataQuery($state, ['audio.format']);
        $fetched = (new SqliteStatementRunner($db, $logger))->fetchAll($query->sql, $query->bindings, 'live rows');
        if ($fetched->isFailure()) {
            self::fail($fetched->getMessage());
        }
        $rows = array_map(MediaTableRow::fromRow(...), $fetched->getValue());
        $enricher = $this->makeEnricher(new MediaRowEnrichmentRepository($main, $logger, new SqliteRunnerFactory()), mainDatabase: $main);
        try {
            $enriched = $enricher->resolveMultiTrackColumns($rows, ['audio.format']);
            self::assertSame([[1, 'DTS | AAC | AAC'], [2, null]], array_map(
                static fn(MediaTableRow $row): array => [$row->id, $row->extra['col_audio_format']],
                $enriched,
            ));
        } finally {
            $db->close();
        }
    }

    public function testNoVisibleMultiTrackColumnsSkipsRepositoryEntirely(): void
    {
        $repo = $this->createMock(MediaRowEnrichmentRepository::class);
        $repo->expects(self::never())->method('fetchMultiTrackColumns');

        $enricher = $this->makeEnricher($repo);
        $rows = [$this->makeRow(1)];

        $result = $enricher->resolveMultiTrackColumns($rows, ['file.filename', 'title.title']);

        self::assertSame($rows, $result);
    }

    public function testEmptyRowsReturnsEarlyWithoutTouchingRepository(): void
    {
        $repo = $this->createMock(MediaRowEnrichmentRepository::class);
        $repo->expects(self::never())->method('fetchMultiTrackColumns');

        $enricher = $this->makeEnricher($repo);

        $result = $enricher->resolveMultiTrackColumns([], ['audio.format']);

        self::assertSame([], $result);
    }

    public function testFileWithNoTracksGetsNullNotAbsentValue(): void
    {
        $repo = self::createStub(MediaRowEnrichmentRepository::class);
        $repo->method('fetchMultiTrackColumns')
            ->willReturn(Result::successWithArray([], 'no tracks'));

        $enricher = $this->makeEnricher($repo);
        $rows = [$this->makeRow(1)];

        $result = $enricher->resolveMultiTrackColumns($rows, ['audio.format']);

        self::assertArrayHasKey('col_audio_format', $result[0]->extra);
        self::assertNull($result[0]->extra['col_audio_format']);
    }

    /** A track's empty `extra` document reads as absent, so a file of empty documents shows blank. */
    public function testAnEmptyTrackDocumentReadsAsAbsent(): void
    {
        $repo = self::createStub(MediaRowEnrichmentRepository::class);
        $repo->method('fetchMultiTrackColumns')
            ->willReturn(Result::successWithArray([
                1 => [
                    ['media_file_id' => 1, 'extra' => '[]', 'stream_order' => 0, 'id' => 10],
                    ['media_file_id' => 1, 'extra' => '{"MuxingMode":"zlib"}', 'stream_order' => 1, 'id' => 11],
                ],
                2 => [
                    ['media_file_id' => 2, 'extra' => '[]', 'stream_order' => 0, 'id' => 20],
                    ['media_file_id' => 2, 'extra' => ' {} ', 'stream_order' => 1, 'id' => 21],
                ],
            ], 'ok'));

        $result = $this->makeEnricher($repo)->resolveMultiTrackColumns([$this->makeRow(1), $this->makeRow(2)], ['text.extra']);

        self::assertSame('- | {"MuxingMode":"zlib"}', $result[0]->extra['col_text_extra']);
        self::assertNull($result[1]->extra['col_text_extra']);
    }

    /**
     * The Bitrate column reads where each track's figure comes from beside it, and a cell whose
     * figure is not MediaInfo's own carries the sentence that says where it comes from.
     */
    public function testTheBitrateColumnSaysWhereAFigureComesFrom(): void
    {
        $repo = $this->createMock(MediaRowEnrichmentRepository::class);
        $repo->expects(self::once())->method('fetchMultiTrackColumns')
            ->with('video', 'mediainfo_video_tracks', ['bit_rate', 'bit_rate_figure_source'], [1, 2])
            ->willReturn(Result::successWithArray([
                1 => [['media_file_id' => 1, 'bit_rate' => '2117488', 'bit_rate_figure_source' => 'file_copied', 'stream_order' => 0, 'id' => 10]],
                2 => [['media_file_id' => 2, 'bit_rate' => '4000000', 'bit_rate_figure_source' => null, 'stream_order' => 0, 'id' => 20]],
            ], 'ok'));

        $result = $this->makeEnricher($repo)->resolveMultiTrackColumns([$this->makeRow(1), $this->makeRow(2)], ['video.bit_rate']);

        self::assertSame('2117488', $result[0]->extra['col_video_bit_rate']);
        self::assertSame("The file's overall bitrate less its audio, because the file kept the statistics tags of the file it was made from, so MediaInfo's track bitrates are that file's.", $result[0]->extra['col_video_bit_rate_why'] ?? null);
        self::assertArrayNotHasKey('col_video_bit_rate_why', $result[1]->extra, "MediaInfo's own figure needs no tooltip");
    }

    public function testMultipleTracksJoinedWithPipeInStreamOrder(): void
    {
        $repo = self::createStub(MediaRowEnrichmentRepository::class);
        $repo->method('fetchMultiTrackColumns')
            ->willReturn(Result::successWithArray([
                1 => [
                    ['media_file_id' => 1, 'format' => 'AAC', 'stream_order' => 0, 'id' => 10],
                    ['media_file_id' => 1, 'format' => 'DTS', 'stream_order' => 1, 'id' => 11],
                ],
            ], 'ok'));

        $enricher = $this->makeEnricher($repo);
        $rows = [$this->makeRow(1)];

        $result = $enricher->resolveMultiTrackColumns($rows, ['audio.format']);

        self::assertSame('AAC | DTS', $result[0]->extra['col_audio_format']);
    }

    public function testBlankAndWhitespaceOnlyTrackValuesKeepTheirPositions(): void
    {
        $repo = self::createStub(MediaRowEnrichmentRepository::class);
        $repo->method('fetchMultiTrackColumns')
            ->willReturn(Result::successWithArray([
                1 => [
                    ['media_file_id' => 1, 'format' => 'AAC', 'stream_order' => 0, 'id' => 10],
                    ['media_file_id' => 1, 'format' => '   ', 'stream_order' => 1, 'id' => 11],
                    ['media_file_id' => 1, 'format' => null, 'stream_order' => 2, 'id' => 12],
                ],
            ], 'ok'));

        $enricher = $this->makeEnricher($repo);
        $rows = [$this->makeRow(1)];

        $result = $enricher->resolveMultiTrackColumns($rows, ['audio.format']);

        self::assertSame('AAC | - | -', $result[0]->extra['col_audio_format']);
    }

    public function testAudioBitRatesKeepTheirPositionsAcrossNullTracks(): void
    {
        $repo = self::createStub(MediaRowEnrichmentRepository::class);
        $repo->method('fetchMultiTrackColumns')
            ->willReturn(Result::successWithArray([
                1 => [
                    ['media_file_id' => 1, 'bit_rate' => null],
                    ['media_file_id' => 1, 'bit_rate' => 192000],
                    ['media_file_id' => 1, 'bit_rate' => null],
                ],
            ], 'ok'));

        $result = $this->makeEnricher($repo)->resolveMultiTrackColumns([$this->makeRow(1)], ['audio.bit_rate']);

        self::assertSame('- | 192000 | -', $result[0]->extra['col_audio_bit_rate']);
    }

    public function testColumnWithNoTrackValuesStaysEmpty(): void
    {
        $repo = self::createStub(MediaRowEnrichmentRepository::class);
        $repo->method('fetchMultiTrackColumns')
            ->willReturn(Result::successWithArray([
                1 => [
                    ['media_file_id' => 1, 'title' => null],
                    ['media_file_id' => 1, 'title' => '  '],
                ],
            ], 'ok'));

        $result = $this->makeEnricher($repo)->resolveMultiTrackColumns([$this->makeRow(1)], ['audio.title']);

        self::assertNull($result[0]->extra['col_audio_title']);
    }

    public function testMissingVideoResolutionKeepsItsTrackPosition(): void
    {
        $repo = self::createStub(MediaRowEnrichmentRepository::class);
        $repo->method('fetchMultiTrackColumns')
            ->willReturn(Result::successWithArray([
                1 => [
                    ['media_file_id' => 1, 'width' => null, 'height' => null],
                    ['media_file_id' => 1, 'width' => 1920, 'height' => 1080],
                ],
            ], 'ok'));

        $result = $this->makeEnricher($repo)->resolveMultiTrackColumns([$this->makeRow(1)], ['video.resolution']);

        self::assertSame('- | 1080p:1920:1080', $result[0]->extra['col_video_resolution']);
    }

    public function testSubtitleTitlesKeepTheirTrackPositionsWhenOnlyOneIsNamed(): void
    {
        $repo = self::createStub(MediaRowEnrichmentRepository::class);
        $repo->method('fetchMultiTrackColumns')
            ->willReturn(Result::successWithArray([
                1 => [
                    ['media_file_id' => 1, 'title' => null],
                    ['media_file_id' => 1, 'title' => ''],
                    ['media_file_id' => 1, 'title' => 'English SDH'],
                    ['media_file_id' => 1, 'title' => null],
                ],
            ], 'ok'));

        $result = $this->makeEnricher($repo)->resolveMultiTrackColumns([$this->makeRow(1)], ['text.title']);

        self::assertSame('- | - | English SDH | -', $result[0]->extra['col_text_title']);
    }

    public function testResolutionEncodesLabelWidthHeightPerTrack(): void
    {
        $repo = self::createStub(MediaRowEnrichmentRepository::class);
        $repo->method('fetchMultiTrackColumns')
            ->willReturn(Result::successWithArray([
                1 => [
                    ['media_file_id' => 1, 'width' => 1920, 'height' => 1080, 'stream_order' => 0, 'id' => 10],
                    ['media_file_id' => 1, 'width' => 1280, 'height' => 720, 'stream_order' => 1, 'id' => 11],
                ],
            ], 'ok'));

        $enricher = $this->makeEnricher($repo);
        $rows = [$this->makeRow(1)];

        $result = $enricher->resolveMultiTrackColumns($rows, ['video.resolution']);

        self::assertSame('1080p:1920:1080 | 720p:1280:720', $result[0]->extra['col_video_resolution']);
    }

    public function testResolutionWithNoSizeStaysEmpty(): void
    {
        $repo = self::createStub(MediaRowEnrichmentRepository::class);
        $repo->method('fetchMultiTrackColumns')
            ->willReturn(Result::successWithArray([
                1 => [
                    ['media_file_id' => 1, 'width' => null, 'height' => null, 'stream_order' => 0, 'id' => 10],
                ],
            ], 'ok'));

        $enricher = $this->makeEnricher($repo);
        $rows = [$this->makeRow(1)];

        $result = $enricher->resolveMultiTrackColumns($rows, ['video.resolution']);

        self::assertNull($result[0]->extra['col_video_resolution']);
    }

    /** A track with one side measured is named from that side, as VideoResolution names it. */
    public function testResolutionWithOneSideIsNamedFromThatSide(): void
    {
        $repo = self::createStub(MediaRowEnrichmentRepository::class);
        $repo->method('fetchMultiTrackColumns')
            ->willReturn(Result::successWithArray([
                1 => [
                    ['media_file_id' => 1, 'width' => 1920, 'height' => null, 'stream_order' => 0, 'id' => 10],
                ],
            ], 'ok'));

        $enricher = $this->makeEnricher($repo);
        $rows = [$this->makeRow(1)];

        $result = $enricher->resolveMultiTrackColumns($rows, ['video.resolution']);

        self::assertSame('1080p:1920:0', $result[0]->extra['col_video_resolution']);
    }

    public function testDoesNotLeakTracksAcrossFiles(): void
    {
        $repo = self::createStub(MediaRowEnrichmentRepository::class);
        $repo->method('fetchMultiTrackColumns')
            ->willReturn(Result::successWithArray([
                1 => [['media_file_id' => 1, 'format' => 'AAC', 'stream_order' => 0, 'id' => 10]],
                2 => [['media_file_id' => 2, 'format' => 'Opus', 'stream_order' => 0, 'id' => 11]],
            ], 'ok'));

        $enricher = $this->makeEnricher($repo);
        $rows = [$this->makeRow(1), $this->makeRow(2)];

        $result = $enricher->resolveMultiTrackColumns($rows, ['audio.format']);

        self::assertSame('AAC', $result[0]->extra['col_audio_format']);
        self::assertSame('Opus', $result[1]->extra['col_audio_format']);
    }

    // -------------------------------------------------------------------------
    // Friendly format labels (ui.mediainfo_friendly_labels). Display only
    // -------------------------------------------------------------------------

    public function testFriendlyLabelsRenameMisleadingFormatsWhenEnabled(): void
    {
        $repo = self::createStub(MediaRowEnrichmentRepository::class);
        $repo->method('fetchMultiTrackColumns')
            ->willReturn(Result::successWithArray([
                1 => [['media_file_id' => 1, 'format' => 'UTF-8', 'stream_order' => 0, 'id' => 10]],
            ], 'ok'));

        $enricher = $this->makeEnricher($repo, null, null, true);

        $result = $enricher->resolveMultiTrackColumns([$this->makeRow(1)], ['text.format']);

        self::assertSame('SRT', $result[0]->extra['col_text_format']);
    }

    public function testRawMediaInfoValueIsShownWhenTheSettingIsOff(): void
    {
        $repo = self::createStub(MediaRowEnrichmentRepository::class);
        $repo->method('fetchMultiTrackColumns')
            ->willReturn(Result::successWithArray([
                1 => [['media_file_id' => 1, 'format' => 'UTF-8', 'stream_order' => 0, 'id' => 10]],
            ], 'ok'));

        $enricher = $this->makeEnricher($repo, null, null, false);

        $result = $enricher->resolveMultiTrackColumns([$this->makeRow(1)], ['text.format']);

        self::assertSame('UTF-8', $result[0]->extra['col_text_format']);
    }

    /**
     * The reason this translation lives in the per-track pivot rather than over the joined
     * string: the layer that tells MP3 from MP2 is a column on the SAME track row, and the
     * pairing is gone once the values are concatenated.
     */
    public function testMpegAudioLayerIsResolvedPerTrackNotAcrossTheJoinedValue(): void
    {
        $repo = self::createStub(MediaRowEnrichmentRepository::class);
        $repo->method('fetchMultiTrackColumns')
            ->willReturn(Result::successWithArray([
                1 => [
                    ['media_file_id' => 1, 'format' => 'MPEG Audio', 'format_profile' => 'Layer 3', 'stream_order' => 0, 'id' => 10],
                    ['media_file_id' => 1, 'format' => 'MPEG Audio', 'format_profile' => 'Layer 2', 'stream_order' => 1, 'id' => 11],
                    ['media_file_id' => 1, 'format' => 'MPEG Audio', 'format_profile' => null, 'stream_order' => 2, 'id' => 12],
                ],
            ], 'ok'));

        $enricher = $this->makeEnricher($repo, null, null, true);

        $result = $enricher->resolveMultiTrackColumns([$this->makeRow(1)], ['audio.format']);

        self::assertSame('MP3 | MP2 | MPEG Audio', $result[0]->extra['col_audio_format']);
    }

    public function testUnmappedFormatsAreUntouchedWithLabelsEnabled(): void
    {
        $repo = self::createStub(MediaRowEnrichmentRepository::class);
        $repo->method('fetchMultiTrackColumns')
            ->willReturn(Result::successWithArray([
                1 => [
                    ['media_file_id' => 1, 'format' => 'AAC', 'format_profile' => 'LC', 'stream_order' => 0, 'id' => 10],
                    ['media_file_id' => 1, 'format' => 'Opus', 'format_profile' => null, 'stream_order' => 1, 'id' => 11],
                ],
            ], 'ok'));

        $enricher = $this->makeEnricher($repo, null, null, true);

        $result = $enricher->resolveMultiTrackColumns([$this->makeRow(1)], ['audio.format']);

        self::assertSame('AAC | Opus', $result[0]->extra['col_audio_format']);
    }

    /**
     * Translation leaves missing values as placeholders in their original positions.
     */
    public function testEmptyTrackValuesStayInPositionWithLabelsEnabled(): void
    {
        $repo = self::createStub(MediaRowEnrichmentRepository::class);
        $repo->method('fetchMultiTrackColumns')
            ->willReturn(Result::successWithArray([
                1 => [
                    ['media_file_id' => 1, 'format' => 'UTF-8', 'stream_order' => 0, 'id' => 10],
                    ['media_file_id' => 1, 'format' => '  ', 'stream_order' => 1, 'id' => 11],
                    ['media_file_id' => 1, 'format' => null, 'stream_order' => 2, 'id' => 12],
                ],
            ], 'ok'));

        $enricher = $this->makeEnricher($repo, null, null, true);

        $result = $enricher->resolveMultiTrackColumns([$this->makeRow(1)], ['text.format']);

        self::assertSame('SRT | - | -', $result[0]->extra['col_text_format']);
    }

    /**
     * Only `format` is translated. A neighboring column that happens to be visible in the
     * same batch must come back byte-for-byte raw.
     */
    public function testOnlyTheFormatColumnIsTranslated(): void
    {
        $repo = self::createStub(MediaRowEnrichmentRepository::class);
        $repo->method('fetchMultiTrackColumns')
            ->willReturn(Result::successWithArray([
                1 => [[
                    'media_file_id' => 1,
                    'format' => 'MLP FBA',
                    'format_profile' => null,
                    'codec_id' => 'A_TRUEHD',
                    'stream_order' => 0,
                    'id' => 10,
                ]],
            ], 'ok'));

        $enricher = $this->makeEnricher($repo, null, null, true);

        $result = $enricher->resolveMultiTrackColumns([$this->makeRow(1)], ['audio.format', 'audio.codec_id']);

        self::assertSame('TrueHD', $result[0]->extra['col_audio_format']);
        self::assertSame('A_TRUEHD', $result[0]->extra['col_audio_codec_id']);
    }

    // -------------------------------------------------------------------------
    // resolveMediaManagerLookupColumns(). Type-aware id to name resolution
    // -------------------------------------------------------------------------

    public function testSameRemoteTagIdResolvesPerRowInstanceType(): void
    {
        // Remote tag id 29 names DIFFERENT tags in radarr vs sonarr. Each row must be
        // labeled from the map of its own title's connection type.
        $lookupRepo = self::createStub(MediaManagerLookupRepository::class);
        $lookupRepo->method('loadTitleConnectionTypeMap')
            ->willReturn(Result::successWithArray([100 => 'radarr', 200 => 'sonarr'], 'ok'));

        $enricher = $this->makeEnricher(self::createStub(MediaRowEnrichmentRepository::class), $lookupRepo);
        $rows = [
            $this->makeRowWithExtra(1, ['media_title_id' => 100, 'col_mediamanager_title_tags' => '[29]']),
            $this->makeRowWithExtra(2, ['media_title_id' => 200, 'col_mediamanager_title_tags' => '[29]']),
        ];

        $result = $enricher->resolveMediaManagerLookupColumns(
            $rows,
            ['mediamanager_title.tags'],
            ['radarr' => [29 => 'not-black-and-white'], 'sonarr' => [29 => '-rsg']],
            [],
        );

        self::assertSame('not-black-and-white', $result[0]->extra['col_mediamanager_title_tags']);
        self::assertSame('-rsg', $result[1]->extra['col_mediamanager_title_tags']);
    }

    public function testMultipleTagIdsJoinWithPipeSeparator(): void
    {
        $lookupRepo = self::createStub(MediaManagerLookupRepository::class);
        $lookupRepo->method('loadTitleConnectionTypeMap')
            ->willReturn(Result::successWithArray([100 => 'sonarr'], 'ok'));

        $enricher = $this->makeEnricher(self::createStub(MediaRowEnrichmentRepository::class), $lookupRepo);
        $rows = [$this->makeRowWithExtra(1, ['media_title_id' => 100, 'col_mediamanager_title_tags' => '[29,33]'])];

        $result = $enricher->resolveMediaManagerLookupColumns(
            $rows,
            ['mediamanager_title.tags'],
            ['sonarr' => [29 => '-rsg', 33 => 'downloaded']],
            [],
        );

        // ' | ' separator so the cell renderer styles each element independently.
        self::assertSame('-rsg | downloaded', $result[0]->extra['col_mediamanager_title_tags']);
    }

    public function testUnknownTitleTypeFallsBackToRawIdString(): void
    {
        // Title 300 has no connection (NULL / deleted) to absent from the type map to the id
        // cannot be resolved against any per-type map and falls back to its raw string.
        $lookupRepo = self::createStub(MediaManagerLookupRepository::class);
        $lookupRepo->method('loadTitleConnectionTypeMap')
            ->willReturn(Result::successWithArray([], 'ok'));

        $enricher = $this->makeEnricher(self::createStub(MediaRowEnrichmentRepository::class), $lookupRepo);
        $rows = [$this->makeRowWithExtra(1, ['media_title_id' => 300, 'col_mediamanager_title_tags' => '[29]'])];

        $result = $enricher->resolveMediaManagerLookupColumns(
            $rows,
            ['mediamanager_title.tags'],
            ['sonarr' => [29 => '-rsg']],
            [],
        );

        self::assertSame('29', $result[0]->extra['col_mediamanager_title_tags']);
    }

    public function testGenresAndLanguagesRenderAsPipeSeparatedLists(): void
    {
        // Text-array columns need no type lookup at all. No title-type query is made.
        $lookupRepo = $this->createMock(MediaManagerLookupRepository::class);
        $lookupRepo->expects(self::never())->method('loadTitleConnectionTypeMap');

        $enricher = $this->makeEnricher(self::createStub(MediaRowEnrichmentRepository::class), $lookupRepo);
        $rows = [$this->makeRowWithExtra(1, [
            'media_title_id'        => 100,
            'col_title_genres'      => '["Anime","Drama"]',
            'col_mediamanager_file_languages' => '["English","Japanese"]',
        ])];

        $result = $enricher->resolveMediaManagerLookupColumns(
            $rows,
            ['title.genres', 'mediamanager_file.languages'],
            [],
            [],
        );

        self::assertSame('Anime | Drama', $result[0]->extra['col_title_genres']);
        self::assertSame('English | Japanese', $result[0]->extra['col_mediamanager_file_languages']);
    }

    /** The sources a title's details came from show as the keys of their counts, in the stored order. */
    public function testMetadataSourcesRenderAsTheKeysOfTheirCounts(): void
    {
        $enricher = $this->makeEnricher(self::createStub(MediaRowEnrichmentRepository::class), self::createStub(MediaManagerLookupRepository::class));
        $rows = [$this->makeRowWithExtra(1, ['media_title_id' => 100, 'col_title_metadata_sources' => '{"radarr":14,"themoviedb":6,"plex":2}'])];

        $result = $enricher->resolveMediaManagerLookupColumns($rows, ['title.metadata_sources'], [], []);

        self::assertSame('radarr | themoviedb | plex', $result[0]->extra['col_title_metadata_sources']);
    }

    /**
     * A media manager's details are its upstream's, so the column names the upstream right after
     * its manager, as the detail band's Metadata line does, unless the title stores the upstream.
     */
    public function testMetadataSourcesNameAManagersUpstreamRightAfterIt(): void
    {
        $enricher = $this->makeEnricher(self::createStub(MediaRowEnrichmentRepository::class), self::createStub(MediaManagerLookupRepository::class));
        $rows = [
            $this->makeRowWithExtra(1, ['media_title_id' => 100, 'col_title_metadata_sources' => '{"sonarr":14,"plex":2}']),
            $this->makeRowWithExtra(2, ['media_title_id' => 101, 'col_title_metadata_sources' => '{"lidarr":9,"mediainfo":3}']),
            $this->makeRowWithExtra(3, ['media_title_id' => 102, 'col_title_metadata_sources' => '{"plex":5,"sonarr":4,"thetvdb":1}']),
        ];

        $result = $enricher->resolveMediaManagerLookupColumns($rows, ['title.metadata_sources'], [], []);

        self::assertSame('sonarr | thetvdb | plex', $result[0]->extra['col_title_metadata_sources']);
        self::assertSame('lidarr | musicbrainz | mediainfo', $result[1]->extra['col_title_metadata_sources']);
        self::assertSame('plex | sonarr | thetvdb', $result[2]->extra['col_title_metadata_sources']);
    }

    /**
     * Every column the catalog declares as a JSON name list renders as a list, whichever
     * source owns it, so a Plex genre or a TMDB country never shows as JSON text.
     */
    public function testEveryDeclaredJsonNameListColumnRendersAsAList(): void
    {
        $lookupRepo = $this->createMock(MediaManagerLookupRepository::class);
        $lookupRepo->expects(self::never())->method('loadTitleConnectionTypeMap');

        $keys = [];
        $extra = ['media_title_id' => 100];
        foreach (MediaColumnReferenceCatalog::columns() as $key => $column) {
            if (MediaColumnReferenceCatalog::holdsJsonNameList(Cast::toString($column['group'] ?? ''), Cast::toString($column['field'] ?? ''))) {
                $keys[] = $key;
                $extra[Cast::toString($column['row_key'] ?? '')] = '["Drama","Science Fiction"]';
            }
        }
        self::assertContains('plex_title.genres', $keys);
        self::assertContains('themoviedb_title.spoken_languages', $keys);

        $result = $this->makeEnricher(self::createStub(MediaRowEnrichmentRepository::class), $lookupRepo)
            ->resolveMediaManagerLookupColumns([$this->makeRowWithExtra(1, $extra)], $keys);

        foreach ($result[0]->extra as $rowKey => $value) {
            if ($rowKey !== 'media_title_id') {
                self::assertSame('Drama | Science Fiction', $value, $rowKey);
            }
        }
    }

    // The five lookup columns, gated one at a time

    /**
     * Each of the five servarr lookup columns is decoded only when its OWN column is
     * on screen. Every one of those five gates escaped a mutation baseline, because no
     * test ever drove a row that carries a `col_*` value the request did not ask for.
     * and a row always carries all of them once the query selected them.
     *
     * A dropped gate is not merely wasted work: the raw value is the stored JSON, and
     * decoding it in place means a column the user turned OFF still costs the id to name
     * lookups its map needs. A gate stuck ON for the wrong column is the mirror image.
     * the requested column stays raw JSON on screen.
     *
     * This drives one visible column at a time against a row carrying all five raw
     * values, and asserts the other four are untouched.
     */
    #[DataProvider('lookupColumnsAndTheirResolvedValues')]
    public function testOnlyTheVisibleLookupColumnIsDecoded(string $visibleColumn, string $extraKey, string $resolved): void
    {
        $lookupRepo = self::createStub(MediaManagerLookupRepository::class);
        $lookupRepo->method('loadTitleConnectionTypeMap')
            ->willReturn(Result::successWithArray([100 => 'sonarr'], 'ok'));

        $enricher = $this->makeEnricher(self::createStub(MediaRowEnrichmentRepository::class), $lookupRepo);
        $rows = [$this->makeRowWithExtra(1, self::allFiveRawLookupValues())];

        $result = $enricher->resolveMediaManagerLookupColumns(
            $rows,
            [$visibleColumn],
            ['sonarr' => [29 => 'a-tag']],
            ['sonarr' => [7 => 'a-format']],
        );

        $extra = $result[0]->extra;
        self::assertSame($resolved, $extra[$extraKey], $visibleColumn . ' must be decoded');

        foreach (self::allFiveRawLookupValues() as $key => $raw) {
            if ($key === $extraKey || $key === 'media_title_id') {
                continue;
            }
            self::assertSame($raw, $extra[$key], $key . ' must be left alone — its column is not on screen');
        }
    }

    /** @return array<string, array{string, string, string}> */
    public static function lookupColumnsAndTheirResolvedValues(): array
    {
        return [
            'servarr tags'      => ['mediamanager_title.tags', 'col_mediamanager_title_tags', 'a-tag'],
            'custom formats'    => ['mediamanager_file.custom_formats', 'col_mediamanager_file_custom_formats', 'a-format'],
            'title genres'      => ['title.genres', 'col_title_genres', 'Drama | Comedy'],
            'servarr genres'    => ['mediamanager_title.genres', 'col_mediamanager_title_genres', 'Action'],
            'servarr languages' => ['mediamanager_file.languages', 'col_mediamanager_file_languages', 'English | Japanese'],
        ];
    }

    /**
     * With none of the five on screen the whole pass is skipped: nothing is decoded and
     * neither map is loaded. This is the early return, and it is what keeps two extra
     * queries off every render of a table that shows none of these columns.
     */
    public function testNoLookupColumnOnScreenSkipsThePassAndBothMapLoads(): void
    {
        $lookupRepo = $this->createMock(MediaManagerLookupRepository::class);
        $lookupRepo->expects(self::never())->method('loadTagMapsByType');
        $lookupRepo->expects(self::never())->method('loadCustomFormatMapsByType');
        $lookupRepo->expects(self::never())->method('loadTitleConnectionTypeMap');

        $rows = [$this->makeRowWithExtra(1, self::allFiveRawLookupValues())];

        $result = $this->makeEnricher(self::createStub(MediaRowEnrichmentRepository::class), $lookupRepo)
            ->resolveMediaManagerLookupColumns($rows, ['file.filename', 'file.file_size']);

        foreach (self::allFiveRawLookupValues() as $key => $raw) {
            self::assertSame($raw, $result[0]->extra[$key]);
        }
    }

    /**
     * The two id-map loads are gated separately: a table showing tags but not custom
     * formats must not pay for the custom-format map, and vice versa. Each map is loaded
     * only when its own column is asked for AND the caller did not already supply it.
     */
    public function testEachIdMapIsLoadedOnlyForItsOwnColumn(): void
    {
        $lookupRepo = $this->createMock(MediaManagerLookupRepository::class);
        $lookupRepo->expects(self::once())->method('loadTagMapsByType')
            ->willReturn(Result::successWithArray(['sonarr' => [29 => 'a-tag']], 'ok'));
        $lookupRepo->expects(self::never())->method('loadCustomFormatMapsByType');
        $lookupRepo->method('loadTitleConnectionTypeMap')
            ->willReturn(Result::successWithArray([100 => 'sonarr'], 'ok'));

        $rows = [$this->makeRowWithExtra(1, self::allFiveRawLookupValues())];

        $result = $this->makeEnricher(self::createStub(MediaRowEnrichmentRepository::class), $lookupRepo)
            ->resolveMediaManagerLookupColumns($rows, ['mediamanager_title.tags']);

        self::assertSame('a-tag', $result[0]->extra['col_mediamanager_title_tags']);
    }

    /**
     * A caller-supplied map is used as given rather than re-loaded. That is the whole
     * point of the parameter, and the Media Table passes both maps once per request so
     * the enricher does not reload them per call site.
     */
    public function testACallerSuppliedMapIsUsedRatherThanReloaded(): void
    {
        $lookupRepo = $this->createMock(MediaManagerLookupRepository::class);
        $lookupRepo->expects(self::never())->method('loadTagMapsByType');
        $lookupRepo->method('loadTitleConnectionTypeMap')
            ->willReturn(Result::successWithArray([100 => 'sonarr'], 'ok'));

        $rows = [$this->makeRowWithExtra(1, self::allFiveRawLookupValues())];

        $result = $this->makeEnricher(self::createStub(MediaRowEnrichmentRepository::class), $lookupRepo)
            ->resolveMediaManagerLookupColumns($rows, ['mediamanager_title.tags'], ['sonarr' => [29 => 'from-the-caller']], []);

        self::assertSame('from-the-caller', $result[0]->extra['col_mediamanager_title_tags']);
    }

    /**
     * The type map is only consulted for the two id columns. The three text columns
     * carry their own words and need no per-instance namespace. Reading it for them
     * would be one extra query per render of a genres-only table.
     */
    public function testTheConnectionTypeMapIsOnlyLoadedForTheIdColumns(): void
    {
        $lookupRepo = $this->createMock(MediaManagerLookupRepository::class);
        $lookupRepo->expects(self::never())->method('loadTitleConnectionTypeMap');

        $rows = [$this->makeRowWithExtra(1, self::allFiveRawLookupValues())];

        $result = $this->makeEnricher(self::createStub(MediaRowEnrichmentRepository::class), $lookupRepo)
            ->resolveMediaManagerLookupColumns($rows, ['title.genres', 'mediamanager_title.genres', 'mediamanager_file.languages']);

        self::assertSame('Drama | Comedy', $result[0]->extra['col_title_genres']);
    }

    /** A row that does not carry the column at all is left without one, not given an empty. */
    public function testARowMissingTheColumnEntirelyDoesNotGainAnEmptyOne(): void
    {
        $lookupRepo = self::createStub(MediaManagerLookupRepository::class);
        $lookupRepo->method('loadTitleConnectionTypeMap')->willReturn(Result::successWithArray([], 'ok'));

        $rows = [$this->makeRowWithExtra(1, ['media_title_id' => 100])];

        $result = $this->makeEnricher(self::createStub(MediaRowEnrichmentRepository::class), $lookupRepo)
            ->resolveMediaManagerLookupColumns($rows, ['mediamanager_title.tags'], [], []);

        self::assertArrayNotHasKey('col_mediamanager_title_tags', $result[0]->extra);
    }

    // The two list decoders, on their empty and malformed forms

    /**
     * The stored value arrives from SQL, so "no ids" has four spellings and one of them
     * is a JSON string. Each must render as an empty cell rather than as the literal
     * `[]`, a `0`, or a PHP notice.
     *
     * @param mixed $raw
     */
    #[DataProvider('emptyIdListForms')]
    public function testAnEmptyIdListRendersAsAnEmptyCell(mixed $raw): void
    {
        $lookupRepo = self::createStub(MediaManagerLookupRepository::class);
        $lookupRepo->method('loadTitleConnectionTypeMap')->willReturn(Result::successWithArray([100 => 'sonarr'], 'ok'));

        $rows = [$this->makeRowWithExtra(1, ['media_title_id' => 100, 'col_mediamanager_title_tags' => $raw])];

        $result = $this->makeEnricher(self::createStub(MediaRowEnrichmentRepository::class), $lookupRepo)
            ->resolveMediaManagerLookupColumns($rows, ['mediamanager_title.tags'], ['sonarr' => [29 => 'a-tag']], []);

        self::assertSame('', $result[0]->extra['col_mediamanager_title_tags']);
    }

    /** @return array<string, array{mixed}> */
    public static function emptyIdListForms(): array
    {
        return [
            'a NULL column'        => [null],
            'an empty string'      => [''],
            'the empty JSON array' => ['[]'],
            'an empty PHP array'   => [[]],
            'unparseable JSON'     => ['not json at all'],
            'JSON that is not a list' => ['"a string"'],
        ];
    }

    /** The same four-plus spellings on the text decoder, which has its own copy of the guard. */
    #[DataProvider('emptyIdListForms')]
    public function testAnEmptyTextListRendersAsAnEmptyCell(mixed $raw): void
    {
        $lookupRepo = self::createStub(MediaManagerLookupRepository::class);

        $rows = [$this->makeRowWithExtra(1, ['media_title_id' => 100, 'col_title_genres' => $raw])];

        $result = $this->makeEnricher(self::createStub(MediaRowEnrichmentRepository::class), $lookupRepo)
            ->resolveMediaManagerLookupColumns($rows, ['title.genres']);

        self::assertSame('', $result[0]->extra['col_title_genres']);
    }

    /**
     * The text decoder trims each entry, drops the blank ones, and de-duplicates.
     * a genre list stitched from two sources routinely repeats itself, and " Drama"
     * and "Drama" are the same genre.
     */
    public function testTheTextDecoderTrimsDropsBlanksAndDeduplicates(): void
    {
        $lookupRepo = self::createStub(MediaManagerLookupRepository::class);

        $rows = [$this->makeRowWithExtra(1, [
            'media_title_id'  => 100,
            'col_title_genres' => "[\"  Drama \", \"Drama\u{A0}\", \"\", \" \u{A0} \", \"Comedy\"]",
        ])];

        $result = $this->makeEnricher(self::createStub(MediaRowEnrichmentRepository::class), $lookupRepo)
            ->resolveMediaManagerLookupColumns($rows, ['title.genres']);

        self::assertSame('Drama | Comedy', $result[0]->extra['col_title_genres']);
    }

    /** A list of nothing but blanks is an empty cell, not a run of separators. */
    public function testATextListOfNothingButBlanksIsAnEmptyCell(): void
    {
        $lookupRepo = self::createStub(MediaManagerLookupRepository::class);

        $rows = [$this->makeRowWithExtra(1, ['media_title_id' => 100, 'col_title_genres' => '["", "  ", "\t"]'])];

        $result = $this->makeEnricher(self::createStub(MediaRowEnrichmentRepository::class), $lookupRepo)
            ->resolveMediaManagerLookupColumns($rows, ['title.genres']);

        self::assertSame('', $result[0]->extra['col_title_genres']);
    }

    /**
     * The id decoder does NOT de-duplicate: two occurrences of one id are two entries in
     * the stored array, and collapsing them would silently disagree with the source.
     */
    public function testTheIdDecoderKeepsRepeatedIdsRatherThanCollapsingThem(): void
    {
        $lookupRepo = self::createStub(MediaManagerLookupRepository::class);
        $lookupRepo->method('loadTitleConnectionTypeMap')->willReturn(Result::successWithArray([100 => 'sonarr'], 'ok'));

        $rows = [$this->makeRowWithExtra(1, ['media_title_id' => 100, 'col_mediamanager_title_tags' => '[29,29,33]'])];

        $result = $this->makeEnricher(self::createStub(MediaRowEnrichmentRepository::class), $lookupRepo)
            ->resolveMediaManagerLookupColumns($rows, ['mediamanager_title.tags'], ['sonarr' => [29 => 'a-tag']], []);

        self::assertSame('a-tag | a-tag | 33', $result[0]->extra['col_mediamanager_title_tags']);
    }

    /** The five raw stored values a row carries once the query selected all five columns. */
    /** @return array<string, string|int> */
    private static function allFiveRawLookupValues(): array
    {
        return [
            'media_title_id'                  => 100,
            'col_mediamanager_title_tags'          => '[29]',
            'col_mediamanager_file_custom_formats' => '[7]',
            'col_title_genres'                => '["Drama","Comedy"]',
            'col_mediamanager_title_genres'        => '["Action"]',
            'col_mediamanager_file_languages'      => '["English","Japanese"]',
        ];
    }

    public function testBuildMediaServerLinkTargetsTheConnectedServerAndRatingKey(): void
    {
        $db = new SqliteConnection(':memory:');
        self::assertTrue($db->exec(
            "CREATE TABLE connections (
                id INTEGER PRIMARY KEY,
                type TEXT,
                web_url TEXT,
                properties_json TEXT NOT NULL DEFAULT '{}',
                deleted_at TEXT,
                enabled INTEGER,
                address TEXT NOT NULL DEFAULT '',
                port INTEGER NOT NULL DEFAULT 0,
                ssl INTEGER NOT NULL DEFAULT 0,
                base_url TEXT NOT NULL DEFAULT ''
            )",
        ));
        self::assertTrue($db->exec(
            "INSERT INTO connections (id, type, web_url, properties_json, deleted_at, enabled) VALUES (
                4,
                'plex',
                'http://plex.test:32400/',
                '{\"plex.machine_identifier\":\"server-machine-id\"}',
                NULL,
                1
            )",
        ));
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($db);

        $link = $this->makeEnricher(
            self::createStub(MediaRowEnrichmentRepository::class),
            null,
            $mainDatabase,
        )->buildMediaServerLink(MediaServerService::from('plex'), 4, '9876');

        self::assertSame([
            'label' => 'Plex',
            'type' => 'plex',
            'url' => 'http://plex.test:32400/web/index.html#!/server/server-machine-id/details?key=%2Flibrary%2Fmetadata%2F9876',
            'available' => true,
            'in_use' => true,
        ], $link);
        $db->close();
    }

    public function testBuildMediaServerLinkUsesEachProjectsOwnWebClientRoute(): void
    {
        // Jellyfin dropped the `#!` router prefix in 10.8; Emby's web client still uses
        // it. Getting either wrong lands the user on the server's home page, not the item.
        $db = new SqliteConnection(':memory:');
        $this->seedConnection($db, 7, 'jellyfin', 'http://jf.test:8096/');
        $this->seedConnection($db, 8, 'emby', 'http://emby.test:8097/');
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($db);
        $enricher = $this->makeEnricher(
            self::createStub(MediaRowEnrichmentRepository::class),
            null,
            $mainDatabase,
        );

        // A Jellyfin item id is a 32-character hex GUID, not a number.
        self::assertSame([
            'label' => 'Jellyfin',
            'type' => 'jellyfin',
            'url' => 'http://jf.test:8096/web/index.html#/details?id=0769d0280f1284aa2b709a34b4ab861f',
            'available' => true,
            'in_use' => true,
        ], $enricher->buildMediaServerLink(MediaServerService::from('jellyfin'), 7, '0769d0280f1284aa2b709a34b4ab861f'));

        self::assertSame([
            'label' => 'Emby',
            'type' => 'emby',
            'url' => 'http://emby.test:8097/web/index.html#!/item?id=87555',
            'available' => true,
            'in_use' => true,
        ], $enricher->buildMediaServerLink(MediaServerService::from('emby'), 8, '87555'));

        $db->close();
    }

    public function testBuildMediaServerLinkCarriesTheDiscoveredServerId(): void
    {
        // Emby's web client does not resolve a bare `?id=`. It needs the `serverId` its
        // own links carry, which the sync stores on the connection as `mediaserver.server_id`.
        // Jellyfin takes the same parameter on its `#/details` route.
        $db = new SqliteConnection(':memory:');
        $this->seedConnection(
            $db,
            7,
            'jellyfin',
            'http://jf.test:8096/',
            '{"mediaserver.server_id":"ea0dbe7ecd711889fd4472971ac73efd"}',
        );
        $this->seedConnection(
            $db,
            8,
            'emby',
            'http://emby.test:8097/',
            '{"mediaserver.server_id":"5f7b04a82b92ae14e7f812b710ff2025"}',
        );
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($db);
        $enricher = $this->makeEnricher(
            self::createStub(MediaRowEnrichmentRepository::class),
            null,
            $mainDatabase,
        );

        self::assertSame(
            'http://jf.test:8096/web/index.html#/details?id=0769d0280f1284aa2b709a34b4ab861f'
            . '&serverId=ea0dbe7ecd711889fd4472971ac73efd',
            $enricher->buildMediaServerLink(MediaServerService::from('jellyfin'), 7, '0769d0280f1284aa2b709a34b4ab861f')['url'],
        );

        self::assertSame(
            'http://emby.test:8097/web/index.html#!/item?id=87555&serverId=5f7b04a82b92ae14e7f812b710ff2025',
            $enricher->buildMediaServerLink(MediaServerService::from('emby'), 8, '87555')['url'],
        );

        $db->close();
    }

    public function testBuildMediaServerLinkRefusesAConnectionOfAnotherService(): void
    {
        // The satellite tables are shared, so a service/connection mismatch is a real
        // possibility. And would deep-link into the wrong server's web client.
        $db = new SqliteConnection(':memory:');
        $this->seedConnection($db, 7, 'jellyfin', 'http://jf.test:8096/');
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($db);
        $enricher = $this->makeEnricher(
            self::createStub(MediaRowEnrichmentRepository::class),
            null,
            $mainDatabase,
        );

        self::assertFalse($enricher->buildMediaServerLink(MediaServerService::from('emby'), 7, '87555')['available']);
        // …and an unlinked title (no remote id) has nothing to point at.
        self::assertFalse($enricher->buildMediaServerLink(MediaServerService::from('jellyfin'), 7, '')['available']);

        $db->close();
    }

    public function testBuildMediaServerLinkIsUnavailableUntilTheServerIdentifierIsDiscovered(): void
    {
        $db = new SqliteConnection(':memory:');
        self::assertTrue($db->exec(
            "CREATE TABLE connections (
                id INTEGER PRIMARY KEY,
                type TEXT,
                web_url TEXT,
                properties_json TEXT NOT NULL DEFAULT '{}',
                deleted_at TEXT,
                enabled INTEGER,
                address TEXT NOT NULL DEFAULT '',
                port INTEGER NOT NULL DEFAULT 0,
                ssl INTEGER NOT NULL DEFAULT 0,
                base_url TEXT NOT NULL DEFAULT ''
            )",
        ));
        self::assertTrue($db->exec(
            "INSERT INTO connections (id, type, web_url, properties_json, deleted_at, enabled) VALUES (4, 'plex', 'http://plex.test:32400/', '{}', NULL, 1)",
        ));
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($db);

        $link = $this->makeEnricher(
            self::createStub(MediaRowEnrichmentRepository::class),
            null,
            $mainDatabase,
        )->buildMediaServerLink(MediaServerService::from('plex'), 4, '9876');

        self::assertFalse($link['available']);
        self::assertSame('', $link['url']);
        $db->close();
    }

    // buildMediaManagerLink() lidarr album deep-link

    /**
     * Inserts a connection row of the given type into the in-memory connections table.
     */
    private function seedConnection(SqliteConnection $db, int $id, string $type, string $webUrl, string $propertiesJson = '{}'): void
    {
        self::assertTrue($db->exec(
            "CREATE TABLE IF NOT EXISTS connections (
                id INTEGER PRIMARY KEY,
                type TEXT,
                web_url TEXT,
                properties_json TEXT NOT NULL DEFAULT '{}',
                deleted_at TEXT,
                enabled INTEGER,
                address TEXT NOT NULL DEFAULT '',
                port INTEGER NOT NULL DEFAULT 0,
                ssl INTEGER NOT NULL DEFAULT 0,
                base_url TEXT NOT NULL DEFAULT ''
            )",
        ));
        // Values are controlled test fixtures, so a single-quoted literal is safe here.
        $safeType = str_replace("'", "''", $type);
        $safeUrl = str_replace("'", "''", $webUrl);
        $safeProperties = str_replace("'", "''", $propertiesJson);
        self::assertTrue($db->exec(
            "INSERT INTO connections (id, type, web_url, properties_json, deleted_at, enabled) "
            . "VALUES ({$id}, '{$safeType}', '{$safeUrl}', '{$safeProperties}', NULL, 1)",
        ));
    }

    /** Missing or deleted connections suppress links until the connection is live again. */
    public function testMissingAndSoftDeletedConnectionsHaveNoMediaManagerLink(): void
    {
        $db = new SqliteConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $this->seedConnection($db, 5, 'sonarr', 'http://sonarr.test:8989/');
        $enricher = $this->makeEnricher(self::createStub(MediaRowEnrichmentRepository::class), mainDatabase: $main);
        try {
            $missing = $enricher->buildMediaManagerLink(99, 'show', 17);
            $db->exec("UPDATE connections SET deleted_at = '2026-10-01' WHERE id = 5");
            $deleted = $enricher->buildMediaManagerLink(5, 'show', 17);
            $db->exec('UPDATE connections SET deleted_at = NULL WHERE id = 5');
            $live = $enricher->buildMediaManagerLink(5, 'show', 17);
            $unavailable = ['label' => '', 'type' => '', 'url' => '', 'available' => false, 'in_use' => false];
            self::assertSame([$unavailable, $unavailable, [
                'label' => 'Sonarr', 'type' => 'sonarr', 'url' => 'http://sonarr.test:8989/series/show', 'available' => true, 'in_use' => true,
            ]], [$missing, $deleted, $live]);
        } finally {
            $db->close();
        }
    }

    public function testLidarrLinkDeepLinksTheAlbumByMusicBrainzIdNotTheArtistSlug(): void
    {
        // A lidarr album title carries foreign_album_id (MusicBrainz) but its title_slug
        // is NULL. The link must target /album/<foreignAlbumId>, not the generic artist
        // endpoint. And the empty slug must not short-circuit availability.
        $db = new SqliteConnection(':memory:');
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($db);
        $this->seedConnection($db, 5, 'lidarr', 'http://lidarr.test:8686/');

        $link = $this->makeEnricher(
            self::createStub(MediaRowEnrichmentRepository::class),
            null,
            $mainDatabase,
        )->buildMediaManagerLink(5, '', 90489, '49148585-b05f-3e3e-8391-3955b4d62560');

        self::assertSame([
            'label'     => 'Lidarr',
            'type'      => 'lidarr',
            'url'       => 'http://lidarr.test:8686/album/49148585-b05f-3e3e-8391-3955b4d62560',
            'available' => true,
            'in_use' => true,
        ], $link);
        $db->close();
    }

    public function testLidarrLinkIsUnavailableWithoutAMusicBrainzAlbumId(): void
    {
        $db = new SqliteConnection(':memory:');
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($db);
        $this->seedConnection($db, 5, 'lidarr', 'http://lidarr.test:8686/');

        $link = $this->makeEnricher(
            self::createStub(MediaRowEnrichmentRepository::class),
            null,
            $mainDatabase,
        )->buildMediaManagerLink(5, 'some-slug', 90489, null);

        self::assertFalse($link['available']);
        self::assertSame('', $link['url']);
        $db->close();
    }

    public function testNonLidarrLinkStillUsesTheTitleSlugAndEndpoint(): void
    {
        // Sonarr/Radarr are unchanged: the link is built from the title slug and the
        // ServarrTypeMeta endpoint. The foreignAlbumId argument is ignored for them.
        $db = new SqliteConnection(':memory:');
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($db);
        $this->seedConnection($db, 2, 'radarr', 'http://radarr.test:7878/');

        $link = $this->makeEnricher(
            self::createStub(MediaRowEnrichmentRepository::class),
            null,
            $mainDatabase,
        )->buildMediaManagerLink(2, 'the-matrix', 42, 'ignored-mb-id');

        self::assertSame('Radarr', $link['label']);
        self::assertSame('radarr', $link['type']);
        self::assertSame('http://radarr.test:7878/movie/the-matrix', $link['url']);
        self::assertTrue($link['available']);
        $db->close();
    }

    // buildMusicBrainzLinks()

    public function testBuildMusicBrainzLinksMapsEachEntityToItsBrowsableUrl(): void
    {
        $links = $this->makeEnricher(self::createStub(MediaRowEnrichmentRepository::class))
            ->buildMusicBrainzLinks([
                'artist'        => 'aaaa-artist',
                'release_group' => 'bbbb-rg',
                'release'       => 'cccc-rel',
                'recording'     => 'dddd-rec',
                'work'          => 'eeee-work',
            ]);

        $byEntity = [];
        foreach ($links as $link) {
            $byEntity[$link['entity']] = $link['url'];
        }

        self::assertSame('https://musicbrainz.org/artist/aaaa-artist', $byEntity['artist']);
        // release_group maps to the hyphenated MB path, not the underscore key.
        self::assertSame('https://musicbrainz.org/release-group/bbbb-rg', $byEntity['release_group']);
        self::assertSame('https://musicbrainz.org/release/cccc-rel', $byEntity['release']);
        self::assertSame('https://musicbrainz.org/recording/dddd-rec', $byEntity['recording']);
        self::assertSame('https://musicbrainz.org/work/eeee-work', $byEntity['work']);
    }

    public function testBuildMusicBrainzLinksSkipsEmptyIds(): void
    {
        $links = $this->makeEnricher(self::createStub(MediaRowEnrichmentRepository::class))
            ->buildMusicBrainzLinks([
                'artist'        => 'has-id',
                'release_group' => '',
                'release'       => '   ',
            ]);

        self::assertCount(1, $links);
        self::assertSame('artist', $links[0]['entity']);
    }

    // -------------------------------------------------------------------------
    // resolveStyleMatchSets(). Styles on a capped JSON column, decided in SQL
    // -------------------------------------------------------------------------

    /**
     * @param list<UiPreset> $presets
     */
    private function makeJsonStyleEvaluator(array $presets): StyleEvaluator
    {
        return new StyleEvaluator(
            $presets,
            new MediaServerGroupVisibility(StubConnectionRegistry::allScanProviders()->providers()),
        );
    }

    /** @param array<int, array<string, mixed>> $styles */
    private function makeStylePreset(array $styles): UiPreset
    {
        return new UiPreset(
            id       : 1,
            type     : 'style',
            name     : 'JSON',
            isSystem : false,
            isHidden : false,
            config   : ['version' => 1, 'styles' => $styles],
            createdAt: '',
            updatedAt: '',
        );
    }

    /**
     * @param string[] $values
     * @return array<string, mixed>
     */
    private function jsonStyle(string $field, string $operator, array $values, string $icon = 'fa-flag'): array
    {
        return [
            'id'         => 'js_' . $field . '_' . $operator,
            'enabled'    => true,
            'columns'    => [['source' => 'general', 'field' => $field]],
            'operator'   => $operator,
            'values'     => $values,
            'decoration' => ['icon' => $icon, 'iconColor' => '', 'borderColor' => '', 'textColor' => ''],
        ];
    }

    /**
     * The rule compiles to a BOUND LIKE against the full column and the returned ids land on
     * the evaluator as that rule's match set. The whole reason this pass exists, since the
     * projected cell is only a {@see MediaColumnReferenceCatalog::JSON_BLOB_DISPLAY_CAP}-char
     * preview.
     */
    public function testJsonBlobStyleCompilesABoundLikeAndAppliesTheMatchSet(): void
    {
        $captured = null;
        $repo = $this->createMock(MediaRowEnrichmentRepository::class);
        $repo->expects(self::once())
            ->method('fetchJsonBlobStyleMatches')
            ->willReturnCallback(function (string $group, SqlFragment $condition, array $ids) use (&$captured): Result {
                $captured = ['group' => $group, 'condition' => $condition, 'ids' => $ids];

                return Result::successWithArray([7 => true], 'ok');
            });

        $evaluator = $this->makeJsonStyleEvaluator([
            $this->makeStylePreset([$this->jsonStyle('extra', 'contains', ['"IsTruncated"'])]),
        ]);

        $enricher = $this->makeEnricher($repo);
        $rows = [$this->makeRow(7), $this->makeRow(8)];

        $out = $enricher->resolveStyleMatchSets($rows, ['general.extra'], $evaluator);
        self::assertSame($rows, $out);

        self::assertIsArray($captured);
        self::assertSame('general', $captured['group']);
        self::assertSame([7, 8], $captured['ids']);

        /** @var SqlFragment $condition */
        $condition = $captured['condition'];
        self::assertStringContainsString('LIKE', $condition->sql);
        self::assertStringContainsString('"mediainfo_general_tracks"."extra_json"', $condition->sql);
        // The needle is bound, never inlined. Its quotes would otherwise close the literal.
        self::assertStringNotContainsString('IsTruncated', $condition->sql);
        self::assertContains('%"IsTruncated"%', array_map(
            static fn(array $b): mixed => $b[0],
            array_values($condition->bindings),
        ));

        // The evaluator now answers that rule from the set, for a row whose cell text
        // (a truncated preview) carries no trace of the key.
        self::assertNotNull($evaluator->evaluate('general.extra', '{"Attachments":"a.jpg"}', 7));
        self::assertNull($evaluator->evaluate('general.extra', '{"Attachments":"a.jpg"}', 8));
    }

    /** A negative style marks the files outside the positive form's set, one with no track row included. */
    public function testANegativeJsonBlobStyleMarksTheFilesItsPositiveFormDoesNot(): void
    {
        $captured = null;
        $repo = self::createStub(MediaRowEnrichmentRepository::class);
        $repo->method('fetchJsonBlobStyleMatches')
            ->willReturnCallback(function (string $group, SqlFragment $condition) use (&$captured): Result {
                $captured = $condition;

                return Result::successWithArray([7 => true], 'ok');
            });
        $evaluator = $this->makeJsonStyleEvaluator([
            $this->makeStylePreset([$this->jsonStyle('extra', 'not_contains', ['"IsTruncated"'])]),
        ]);

        $this->makeEnricher($repo)->resolveStyleMatchSets([$this->makeRow(7), $this->makeRow(8)], ['general.extra'], $evaluator);

        self::assertInstanceOf(SqlFragment::class, $captured);
        self::assertStringNotContainsString('NOT', $captured->sql);
        self::assertNull($evaluator->evaluate('general.extra', '{"Attachments":"a.jpg"}', 7));
        self::assertNotNull($evaluator->evaluate('general.extra', null, 8));
    }

    /**
     * The null pair is empties-aware here exactly as it is in the filter: these columns are
     * never SQL NULL, so `IS NULL` alone would match nothing forever.
     */
    public function testJsonBlobStyleNullOperatorCompilesTheEmptyDocumentSet(): void
    {
        $captured = null;
        $repo = self::createStub(MediaRowEnrichmentRepository::class);
        $repo->method('fetchJsonBlobStyleMatches')
            ->willReturnCallback(function (string $group, SqlFragment $condition, array $ids) use (&$captured): Result {
                $captured = $condition;

                return Result::successWithArray([], 'ok');
            });

        $evaluator = $this->makeJsonStyleEvaluator([
            $this->makeStylePreset([$this->jsonStyle('misc', 'is_null', [])]),
        ]);

        $this->makeEnricher($repo)->resolveStyleMatchSets([$this->makeRow(1)], ['general.misc'], $evaluator);

        self::assertInstanceOf(SqlFragment::class, $captured);
        self::assertStringContainsString('"misc_json" IS NULL', $captured->sql);
        self::assertStringContainsString("'{}'", $captured->sql);
        self::assertStringContainsString("'[]'", $captured->sql);
    }

    /**
     * A failed query must not lose the page. The rule simply gets no set and keeps its
     * ordinary in-memory evaluation, matching the batch fetch's own tolerance.
     */
    public function testAFailedMatchQueryLeavesTheRuleToItsInMemoryEvaluation(): void
    {
        $repo = self::createStub(MediaRowEnrichmentRepository::class);
        $repo->method('fetchJsonBlobStyleMatches')
            ->willReturn(Result::databaseFailure('boom')->withCategory('test'));

        $evaluator = $this->makeJsonStyleEvaluator([
            $this->makeStylePreset([$this->jsonStyle('extra', 'contains', ['"IsTruncated"'])]),
        ]);

        $rows = [$this->makeRow(7)];
        $out = $this->makeEnricher($repo)->resolveStyleMatchSets($rows, ['general.extra'], $evaluator);
        self::assertSame($rows, $out);

        // No set registered so the value still decides, for whatever the preview holds.
        self::assertNotNull($evaluator->evaluate('general.extra', '{"IsTruncated":"Yes"}', 7));
    }

    /**
     * The multi-track grains carry their documents in full (828 chars at the production
     * maximum) and are matched from the row value, so they must never reach this pass. Nor
     * may any ordinary column, or every page would run pointless queries.
     */
    public function testOnlyTheCappedGeneralColumnsTriggerAQuery(): void
    {
        $repo = $this->createMock(MediaRowEnrichmentRepository::class);
        $repo->expects(self::never())->method('fetchJsonBlobStyleMatches');

        $evaluator = $this->makeJsonStyleEvaluator([
            $this->makeStylePreset([
                ['id' => 'v1', 'enabled' => true, 'columns' => [['source' => 'video', 'field' => 'extra']],
                    'operator' => 'contains', 'values' => ['x'],
                    'decoration' => ['icon' => 'fa-v', 'iconColor' => '', 'borderColor' => '', 'textColor' => '']],
            ]),
        ]);

        $this->makeEnricher($repo)->resolveStyleMatchSets(
            [$this->makeRow(1)],
            ['video.extra', 'file.filename', 'general.format'],
            $evaluator,
        );
    }

    /** No evaluator (or no rows) means no work at all. */
    public function testNoEvaluatorOrNoRowsSkipsTheRepositoryEntirely(): void
    {
        $repo = $this->createMock(MediaRowEnrichmentRepository::class);
        $repo->expects(self::never())->method('fetchJsonBlobStyleMatches');

        $enricher = $this->makeEnricher($repo);
        $rows = [$this->makeRow(1)];

        self::assertSame($rows, $enricher->resolveStyleMatchSets($rows, ['general.extra'], null));
        self::assertSame([], $enricher->resolveStyleMatchSets([], ['general.extra'], $this->makeJsonStyleEvaluator([])));
    }

    /** A module's deep link service reaches the enricher through the production registry wiring. */
    public function testNewMediaServerBuildsALinkThroughItsModulesDeepLinkService(): void
    {
        $descriptors = FakeConnectionModule::$descriptors;
        $services = FakeConnectionModule::$services;
        $db = new SqliteConnection(':memory:');
        try {
            FakeConnectionModule::$descriptors = [
                new ConnectionTypeDescriptor('fakeserver', ConnectionRole::MediaServer, 'Fake Server', 1234, null, ScanRequests::Off),
                new ConnectionTypeDescriptor('fakemanager', ConnectionRole::MediaManager, 'Fake Manager', 1235, null, ScanRequests::All),
            ];
            FakeConnectionModule::$services = [];
            ConnectionTypes::install([...ConnectionsDefinitions::MODULES, FakeConnectionModule::class]);
            $main = self::createStub(MainDatabase::class);
            $main->method('getDb')->willReturn($db);
            $this->seedConnection($db, 9, 'fakeserver', 'http://fake.test/base/', '{"server.handle":"remote server/one"}');
            $this->seedConnection($db, 10, 'fakemanager', 'http://manager.test/');
            $enricher = $this->makeEnricher(self::createStub(MediaRowEnrichmentRepository::class), mainDatabase: $main);
            $unavailable = ['label' => '', 'type' => '', 'url' => '', 'available' => false, 'in_use' => false];
            self::assertSame($unavailable, $enricher->buildMediaServerLink(MediaServerService::from('fakeserver'), 9, 'item/a b'));
            self::assertSame($unavailable, $enricher->buildMediaManagerLink(10, 'a-title', 7));

            FakeConnectionModule::$services = [FakeMediaServerDeepLink::class];
            $enricher = $this->makeEnricher(self::createStub(MediaRowEnrichmentRepository::class), mainDatabase: $main);
            self::assertSame([
                'label' => 'Fake Server',
                'type' => 'fakeserver',
                'url' => 'http://fake.test/base/items/item%2Fa%20b?server=remote%20server%2Fone',
                'available' => true,
                'in_use' => true,
            ], $enricher->buildMediaServerLink(MediaServerService::from('fakeserver'), 9, ' item/a b '));
        } finally {
            $db->close();
            FakeConnectionModule::$descriptors = $descriptors;
            FakeConnectionModule::$services = $services;
            ConnectionTypes::install(ConnectionsDefinitions::MODULES);
        }
    }

    public function testAlbumLinkUsesTheCatalogLabel(): void
    {
        FakeConnectionModule::$descriptors = [
            new ConnectionTypeDescriptor('lidarr', ConnectionRole::MediaManager, 'Fake Server', 1234, null, ScanRequests::Off),
        ];
        FakeConnectionModule::$services = [ServarrDeepLink::class];
        ConnectionTypes::install([FakeConnectionModule::class]);
        try {
            $db = new SqliteConnection(':memory:');
            try {
                $main = self::createStub(MainDatabase::class);
                $main->method('getDb')->willReturn($db);
                $this->seedConnection($db, 5, 'lidarr', 'http://arr');
                $enricher = $this->makeEnricher(self::createStub(MediaRowEnrichmentRepository::class), mainDatabase: $main);
                self::assertSame('Fake Server', $enricher->buildMediaManagerLink(5, '', 7, 'album-id')['label']);
            } finally {
                $db->close();
            }
        } finally {
            FakeConnectionModule::$services = [];
            ConnectionTypes::install(ConnectionsDefinitions::MODULES);
        }
    }

    public function testSeriesLinkUsesTheCatalogLabel(): void
    {
        FakeConnectionModule::$descriptors = [
            new ConnectionTypeDescriptor('sonarr', ConnectionRole::MediaManager, 'Fake Server', 1234, null, ScanRequests::Off),
        ];
        FakeConnectionModule::$services = [ServarrDeepLink::class];
        ConnectionTypes::install([FakeConnectionModule::class]);
        try {
            $db = new SqliteConnection(':memory:');
            try {
                $main = self::createStub(MainDatabase::class);
                $main->method('getDb')->willReturn($db);
                $this->seedConnection($db, 5, 'sonarr', 'http://arr');
                $enricher = $this->makeEnricher(self::createStub(MediaRowEnrichmentRepository::class), mainDatabase: $main);
                self::assertSame('Fake Server', $enricher->buildMediaManagerLink(5, 'show', 7, null)['label']);
            } finally {
                $db->close();
            }
        } finally {
            FakeConnectionModule::$services = [];
            ConnectionTypes::install(ConnectionsDefinitions::MODULES);
        }
    }

}
