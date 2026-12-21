<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Config\AppSettingsRepository;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryRepository;
use App\Tasks\TrackEdit\TrackPropertyReverter;
use App\Tasks\TrackEdit\TrackRevertCheck;
use App\Web\Controllers\MediaDetailController;
use App\Web\Http\Request;
use App\Web\Presenters\MediaHistoryPresenter;
use App\Web\Services\MediaTableService;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
final class MediaDetailControllerTest extends TestCase
{
    private MediaDetailController $controller;
    private \App\Core\Database\SqliteConnection $castDb;

    /** @var MockObject&MediaTableService */
    private MediaTableService $mediaTableService;
    /** @var Stub&ViewRenderer */
    private ViewRenderer $viewRenderer;
    /** @var MockObject&LoggerInterface */
    private LoggerInterface $logger;
    /** @var Stub&\App\Web\Repositories\AlbumArtistTextRepository */
    private \App\Web\Repositories\AlbumArtistTextRepository $albumArtistTexts;
    /** @var Stub&\App\Web\Repositories\TitleDetailsRepository */
    private \App\Web\Repositories\TitleDetailsRepository $titleDetails;
    /** @var Stub&\App\Web\Services\SetEpisodeOrderPreview */
    private \App\Web\Services\SetEpisodeOrderPreview $orderPreview;
    /** @var MockObject&\App\Web\Services\EpisodeMatchingPlaces */
    private \App\Web\Services\EpisodeMatchingPlaces $places;

    protected function setUp(): void
    {
        $this->mediaTableService = $this->createMock(MediaTableService::class);
        $this->viewRenderer = self::createStub(ViewRenderer::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->albumArtistTexts = self::createStub(\App\Web\Repositories\AlbumArtistTextRepository::class);
        $mediaInfo = self::createStub(\App\MediaInfo\Database\MediaInfoRepository::class);
        $mediaInfo->method('findRecordByMediaFileId')->willReturn(\App\Core\Models\Result::logicFailure('No record.'));
        $this->titleDetails = self::createStub(\App\Web\Repositories\TitleDetailsRepository::class);
        $this->orderPreview = self::createStub(\App\Web\Services\SetEpisodeOrderPreview::class);
        $this->places = $this->createMock(\App\Web\Services\EpisodeMatchingPlaces::class);
        $resultHandler = new ResultHandler($this->logger);
        // No stored setting, so every one reads its default.
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturn(\App\Core\Models\Result::logicFailure('Not stored.'));

        $this->controller = new MediaDetailController(
            $this->mediaTableService,
            $this->viewRenderer,
            $resultHandler,
            $this->logger,
            $this->makeHistoryPresenter(),
            self::createStub(LibraryRepository::class),
            $settings,
            $mediaInfo,
            $this->titleDetails,
            new \App\Core\Utils\ByteFormatter(),
            new \App\Core\Utils\LanguageUtils(),
            $this->makeCastRepository(),
            $this->makeTitleTagStrip(),
            $this->makeTitleEditService(),
            $this->makeComparisonRepository(),
            $this->makeTitleCommandsRepository(),
            self::createStub(\App\Config\Registry\LibraryRegistry::class),
            \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
            $this->orderPreview,
            self::createStub(\App\Web\Repositories\FolderEventsRepository::class),
            self::createStub(\App\Web\Services\MetadataChoicePanels::class),
            $this->albumArtistTexts,
            $this->places,
            self::currentFile(),
        );
    }

    /** The Edit title service is final, so a real one runs over an empty in-memory library. */
    private function makeTitleEditService(): \App\MediaManager\MediaManagerTitleEditService
    {
        return (new \Tests\Support\MediaManager\TitleEditDatabase())->service(
            new \App\MediaManager\MediaManagerTitleEditors([]),
            self::createStub(\App\Core\Cache\VersionedCache::class),
        );
    }

    /**
     * MediaHistoryPresenter is final and cannot be mocked.
     * These tests exercise history errors.
     * A real presenter over mocked collaborators satisfies the constructor.
     */
    private function makeHistoryPresenter(): MediaHistoryPresenter
    {
        $byteFormatter = new \App\Core\Utils\ByteFormatter();
        $dateFormatterFactory = new \App\Core\Utils\DateFormatterFactory(
            self::createStub(\App\Config\Config::class),
            new \App\Config\Automatic\AutomaticSettings(),
        );
        return new MediaHistoryPresenter(
            self::createStub(ViewRenderer::class),
            $byteFormatter,
            new \App\Tasks\Execution\TaskRegistry(),
            $dateFormatterFactory,
            new \App\Library\Restore\TrashSourceResolver(
                $this->logger,
                \Tests\Support\TrashLocationsFactory::forConfig(self::createStub(\App\Config\Config::class)),
            ),
            \Tests\Support\Files\FixedWritePolicy::readAndWrite(),
            self::noTrackReverts(),
            \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
        );
    }

    private function makeCastRepository(): \App\Web\Repositories\TitleCastRepository
    {
        $this->castDb = new \App\Core\Database\SqliteConnection(':memory:');
        $main = self::createStub(\App\Core\Database\MainDatabase::class);
        $main->method('getDb')->willReturn($this->castDb);
        $main->method('getDatabasePath')->willReturn(':memory:');
        (new \App\Core\Database\Schema\CurrentSchema($main, new \App\Core\Database\Schema\SchemaDdlOperations($main, $this->logger)))->create();
        return new \App\Web\Repositories\TitleCastRepository($main, new \App\Core\Database\SqliteRunnerFactory(), $this->logger);
    }

    /** The title commands read the cast repository's in-memory schema. */
    private function makeTitleCommandsRepository(): \App\Web\Repositories\MediaTitleCommandsRepository
    {
        $main = self::createStub(\App\Core\Database\MainDatabase::class);
        $main->method('getDb')->willReturn($this->castDb);
        $main->method('getDatabasePath')->willReturn(':memory:');
        return new \App\Web\Repositories\MediaTitleCommandsRepository($main, new \App\Core\Database\SqliteRunnerFactory(), $this->logger);
    }

    /**
     * The copy values answer the episode file and the title folder named in the body, each
     * with its title, and leave out a row with no title. The two rows share a title, so its
     * Edit Title connections come along, none here.
     */
    public function testCopyValuesAnswerTheTitleBehindEachRow(): void
    {
        $now = "'2026-10-28 00:00:00'";
        foreach ([
            "INSERT INTO media_titles (id, title, title_path, kind, release_year, tvdb_id, created_at, updated_at) VALUES (5, 'Severance', '/tv/Severance', 'series', 2022, 371980, $now, $now)",
            "INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (50, 5, $now, $now)",
            "INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (1, 5, 1, $now, $now)",
            "INSERT INTO media_entries (id, media_volume_id, media_title_id, number, name, created_at, updated_at) VALUES (1, 1, 5, 9, 'The We We Are', $now, $now)",
            "INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES (1, 50, 5, 1, $now)",
            "INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (7, 50, '/tv/Severance/Season 01/E09.mkv', 'E09.mkv', 'mkv', 1, 1, $now)",
        ] as $sql) {
            self::assertTrue($this->castDb->exec($sql), $sql);
        }
        $this->places->method('of')->willReturn(\App\Core\Models\Result::successWithArray([]));
        $request = self::createStub(Request::class);
        $request->method('getBodyParam')->willReturnMap([
            ['files', [], [7, '7', 0, 99]],
            ['folders', [], ['/tv/Severance/Season 01', '']],
        ]);

        $response = $this->controller->copyValues($request);

        $title = ['title' => 'Severance', 'title_year' => 'Severance (2022)'];
        $links = ['musicbrainz_release_link' => '',
            'musicbrainz_release_group_link' => '', 'musicbrainz_artist_link' => '', 'musicbrainz_track_link' => ''];
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['ok' => true, 'data' => [
            'rows' => [
                ['key' => 'file:7', 'title_id' => 5, 'values' => $title + ['title_code' => 'Severance S01E09', 'entry_title' => 'The We We Are'] + $links],
                ['key' => 'folder:/tv/Severance/Season 01', 'title_id' => 5, 'values' => $title + ['title_code' => '', 'entry_title' => ''] + $links],
            ],
            'titles' => [['id' => 5, 'name' => 'Severance', 'path' => '/tv/Severance', 'edit_connections' => [], 'episode_orders' => false, 'matches' => true]],
            'member' => 'Episode',
        ]], json_decode($response->getBody(), true));
    }

    /**
     * The one series of a menu that a media server with episode orders holds carries where its
     * card stands on Episode Matching, which the Edit submenu opens in place of Set Episode Order in
     * Media Servers, because one series' order is changed only on its card. Several series carry
     * none, because their rows set them all at once, and their places are never read.
     */
    public function testCopyValuesGiveOneSeriesThePlaceOfItsCardOnEpisodeMatching(): void
    {
        $now = "'2026-10-28 00:00:00'";
        foreach ([
            "INSERT INTO media_titles (id, title, title_path, kind, release_year, tvdb_id, created_at, updated_at) VALUES (5, 'Severance', '/tv/Severance', 'series', 2022, 371980, $now, $now), (6, 'Pluribus', '/tv/Pluribus', 'series', 2025, 1, $now, $now)",
            "INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (50, 5, $now, $now), (60, 6, $now, $now)",
            "INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (7, 50, '/tv/Severance/E09.mkv', 'E09.mkv', 'mkv', 1, 1, $now), (8, 60, '/tv/Pluribus/E01.mkv', 'E01.mkv', 'mkv', 1, 1, $now)",
        ] as $sql) {
            self::assertTrue($this->castDb->exec($sql), $sql);
        }
        $place = \App\Web\Presenters\EpisodeMatchingPlace::of('switch', 'Severance', 2022, '', '371980');
        $this->orderPreview->method('titlesWithOrders')->willReturnArgument(0);
        $this->places->expects(self::once())->method('of')->with([5])->willReturn(\App\Core\Models\Result::successWithArray([5 => $place]));
        $answer = function (array $files): array {
            $request = self::createStub(Request::class);
            $request->method('getBodyParam')->willReturnMap([['files', [], $files], ['folders', [], []]]);
            /** @var array{data: array{titles: list<array<string, mixed>>}} $data */
            $data = json_decode($this->controller->copyValues($request)->getBody(), true);

            return $data['data']['titles'];
        };

        self::assertSame([['url' => '/metadata-matches/episodes?view=orders&group=switch&q=tvdb-371980', 'tooltip' => $place->tooltip]], array_column($answer([7]), 'episode_matching'));
        self::assertSame([], array_column($answer([7, 8]), 'episode_matching'), 'Several series carry no place.');
    }

    /**
     * A button that opens a series' card never depends on a media server holding the series, so the
     * one series of a menu carries its place although no media server holds it, and a movie carries
     * none, because a movie has no episode order.
     */
    public function testCopyValuesGiveOneSeriesThatNoMediaServerHoldsItsPlaceAndAMovieNone(): void
    {
        $now = "'2026-10-28 00:00:00'";
        foreach ([
            "INSERT INTO media_titles (id, title, title_path, kind, release_year, tvdb_id, created_at, updated_at) VALUES (5, 'Severance', '/tv/Severance', 'series', 2022, 371980, $now, $now), (6, 'Heat', '/movies/Heat', 'movie', 1995, NULL, $now, $now)",
            "INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (50, 5, $now, $now), (60, 6, $now, $now)",
            "INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (7, 50, '/tv/Severance/E09.mkv', 'E09.mkv', 'mkv', 1, 1, $now), (8, 60, '/movies/Heat/Heat.mkv', 'Heat.mkv', 'mkv', 1, 1, $now)",
        ] as $sql) {
            self::assertTrue($this->castDb->exec($sql), $sql);
        }
        $place = \App\Web\Presenters\EpisodeMatchingPlace::of('switch', 'Severance', 2022, '', '371980');
        $this->orderPreview->method('titlesWithOrders')->willReturn([]);
        $this->places->expects(self::exactly(2))->method('of')->with([5])->willReturn(\App\Core\Models\Result::successWithArray([5 => $place]));
        $answer = function (array $files): array {
            $request = self::createStub(Request::class);
            $request->method('getBodyParam')->willReturnMap([['files', [], $files], ['folders', [], []]]);
            /** @var array{data: array{titles: list<array<string, mixed>>}} $data */
            $data = json_decode($this->controller->copyValues($request)->getBody(), true);

            return array_column($data['data']['titles'], 'episode_matching', 'id');
        };

        self::assertSame([5 => $place->toArray()], $answer([7]));
        self::assertSame([5 => $place->toArray()], $answer([7, 8]), 'The one series beside a movie carries its place.');
        self::assertSame([], $answer([8]), 'A movie carries no place.');
    }

    /**
     * The title panel's menu reads where a series' card stands on Episode Matching whether or not a
     * media server holds the series, and never reads it for a movie or an album.
     */
    public function testTheTitlePanelReadsThePlaceOfEverySeriesAndOfNoOtherTitle(): void
    {
        $kinds = [5 => 'series', 6 => 'movie', 7 => 'album'];
        $this->orderPreview->method('titlesWithOrders')->willReturn([]);
        $this->albumArtistTexts->method('ofTitle')->willReturn(\App\Core\Models\Result::logicFailure('No artists.'));
        $asked = [];
        $this->places->method('of')->willReturnCallback(static function (array $ids) use (&$asked): \App\Core\Models\Result {
            $asked[] = $ids;

            return \App\Core\Models\Result::successWithArray([5 => \App\Web\Presenters\EpisodeMatchingPlace::of('switch', 'Severance', 2022, '95396', '')]);
        });
        $this->mediaTableService->method('fetchTitleDetail')->willReturnCallback(static fn(int $titleId): \App\Core\Models\Result => \App\Core\Models\Result::successWithArray(['id' => $titleId, 'kind' => $kinds[$titleId] ?? '']));
        $this->mediaTableService->method('fetchDetail')->willReturnCallback(static fn(int $fileId): \App\Core\Models\Result => \App\Core\Models\Result::successWithArray(['id' => $fileId, 'media_title_id' => $fileId, 'kind' => $kinds[$fileId] ?? '']));
        $shown = [];
        $this->viewRenderer->method('render')->willReturnCallback(static function (string $view, array $data = []) use (&$shown): string {
            if (array_key_exists('titleEpisodeMatching', $data)) {
                $place = $data['titleEpisodeMatching'];
                $shown[] = is_array($place) ? array_keys($place) : $place;
            }

            return 'body';
        });

        foreach (array_keys($kinds) as $id) {
            $request = new Request('GET', '/', routeParams: ['id' => (string) $id]);
            $this->controller->titleDetailFromTitleId($request);
            $this->controller->titleDetailFromMediaFileId($request);
        }

        self::assertSame([['url', 'tooltip'], ['url', 'tooltip'], null, null, null, null], $shown);
        self::assertSame([[5], [5]], $asked);
    }

    /**
     * A post of a selection of the whole Media table ran out of memory reading the titles of
     * every row, so the answer reads at most the first 2,000 rows of a post that holds more.
     */
    public function testCopyValuesReadsAtMostTheFirst2000RowsOfALargerPost(): void
    {
        $now = "'2026-10-28 00:00:00'";
        $this->castDb->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (5, 'Severance', '/tv/Severance', 'series', $now, $now)");
        $this->castDb->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (50, 5, $now, $now)");
        $this->castDb->exec('BEGIN');
        for ($id = 1; $id <= 2500; $id++) {
            $this->castDb->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ($id, 50, '/tv/Severance/E$id.mkv', 'E$id.mkv', 'mkv', 1, 1, $now)");
        }
        $this->castDb->exec('COMMIT');
        $this->places->method('of')->willReturn(\App\Core\Models\Result::successWithArray([]));
        $request = self::createStub(Request::class);
        $request->method('getBodyParam')->willReturnMap([
            ['files', [], range(1, 500_000)],
            ['folders', [], ['/tv/Severance']],
        ]);

        $response = $this->controller->copyValues($request);

        self::assertSame(200, $response->getStatusCode());
        /** @var array{data: array{rows: list<array{key: string}>}} $answer */
        $answer = json_decode($response->getBody(), true);
        $keys = array_column($answer['data']['rows'], 'key');
        self::assertCount(\App\Config\SettingsRegistry::MEDIA_COPY_VALUES_MAX_ROWS, $keys);
        self::assertSame(['file:1', 'file:2000'], [$keys[0], $keys[1999]]);
    }

    /** The comparison reads the cast repository's in-memory schema. */
    private function makeComparisonRepository(): \App\Web\Repositories\MediaComparisonRepository
    {
        $main = self::createStub(\App\Core\Database\MainDatabase::class);
        $main->method('getDb')->willReturn($this->castDb);
        $main->method('getDatabasePath')->willReturn(':memory:');
        return new \App\Web\Repositories\MediaComparisonRepository($main, new \App\Core\Database\SqliteRunnerFactory(), $this->logger, new \App\Library\Scanner\FilmFileRoleParser());
    }

    /** The lane reads the cast repository's in-memory schema, which holds no tags. */
    private function makeTitleTagStrip(): \App\Web\Presenters\TitleTagStrip
    {
        $main = self::createStub(\App\Core\Database\MainDatabase::class);
        $main->method('getDb')->willReturn($this->castDb);
        $main->method('getDatabasePath')->willReturn(':memory:');
        $factory = new \App\Core\Database\SqliteRunnerFactory();
        return new \App\Web\Presenters\TitleTagStrip(
            new \App\Library\TitleTags\TitleTagAssignmentRepository($main, $this->logger, $factory, \Tests\Support\TitleTagStackFactory::over($main, $this->logger, $factory)->changes),
            new \App\Library\TitleTags\TitleTagRepository($main, $this->logger, $factory),
            self::createStub(\App\Web\Security\CsrfService::class),
            self::createStub(\App\Config\Config::class),
            $this->viewRenderer,
            new ResultHandler($this->logger),
            \Tests\Support\TitleAppTagEditorFactory::create($main, $this->logger, $factory),
            self::createStub(\App\Web\Services\TitleModalArt::class),
            new \App\Web\Presenters\TitleTagChangeText(new \App\Core\Utils\DateFormatter()),
            new \App\Web\Query\TitleTagHistoryQuery($main, $this->logger, $factory),
        );
    }

    protected function tearDown(): void
    {
        $this->castDb->close();
    }

    public function testCastPanelUnknownTitleReturns404(): void
    {
        $response = $this->controller->titleCastPanel(new Request('GET', '/partials/title/999/cast', routeParams: ['id' => '999']));
        self::assertSame(404, $response->getStatusCode());
        self::assertStringContainsString('role="alert"', $response->getBody());
    }

    /** A failed read answers 500 and keeps the database's message, which can quote SQL, in the log. */
    public function testCastPanelFailedReadReturns500WithoutTheDatabaseMessage(): void
    {
        self::assertTrue($this->castDb->exec('DROP TABLE media_title_people'));

        $response = $this->controller->titleCastPanel(new Request('GET', '/partials/title/1/cast', routeParams: ['id' => '1']));

        self::assertSame(500, $response->getStatusCode());
        self::assertStringContainsString('The cast could not be loaded.', $response->getBody());
        self::assertStringNotContainsString('media_title_people', $response->getBody());
    }

    public function testCastPanelInvalidIdReturns400(): void
    {
        $this->logger->expects($this->once())->method('notice');
        $response = $this->controller->titleCastPanel(new Request('GET', '/partials/title/0/cast', routeParams: ['id' => '0']));
        self::assertSame(400, $response->getStatusCode());
    }

    /**
     * The selection band's Files pane compares the selected files of one title, coded as that
     * title's kind with their season, and says nothing of a cap the selection stays under.
     */
    public function testTheSelectionsFilesPaneComparesTheSelectedFiles(): void
    {
        $this->seedSelectionFiles();
        $this->mediaTableService->expects(self::once())->method('fetchSelectionPage')
            ->with(self::anything(), [101, 100], ['/tv/Show/Season 01'], \App\Config\SettingsRegistry::MEDIA_SELECTION_PANE_FILE_CAP + 1)
            ->willReturn(\App\Core\Models\Result::successWithArray([100, 101]));
        $this->mediaTableService->expects(self::never())->method('fetchSelectionCount');
        $rendered = [];
        $this->viewRenderer->method('render')->willReturnCallback(static function (string $view, array $data) use (&$rendered): string {
            $rendered = ['view' => $view] + $data;
            return 'files body';
        });

        $response = $this->controller->selectionFilesPanel($this->selectionRequest([101, 100, 0], ['/tv/Show/Season 01', '']));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('files body', $response->getBody());
        self::assertSame('partials/media-detail/comparison.php', $rendered['view']);
        /** @var list<\App\Web\Repositories\MediaComparisonFile> $files */
        $files = $rendered['files'];
        self::assertSame([100, 101], array_map(static fn(\App\Web\Repositories\MediaComparisonFile $file): int => $file->id, $files));
        self::assertSame(\App\Config\Model\MediaKind::Series, $rendered['kind']);
        self::assertTrue($rendered['withVolume']);
        self::assertSame('', $rendered['capNote']);
        self::assertArrayNotHasKey('opensFiles', $rendered);
    }

    /** Past the cap, the pane reads the first files and says how many it left out. */
    public function testTheSelectionsTotalsPaneNamesTheCap(): void
    {
        $this->seedSelectionFiles();
        $cap = \App\Config\SettingsRegistry::MEDIA_SELECTION_PANE_FILE_CAP;
        $this->mediaTableService->method('fetchSelectionPage')->willReturn(\App\Core\Models\Result::successWithArray(range(100, 100 + $cap)));
        $this->mediaTableService->expects(self::once())->method('fetchSelectionCount')->willReturn(\App\Core\Models\Result::successWithInt(1234));
        $rendered = [];
        $this->viewRenderer->method('render')->willReturnCallback(static function (string $view, array $data) use (&$rendered): string {
            $rendered = ['view' => $view] + $data;
            return 'totals body';
        });

        $response = $this->controller->selectionFilesPanel($this->selectionRequest([100], [], ['view' => 'totals']));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('partials/media-detail/totals.php', $rendered['view']);
        self::assertInstanceOf(\App\Web\Presenters\MediaTrackTotals::class, $rendered['totals']);
        self::assertSame(2, $rendered['totals']->fileCount);
        self::assertSame('The first 500 of 1,234 selected files, in table order.', $rendered['capNote']);
    }

    public function testTheSelectionsPaneFailsQuietlyWhenTheSelectionCannotBeRead(): void
    {
        $this->mediaTableService->method('fetchSelectionPage')->willReturn(\App\Core\Models\Result::databaseFailure('database is locked'));

        $response = $this->controller->selectionFilesPanel($this->selectionRequest([100], []));

        self::assertSame(500, $response->getStatusCode());
        self::assertStringNotContainsString('database is locked', $response->getBody());
    }

    /** Two episodes of a series, in the in-memory library the cast tests share. */
    private function seedSelectionFiles(): void
    {
        $now = "'2026-10-28 00:00:00'";
        foreach ([
            "INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'Show', '/tv/Show', 'series', $now, $now)",
            "INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (10, 1, $now, $now)",
            "INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (100, 10, '/tv/Show/Season 01/a.mkv', 'a.mkv', 'mkv', 1, 1, $now)",
            "INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (101, 10, '/tv/Show/Season 01/b.mkv', 'b.mkv', 'mkv', 1, 1, $now)",
        ] as $sql) {
            self::assertTrue($this->castDb->exec($sql));
        }
    }

    /**
     * @param list<int> $files
     * @param list<string> $folders
     * @param array<string, string> $query
     */
    private function selectionRequest(array $files, array $folders, array $query = []): Request
    {
        return new Request('POST', '/partials/media-selection/files', $query, [], ['files' => $files, 'folders' => $folders]);
    }

    public function testCastPaneListsTheWholeCast(): void
    {
        self::assertTrue($this->castDb->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'Movie', '/movies/Movie', 'movie', '2026-10-03 00:00:00', '2026-10-03 00:00:00')"));
        for ($i = 1; $i <= 15; $i++) {
            self::assertTrue($this->castDb->exec("INSERT INTO people (id, name, created_at, updated_at) VALUES ($i, 'Actor $i', '2026-10-03 00:00:00', '2026-10-03 00:00:00')"));
            self::assertTrue($this->castDb->exec("INSERT INTO media_title_people (media_title_id, person_id, role_kind, sort_order, created_at, updated_at) VALUES (1, $i, 'actor', $i, '2026-10-03 00:00:00', '2026-10-03 00:00:00')"));
        }
        $this->viewRenderer->method('render')->willReturnCallback(static function (string $view, array $data): string {
            self::assertSame('partials/media-detail-cast-panel.php', $view);
            self::assertInstanceOf(\App\Web\Repositories\TitleCast::class, $data['cast']);
            self::assertCount(15, $data['cast']->members);
            self::assertSame(15, $data['cast']->total);
            return 'cast body';
        });
        $response = $this->controller->titleCastPanel(new Request('GET', '/partials/title/1/cast', routeParams: ['id' => '1']));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('cast body', $response->getBody());
    }

    /** An album's panel and its details carry its artists, and no other title asks for them. */
    public function testOnlyAnAlbumAsksForItsArtists(): void
    {
        $texts = new \App\Web\Repositories\AlbumArtistTexts(new \App\Web\Repositories\ArtistText('Band', 'Text.', [], '', '', '', ''));
        $asked = [];
        $this->albumArtistTexts->method('ofTitle')->willReturnCallback(static function (int $titleId) use (&$asked, $texts): \App\Core\Models\Result {
            $asked[] = $titleId;

            return $titleId === 4 ? \App\Core\Models\Result::databaseFailure('Busy.') : \App\Core\Models\Result::successWithObject($texts);
        });
        $kinds = [3 => 'album', 4 => 'album', 5 => 'movie'];
        $this->mediaTableService->method('fetchTitleDetail')->willReturnCallback(static fn(int $titleId): \App\Core\Models\Result => \App\Core\Models\Result::successWithArray(['id' => $titleId, 'kind' => $kinds[$titleId] ?? '']));
        $this->mediaTableService->method('fetchDetail')->willReturnCallback(static fn(int $fileId): \App\Core\Models\Result => \App\Core\Models\Result::successWithArray(['id' => $fileId, 'media_title_id' => $fileId, 'kind' => $kinds[$fileId] ?? '']));
        $this->titleDetails->method('fetchSummary')->willReturnCallback(static fn(int $titleId): \App\Core\Models\Result => \App\Core\Models\Result::successWithObject(new \App\Web\Repositories\TitleDetailsSummary($titleId, $kinds[$titleId] ?? '', '', '', '', '', '', '', 0.0, '', '', 0, 0, 0.0, 0, 0, [], [], [], [], [])));
        $rendered = [];
        $this->viewRenderer->method('render')->willReturnCallback(static function (string $view, array $data = []) use (&$rendered): string {
            if (array_key_exists('albumArtists', $data)) {
                self::assertInstanceOf(\App\Web\Repositories\AlbumArtistTexts::class, $data['albumArtists']);
                $rendered[] = $data['albumArtists']->artist?->name;
            }

            return 'body';
        });

        foreach (array_keys($kinds) as $id) {
            $request = new Request('GET', '/', routeParams: ['id' => (string) $id]);
            $this->controller->titleDetailFromTitleId($request);
            $this->controller->titleDetailFromMediaFileId($request);
            $this->controller->titleDetailsPanel($request);
        }

        self::assertSame(['Band', 'Band', 'Band', null, null, null, null, null, null], $rendered);
        self::assertSame([3, 3, 3, 4, 4, 4], $asked);
    }

    public function testTitleDetailInvalidIdJsonReturns404(): void
    {
        $request = self::createStub(Request::class);
        $request->method('getIntRoute')->willReturn(0);
        $request->method('wantsJson')->willReturn(true);
        $this->mediaTableService->expects($this->never())->method('fetchDetail');

        $response = $this->controller->titleDetailFromMediaFileId($request);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertStringContainsString('Invalid media file ID', $response->getBody());
    }

    public function testFileHistoryJsonInvalidIdReturns400(): void
    {
        $request = self::createStub(Request::class);
        $request->method('getIntRoute')->willReturn(0);
        $this->logger->expects($this->once())->method('notice');

        $response = $this->controller->fileHistoryJson($request);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertStringContainsString('Invalid media file ID', $response->getBody());
    }

    /**
     * A folder's path is decoded once more than the request's own sweep sees it, so a NUL byte
     * encoded twice reaches the controller as `%00`. The decode refuses it with a log line, and
     * the folder reads as not named, where the library guard used to answer 403 with no line.
     */
    public function testAFolderPathWithANulByteEncodedTwiceIsRefusedAndLogged(): void
    {
        \App\Core\Http\InputNulByteRefusals::take();
        $request = new Request('GET', '/partials/folder-history', ['path' => '/media/tv%00']);

        $html = $this->controller->folderHistory($request);
        $json = $this->controller->folderHistoryJson($request);

        $this->assertSame(400, $html->getStatusCode());
        $this->assertSame(400, $json->getStatusCode());
        $this->assertCount(2, \App\Core\Http\InputNulByteRefusals::take());
    }

    public function testTitleByPathMissingPathReturns400(): void
    {
        $request = self::createStub(Request::class);
        $request->method('getStringQuery')->willReturn('');
        $this->logger->expects($this->once())->method('notice');

        $response = $this->controller->titleByPath($request);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertStringContainsString('path is required', $response->getBody());
    }
    // The id guard, and the envelope every JSON answer carries

    /**
     * The media-file id arrives from the URL and this is the only check on it before
     * the repository sees it. `max(…, 0)` then `< 1` is the guard, and every piece of it
     * escaped a mutation baseline: the floor could be ±1 and the comparison could be
     * `<= 1`, which refuses id 1. A real row, and the first one every fresh install has.
     *
     * `Request::getIntRoute()` has already coerced the URL segment, so a non-numeric id
     * arrives as 0 and is refused here rather than reaching a query as a bare `(int)`.
     */
    #[DataProvider('routeIdsAndWhetherTheyAreRefused')]
    public function testTheMediaFileIdGuardRefusesEverythingBelowOne(int $routeId, bool $refused): void
    {
        $request = self::createStub(Request::class);
        $request->method('getIntRoute')->willReturn($routeId);
        $request->method('wantsJson')->willReturn(true);

        $this->mediaTableService->method('fetchDetail')
            ->willReturn(\App\Core\Models\Result::successWithArray(['id' => $routeId], 'ok'));

        $response = $this->controller->titleDetailFromMediaFileId($request);
        $body = self::decode($response);

        self::assertSame($refused ? 404 : 200, $response->getStatusCode(), 'route id ' . $routeId);
        // Both sides of the guard answer a well-formed envelope, so neither the refusal
        // nor the accepted detail can report the other's flag.
        self::assertSame(!$refused, $body['ok'] ?? null, 'route id ' . $routeId);
        if ($refused) {
            self::assertArrayNotHasKey('data', $body);
        } else {
            self::assertSame(['id' => $routeId], $body['data'] ?? null);
            self::assertArrayNotHasKey('error', $body);
        }
    }

    /** @return array<string, array{int, bool}> */
    public static function routeIdsAndWhetherTheyAreRefused(): array
    {
        return [
            'zero, which is what a non-numeric segment coerces to' => [0, true],
            'a negative id'    => [-1, true],
            'far negative'     => [\PHP_INT_MIN, true],
            'the lowest real row' => [1, false],
            'an ordinary id'   => [4_242, false],
        ];
    }

    /** The same guard on the history endpoint, which answers 400 rather than 404. */
    #[DataProvider('routeIdsAndWhetherTheyAreRefused')]
    public function testTheHistoryEndpointRefusesTheSameIdsWithItsOwnStatus(int $routeId, bool $refused): void
    {
        $request = self::createStub(Request::class);
        $request->method('getIntRoute')->willReturn($routeId);

        $this->mediaTableService->method('fetchFileHistory')
            ->willReturn(\App\Core\Models\Result::successWithArray([], 'ok'));

        $response = $this->controller->fileHistoryJson($request);

        self::assertSame($refused ? 400 : 200, $response->getStatusCode(), 'route id ' . $routeId);
    }

    /**
     * Every JSON answer is `{ok, …}` and the detail panel branches on `ok` alone. The
     * flag was flippable and the `error` key deletable on all three failure paths: a
     * refused request with the flag stuck true renders the panel from `undefined`, which
     * shows an empty detail pane rather than the message the request came back with.
     */
    public function testAnInvalidIdIsAWellFormedFailureEnvelope(): void
    {
        $request = self::createStub(Request::class);
        $request->method('getIntRoute')->willReturn(0);
        $request->method('wantsJson')->willReturn(true);

        $body = self::decode($this->controller->titleDetailFromMediaFileId($request));

        self::assertFalse($body['ok'] ?? null);
        self::assertSame('Invalid media file ID.', $body['error'] ?? null);
        self::assertArrayNotHasKey('data', $body);
    }

    /** A service failure carries the service's OWN message through the same envelope. */
    public function testAServiceFailureIsAWellFormedFailureEnvelopeWithoutItsDatabaseText(): void
    {
        $request = self::createStub(Request::class);
        $request->method('getIntRoute')->willReturn(7);
        $this->mediaTableService->method('fetchFileHistory')
            ->willReturn(\App\Core\Models\Result::databaseFailure('the history table is unreadable'));

        $response = $this->controller->fileHistoryJson($request);
        $body = self::decode($response);

        self::assertSame(500, $response->getStatusCode());
        self::assertFalse($body['ok'] ?? null);
        self::assertSame(ReaderMessage::DATABASE_ERROR, $body['error'] ?? null);
    }

    /** A service refusing its input answers 400, neither a missing item nor a server error. */
    public function testAnInvalidArgumentFailureAnswers400(): void
    {
        $request = self::createStub(Request::class);
        $request->method('getIntRoute')->willReturn(7);
        $this->mediaTableService->method('fetchFileHistory')
            ->willReturn(\App\Core\Models\Result::invalidArgumentFailure('folder path is required.'));

        $response = $this->controller->fileHistoryJson($request);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('folder path is required.', self::decode($response)['error'] ?? null);
    }

    /** @return iterable<string, array{bool}> */
    public static function sourceReadOutcomes(): iterable
    {
        yield 'missing file' => [false];
        yield 'unreadable source' => [true];
    }

    /** History responses preserve the real source read outcome and its message. */
    #[DataProvider('sourceReadOutcomes')]
    public function testHistoryEndpointsDistinguishMissingFilesFromFailedReads(bool $unreadable): void
    {
        $main = self::createStub(\App\Core\Database\MainDatabase::class);
        $main->method('getDb')->willReturn($this->castDb);
        $repository = new \App\Web\Repositories\FileHistoryRepository(new \App\Core\Utils\SystemMonotonicClock(), $main, $this->logger, new \App\Core\Database\SqliteRunnerFactory(), new \App\Web\Repositories\FileHistoryIdentities($main, $this->logger, new \App\Core\Database\SqliteRunnerFactory()));
        if ($unreadable) {
            $this->castDb->setAuthorizer(static fn(int $action): int => $action === \SQLite3::READ ? \SQLite3::DENY : \SQLite3::OK);
        }
        $this->mediaTableService->method('fetchFileHistory')->willReturnCallback($repository->fetchFileHistoryByMediaFileId(...));
        $request = new Request('GET', '/partials/file/1/history', query: ['media_file_id' => '1'], routeParams: ['id' => '1']);
        try {
            foreach (['fileHistory', 'fileHistoryJson'] as $endpoint) {
                $response = $this->controller->$endpoint($request);
                self::assertSame($unreadable ? 500 : 404, $response->getStatusCode(), $endpoint);
                if ($unreadable) {
                    self::assertStringContainsString(ReaderMessage::DATABASE_ERROR, $response->getBody());
                    self::assertStringNotContainsString('media_files', $response->getBody());
                    self::assertStringNotContainsString('Media file not found', $response->getBody());
                } else {
                    self::assertStringContainsString('Media file not found for id=1.', $response->getBody());
                }
            }
            self::assertSame($unreadable ? 500 : 404, $this->controller->fileHistoryTasks($request)->getStatusCode());
        } finally {
            $this->castDb->setAuthorizer(null);
        }
    }

    /** A missing path is refused with the same envelope, before the service is consulted. */
    public function testAMissingPathIsAWellFormedFailureEnvelope(): void
    {
        $request = self::createStub(Request::class);
        $request->method('getStringQuery')->willReturn('   ');
        $this->mediaTableService->expects(self::never())->method('fetchTitleByPath');

        $response = $this->controller->titleByPath($request);
        $body = self::decode($response);

        self::assertSame(400, $response->getStatusCode());
        self::assertFalse($body['ok'] ?? null);
        self::assertSame('path is required', $body['error'] ?? null);
    }

    /** A work folder's folder history is served like a library folder's. */
    public function testAWorkFolderFolderHistoryIsServed(): void
    {
        $libraries = self::createStub(LibraryRepository::class);
        $libraries->method('listPathStrings')->willReturnCallback(
            static fn(?array $libraryIds = null, bool $includeWorkFolders = false): \App\Core\Models\Result => \App\Core\Models\Result::successWithArray(
                $includeWorkFolders ? ['/media/tv', '/downloads'] : ['/media/tv'],
            ),
        );
        $controller = new MediaDetailController(
            $this->mediaTableService,
            $this->viewRenderer,
            new ResultHandler($this->logger),
            $this->logger,
            $this->makeHistoryPresenter(),
            $libraries,
            self::createStub(AppSettingsRepository::class),
            self::createStub(\App\MediaInfo\Database\MediaInfoRepository::class),
            self::createStub(\App\Web\Repositories\TitleDetailsRepository::class),
            new \App\Core\Utils\ByteFormatter(),
            new \App\Core\Utils\LanguageUtils(),
            $this->makeCastRepository(),
            $this->makeTitleTagStrip(),
            $this->makeTitleEditService(),
            $this->makeComparisonRepository(),
            $this->makeTitleCommandsRepository(),
            self::createStub(\App\Config\Registry\LibraryRegistry::class),
            \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
            self::createStub(\App\Web\Services\SetEpisodeOrderPreview::class),
            self::createStub(\App\Web\Repositories\FolderEventsRepository::class),
            self::createStub(\App\Web\Services\MetadataChoicePanels::class),
            self::createStub(\App\Web\Repositories\AlbumArtistTextRepository::class),
            self::createStub(\App\Web\Services\EpisodeMatchingPlaces::class),
            self::currentFile(),
        );
        $request = new Request('GET', '/partials/folder-history', ['path' => '/downloads/Gamma', 'granularity' => 'week']);
        $this->mediaTableService->method('fetchFolderGrowth')
            ->willReturn(\App\Core\Models\Result::successWithArray(['granularity' => 'week', 'buckets' => []], 'ok'));

        self::assertSame(200, $controller->folderHistoryJson($request)->getStatusCode());
    }

    /**
     * A share on another computer that no library names is never asked about, by the title
     * lookup or by either folder history, so a page that names one cannot make the server
     * open a connection to that computer.
     */
    public function testAShareOutsideEveryLibraryIsNeverAsked(): void
    {
        $libraries = self::createStub(LibraryRepository::class);
        $libraries->method('listPathStrings')->willReturn(\App\Core\Models\Result::successWithArray(['/media/tv']));
        $disk = new \Tests\Support\Files\InProcessDiskQuestions();
        $controller = new MediaDetailController(
            $this->mediaTableService,
            $this->viewRenderer,
            new ResultHandler($this->logger),
            $this->logger,
            $this->makeHistoryPresenter(),
            $libraries,
            self::createStub(AppSettingsRepository::class),
            self::createStub(\App\MediaInfo\Database\MediaInfoRepository::class),
            self::createStub(\App\Web\Repositories\TitleDetailsRepository::class),
            new \App\Core\Utils\ByteFormatter(),
            new \App\Core\Utils\LanguageUtils(),
            $this->makeCastRepository(),
            $this->makeTitleTagStrip(),
            $this->makeTitleEditService(),
            $this->makeComparisonRepository(),
            $this->makeTitleCommandsRepository(),
            self::createStub(\App\Config\Registry\LibraryRegistry::class),
            \Tests\Support\Files\ProbeGuardFactory::silentShare('//attacker/share', $disk),
            self::createStub(\App\Web\Services\SetEpisodeOrderPreview::class),
            self::createStub(\App\Web\Repositories\FolderEventsRepository::class),
            self::createStub(\App\Web\Services\MetadataChoicePanels::class),
            self::createStub(\App\Web\Repositories\AlbumArtistTextRepository::class),
            self::createStub(\App\Web\Services\EpisodeMatchingPlaces::class),
            self::currentFile(),
        );
        $this->mediaTableService->method('fetchTitleByPath')->willReturn(\App\Core\Models\Result::successWithArray([]));
        $this->mediaTableService->method('pathExistsInDatabase')->willReturn(\App\Core\Models\Result::successWithArray(['exists' => false]));
        $request = new Request('GET', '/partials/folder-history', ['path' => '//attacker/share/x.mkv', 'granularity' => 'week']);

        $controller->titleByPath($request);
        self::assertSame(403, $controller->folderHistory($request)->getStatusCode());
        self::assertSame(403, $controller->folderHistoryJson($request)->getStatusCode());

        self::assertSame([], $disk->asked);
    }

    /** And a success is a well-formed success envelope, with no error key on it. */
    public function testASuccessfulHistoryFetchIsAWellFormedSuccessEnvelope(): void
    {
        $request = self::createStub(Request::class);
        $request->method('getIntRoute')->willReturn(7);
        $this->mediaTableService->method('fetchFileHistory')
            ->willReturn(\App\Core\Models\Result::successWithArray(['events' => []], 'ok'));

        $response = $this->controller->fileHistoryJson($request);
        $body = self::decode($response);

        self::assertSame(200, $response->getStatusCode());
        self::assertTrue($body['ok'] ?? null);
        self::assertSame(['events' => []], $body['data'] ?? null);
        self::assertArrayNotHasKey('error', $body);
    }

    /**
     * The SAME refusal answers HTML to a browser navigation and JSON to a fetch. A
     * detail panel swapped in by HTMX reads the body as markup, so a JSON envelope landing
     * there renders `{"ok":false,…}` as text inside the panel. Which is how a 404 comes to
     * look like a corrupted page rather than a missing file.
     */
    public function testTheSameRefusalAnswersHtmlToANavigationAndJsonToAFetch(): void
    {
        $asJson = self::createStub(Request::class);
        $asJson->method('getIntRoute')->willReturn(0);
        $asJson->method('wantsJson')->willReturn(true);

        $asHtml = self::createStub(Request::class);
        $asHtml->method('getIntRoute')->willReturn(0);
        $asHtml->method('wantsJson')->willReturn(false);

        $jsonResponse = $this->controller->titleDetailFromMediaFileId($asJson);
        $htmlResponse = $this->controller->titleDetailFromMediaFileId($asHtml);

        self::assertSame(404, $jsonResponse->getStatusCode());
        self::assertSame(404, $htmlResponse->getStatusCode(), 'the status is the same either way');
        self::assertStringContainsString('application/json', self::contentType($jsonResponse));
        self::assertStringNotContainsString('application/json', self::contentType($htmlResponse));
    }

    /** @return array<string, mixed> */
    private static function decode(\App\Web\Http\Response $response): array
    {
        $decoded = json_decode($response->getBody(), true);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private static function contentType(\App\Web\Http\Response $response): string
    {
        foreach ($response->getHeaders() as $name => $value) {
            if (strtolower((string) $name) === 'content-type') {
                return \App\Core\Utils\Cast::toString($value);
            }
        }

        return '';
    }

    private static function noTrackReverts(): TrackPropertyReverter
    {
        $reverter = self::createStub(TrackPropertyReverter::class);
        $reverter->method('check')->willReturn(TrackRevertCheck::none());

        return $reverter;
    }

    /** A file the library holds live, so no replacement is looked for. */
    private static function currentFile(): \App\Web\Services\Files\CurrentFile
    {
        $logger = new \Tests\Support\Logging\SpyLogger();
        $files = self::createStub(\App\Library\Files\MediaFileRepository::class);

        return new \App\Web\Services\Files\CurrentFile(
            new \App\Library\Files\LiveFileFinder($files, self::createStub(\App\Library\Files\MediaFileEventRepository::class), $logger),
            $files,
            new \App\Core\Utils\ResultHandler($logger),
        );
    }
}
