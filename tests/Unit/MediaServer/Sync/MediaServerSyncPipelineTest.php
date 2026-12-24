<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Sync;

use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Config\Model\PathMapper;
use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionHealthLedger;
use App\Connections\Registry\ConnectionOutage;
use App\Connections\Registry\ConnectionReach;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Progress\WorkProgressListener;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Identity\ChangedRows;
use App\Library\Libraries\LibraryPathCache;
use App\Library\Merge\MetadataMergeService;
use App\MediaServer\MediaServerService;
use App\MediaServer\MusicSectionMode;
use App\MediaServer\Repositories\MediaServerOwedReadRepository;
use App\MediaServer\Repositories\MediaServerUnmatchedSyncRepository;
use App\MediaServer\Support\MediaServerSyncStats;
use App\MediaServer\Sync\MediaServerFeedTitles;
use App\MediaServer\Sync\MediaServerLibrary;
use App\MediaServer\Sync\MediaServerSyncPipeline;
use App\MediaServer\Sync\MediaServerSyncRun;
use App\MediaServer\Sync\MediaServerWalkCover;
use App\MediaServer\ValueObjects\MediaServerLibraryState;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tests\Support\Clock\UnbrokenTimes;
use Tests\Support\Connections\ConnectionReaches;
use Tests\Support\FakeMediaServerSyncAdapter;
use Tests\Support\LargeLibraryTargetRepository;
use Tests\Support\MediaServerSatelliteDatabase;

/**
 * The rules the pipeline owns for every server, driven through an adapter with no server
 * behind it: what joins the sweep, what is never walked, when a watermark is stored, and
 * when the targeted path sweeps and merges.
 */
final class MediaServerSyncPipelineTest extends TestCase
{
    use MediaServerSatelliteDatabase;

    private const string OLD = '2000-01-01 00:00:00';

    /**
     * The library marks name each library that holds a title path, with its stamp tuple and the
     * paths it holds. A library that holds none is not read, and a stamp-less one has an empty mark.
     * The scan time and the walked mark are the ones the library's last walk stored, not the
     * server's now, and a library no walk stored has neither.
     */
    public function testLibraryMarksNameEachLibraryHoldingAPath(): void
    {
        $connectionId = $this->scalar("SELECT id FROM connections WHERE config_key = 'plex_main'");
        foreach (['1' => 400, '4' => 300] as $libraryId => $walkedThrough) {
            self::assertTrue($this->db()->exec("INSERT INTO mediaserver_libraries (connection_id, service, remote_library_id, remote_scanned_at, last_walked_at, created_at, updated_at)
                VALUES ({$connectionId}, 'plex', '{$libraryId}', {$walkedThrough}, '2026-11-19 07:14:00', '2026-11-19 07:14:00', '2026-11-19 07:14:00')"));
        }
        $adapter = new FakeMediaServerSyncAdapter([
            $this->library('1', MediaKind::Movie, '/media/Movies'),
            $this->library('2', MediaKind::Series, '/media/Shows'),
            $this->library('3', MediaKind::Movie, '/media/Kids'),
            new MediaServerLibrary('4', 'Library 4', 'Plex/Library 4', MediaKind::Series, 'series', ['/media/Shows'], [], new MediaServerLibraryState('4', null, null, null, null, null, null)),
            $this->library('5', null, '/media/Movies'),
        ]);

        $marks = $this->pipeline()->libraryMarks($adapter, $this->plex(), ['/media/Movies/Ten', '/media/Shows/Show', '/media/Movies/Ten', '/elsewhere/X']);

        self::assertSame([
            '1' => ['mark' => 'uuid-1|500|500|500|500', 'scan' => '500', 'title_paths' => ['/media/Movies/Ten'], 'walked_through' => 400, 'walked_mark' => '||400||400', 'state_read' => true],
            '2' => ['mark' => 'uuid-2|500|500|500|500', 'scan' => '500', 'title_paths' => ['/media/Shows/Show'], 'walked_through' => null, 'walked_mark' => '', 'state_read' => true],
            '4' => ['mark' => '', 'scan' => '', 'title_paths' => ['/media/Shows/Show'], 'walked_through' => 300, 'walked_mark' => '||300||300', 'state_read' => true],
        ], $marks);
        self::assertSame(['listLibraries', 'libraryState', 'libraryState', 'libraryState'], $adapter->calls);
        self::assertSame([], $this->pipeline()->libraryMarks($adapter, $this->plex(), []));
    }

    /**
     * Reading the marks keys each library's folders once, so its cost does not grow with the
     * library folders Tabularr has. Comparing each title path with each library location, and
     * spelling the location again under every library folder for each pair, made a lab scan's
     * marks for one Jellyfin take minutes with 25 library folders.
     */
    public function testTheMarksDoNotGrowWithTheLibraryFoldersTabularrHas(): void
    {
        $libraries = [];
        for ($library = 1; $library <= 6; $library++) {
            $libraries[] = $this->library((string) $library, MediaKind::Series, '/media/Shows' . $library);
        }
        $titlePaths = [];
        for ($title = 0; $title < 3000; $title++) {
            $titlePaths[] = '/media/Shows' . ($title % 6 + 1) . '/Show ' . $title;
        }
        $row = static fn(int $id, string $path): array => ['id' => $id, 'path' => $path, 'media_type' => 'series', 'title_depth' => 1, 'media_server_connection_ids' => [1, 2]];
        $few = [$row(1, '/media')];
        $many = [];
        for ($folder = 1; $folder <= 200; $folder++) {
            $many[] = $row($folder, '/elsewhere/Folder ' . $folder);
        }
        $many[] = $row(201, '/media');

        $this->timedMarks($libraries, $titlePaths, $few);
        $one = $this->timedMarks($libraries, $titlePaths, $few);
        $two = $this->timedMarks($libraries, $titlePaths, $many);

        self::assertLessThan(4 * max($one, 1_000_000), $two, sprintf(
            '3,000 title paths took %.0f ms against 201 library folders and %.0f ms against one.',
            $two / 1e6,
            $one / 1e6,
        ));
    }

    /**
     * How long the marks of these libraries took to read against these library path rows, in
     * nanoseconds, after checking that each of the six libraries kept its 500 title paths.
     *
     * @param list<MediaServerLibrary> $libraries
     * @param list<string> $titlePaths
     * @param list<array{id: int, path: string, media_type: string, title_depth: int, media_server_connection_ids: list<int>}> $paths
     */
    private function timedMarks(array $libraries, array $titlePaths, array $paths): int
    {
        $pipeline = $this->pipeline(paths: $paths);
        $started = hrtime(true);
        $marks = $pipeline->libraryMarks(new FakeMediaServerSyncAdapter($libraries), $this->plex(), $titlePaths);
        $took = hrtime(true) - $started;
        self::assertNotNull($marks);
        self::assertCount(6, $marks);
        foreach ($marks as $mark) {
            self::assertCount(500, $mark['title_paths']);
        }

        return $took;
    }

    /** A server that cannot list its libraries gives no marks. */
    public function testLibraryMarksAreNullWhenTheListingFails(): void
    {
        $adapter = new FakeMediaServerSyncAdapter([$this->library('1', MediaKind::Movie)], failListing: true);

        self::assertNull($this->pipeline()->libraryMarks($adapter, $this->plex(), ['/media/Ten']));
    }

    public function testAPlainPassLocatesANeverSyncedSeriesAndFetchesItWithoutAWalk(): void
    {
        $this->seedLocateSeries(2);
        $adapter = new FakeMediaServerSyncAdapter([$this->library('2', MediaKind::Series)]);
        $adapter->located = [2 => [['remote_id' => 'new-series', 'library_type' => 'series', 'remote_library_id' => '2']]];

        $logger = new \Tests\Support\Logging\SpyLogger();
        $stats = $this->pipeline(logger: $logger)->syncScopedForPaths($adapter, MediaServerService::from('plex'), new stdClass(), ['/media/Scrubs2'], false, true, null, MusicSectionMode::Exclude)['plex_main'];

        self::assertContains('Finished targeted sync for Plex across 1 folders: fetched 1 titles and 1 items. Read 1 titles, 0 volumes, 0 entries and 0 files. Found 0 unmatched files and 0 paths outside the library. Removed 0 stale records and linked 0 people, with 0 page fetch failures.', $logger->messagesAt(LogLevel::Verbose));
        self::assertSame([2], $adapter->locatedTitleIds);
        self::assertSame(['new-series'], $adapter->targetedRemoteIds);
        self::assertSame([], $adapter->walked);
        self::assertSame(1, $stats->getTitles());
        self::assertSame(0, $this->rowCount('SELECT COUNT(*) FROM mediaserver_libraries'));
    }

    /** A series Plex holds in two libraries is fetched from both, so its row lists both. */
    public function testASeriesLocatedInTwoLibrariesIsFetchedFromBoth(): void
    {
        $this->seedLocateSeries(2);
        $adapter = new FakeMediaServerSyncAdapter([$this->library('2', MediaKind::Series), $this->library('3', MediaKind::Series)]);
        $adapter->located = [2 => [
            ['remote_id' => '40', 'library_type' => 'series', 'remote_library_id' => '2'],
            ['remote_id' => '41', 'library_type' => 'series', 'remote_library_id' => '3'],
        ]];

        $stats = $this->pipeline()->syncScopedForPaths($adapter, MediaServerService::from('plex'), new stdClass(), ['/media/Scrubs2'], false, true, null, MusicSectionMode::Exclude)['plex_main'];

        self::assertSame(['40', '41'], $adapter->targetedRemoteIds);
        self::assertSame([], $adapter->walked);
        self::assertSame(0, $stats->getPagesFailed());
    }

    public function testASeriesAbsentFromItsFolderIsNeitherFetchedNorWalkedAndRecordsNoMiss(): void
    {
        $this->seedLocateSeries(2);
        $adapter = new FakeMediaServerSyncAdapter([$this->library('2', MediaKind::Series)], unmatchedFiles: 12);
        $misses = $this->createMock(MediaServerUnmatchedSyncRepository::class);
        $misses->expects(self::never())->method('recordMiss');
        $pending = $this->createMock(MediaServerOwedReadRepository::class);
        $pending->expects(self::never())->method('forgetConnection');
        $logger = new \Tests\Support\Logging\SpyLogger();

        $this->pipeline(misses: $misses, owedReads: $pending, logger: $logger)->syncScopedForPaths($adapter, MediaServerService::from('plex'), new stdClass(), ['/media/Scrubs2'], false, true, null, MusicSectionMode::Exclude);

        self::assertSame([2], $adapter->locatedTitleIds);
        self::assertSame([], $adapter->targetedRemoteIds);
        self::assertSame([], $adapter->walked);
        self::assertCount(1, array_filter($logger->entries, static fn(array $entry): bool => $entry['level'] === LogLevel::Info && $entry['message'] === 'plex_main: 1 title was not located at its folder, so no library was read.'));
    }

    public function testAForcePassStillWalksANeverSyncedSeries(): void
    {
        $this->seedLocateSeries(2);
        $adapter = new FakeMediaServerSyncAdapter([$this->library('2', MediaKind::Series)]);

        $this->pipeline()->syncScopedForPaths($adapter, MediaServerService::from('plex'), new stdClass(), ['/media/Scrubs2'], true, false, null, MusicSectionMode::Exclude);

        self::assertSame([], $adapter->locatedTitleIds);
        self::assertSame(['2'], $adapter->walked);
    }

    /** More titles than one batch holds are all searched for, a batch at a time, and no library is walked. */
    public function testMoreThanOneBatchOfTitlesIsSearchedInBatches(): void
    {
        for ($id = 2; $id <= SettingsRegistry::MEDIASERVER_MAX_LOCATED_TITLES + 3; $id++) {
            $this->seedLocateSeries($id);
        }
        $adapter = new FakeMediaServerSyncAdapter([$this->library('2', MediaKind::Series)]);
        $logger = new \Tests\Support\Logging\SpyLogger();

        $this->pipeline(logger: $logger)->syncScopedForPaths($adapter, MediaServerService::from('plex'), new stdClass(), ['/media'], false, false, null, MusicSectionMode::Exclude);

        self::assertEqualsCanonicalizing(range(2, SettingsRegistry::MEDIASERVER_MAX_LOCATED_TITLES + 3), $adapter->locatedTitleIds);
        self::assertSame(2, count(array_filter($adapter->calls, static fn(string $call): bool => $call === 'locateTitles')));
        self::assertSame([], $adapter->walked);
        self::assertContains('plex_main: 27 titles were not located at their folders, so no library was read.', $logger->messagesAt(LogLevel::Info));
    }

    /** The titles a batch finds are fetched before the next batch is searched for. */
    public function testEachBatchIsFetchedBeforeTheNextIsSearchedFor(): void
    {
        for ($id = 2; $id <= SettingsRegistry::MEDIASERVER_MAX_LOCATED_TITLES + 2; $id++) {
            $this->seedLocateSeries($id);
        }
        $adapter = new FakeMediaServerSyncAdapter([$this->library('2', MediaKind::Series)]);
        $last = SettingsRegistry::MEDIASERVER_MAX_LOCATED_TITLES + 2;
        $adapter->located = [
            2     => [['remote_id' => 'first', 'library_type' => 'series', 'remote_library_id' => '2']],
            $last => [['remote_id' => 'last', 'library_type' => 'series', 'remote_library_id' => '2']],
        ];

        $stats = $this->pipeline()->syncScopedForPaths($adapter, MediaServerService::from('plex'), new stdClass(), ['/media'], false, false, null, MusicSectionMode::Exclude)['plex_main'];

        self::assertSame(['first', 'last'], $adapter->targetedRemoteIds);
        self::assertSame(2, $stats->getTitles());
        self::assertSame([], $adapter->walked);
    }

    /** A caller that says to stop between two batches ends the searches there, and nothing is walked. */
    public function testTheSearchesStopBetweenTwoBatchesWhenTheCallerSaysSo(): void
    {
        for ($id = 2; $id <= SettingsRegistry::MEDIASERVER_MAX_LOCATED_TITLES + 3; $id++) {
            $this->seedLocateSeries($id);
        }
        $adapter = new FakeMediaServerSyncAdapter([$this->library('2', MediaKind::Series)]);
        $asks = 0;
        $mayGoOn = static function () use (&$asks): bool {
            $asks++;
            return false;
        };

        $stats = $this->pipeline()->syncScopedForPaths($adapter, MediaServerService::from('plex'), new stdClass(), ['/media'], false, false, null, MusicSectionMode::Exclude, null, [], $mayGoOn)['plex_main'];

        self::assertSame(1, $asks);
        self::assertCount(SettingsRegistry::MEDIASERVER_MAX_LOCATED_TITLES, $adapter->locatedTitleIds);
        self::assertTrue($stats->stoppedEarly());
        self::assertSame([], $adapter->walked);
    }

    /**
     * More than one batch of searches that are priced above a walk of the library holding the
     * folders keeps the walk. The library holds ten files, which a walk reads faster than 27 searches.
     */
    public function testSearchesPricedAboveTheWalkKeepTheWalk(): void
    {
        for ($id = 2; $id <= SettingsRegistry::MEDIASERVER_MAX_LOCATED_TITLES + 3; $id++) {
            $this->seedLocateSeries($id);
        }
        $this->seedALibraryOfFiles('2', 10);
        $adapter = new FakeMediaServerSyncAdapter([$this->library('2', MediaKind::Series)]);

        $this->pipeline(targets: $this->targets())->syncScopedForPaths($adapter, MediaServerService::from('plex'), new stdClass(), ['/media'], false, false, null, MusicSectionMode::Exclude);

        self::assertSame([], $adapter->locatedTitleIds);
        self::assertSame(['2'], $adapter->walked);
    }

    /**
     * One title in a library whose stored size costs more to walk is searched for, which is how a
     * scan that adds a few titles to a library read before stays cheap. On Plex a walk of 1,000
     * files costs 1.28 s and the search and read of one title 0.35 s.
     */
    public function testATitleInALibraryThatCostsMoreToWalkIsSearchedFor(): void
    {
        $this->seedLocateSeries(2);
        $this->seedALibraryOfFiles('2', 1_000);
        $adapter = new FakeMediaServerSyncAdapter([$this->library('2', MediaKind::Series)]);

        $this->pipeline(targets: $this->targets())->syncScopedForPaths($adapter, MediaServerService::from('plex'), new stdClass(), ['/media'], false, false, null, MusicSectionMode::Exclude);

        self::assertSame([2], $adapter->locatedTitleIds);
        self::assertSame([], $adapter->walked);
    }

    /**
     * A library no read stored a size for is priced by the files Tabularr indexes in its folders,
     * so the first fill of a small library walks it, and stores its row, in place of a search
     * for each title. A walk of one batch's library is priced too, because one title of a
     * library of one file costs less to walk.
     */
    public function testAFirstFillWalksALibraryWhoseIndexedFilesCostLessThanTheSearches(): void
    {
        $this->seedLocateSeries(2);
        $this->seedLocateSeries(3);
        $adapter = new FakeMediaServerSyncAdapter([$this->library('2', MediaKind::Series)]);

        $this->pipeline(targets: $this->targets())->syncScopedForPaths($adapter, MediaServerService::from('plex'), new stdClass(), ['/media'], false, false, null, MusicSectionMode::Exclude);

        self::assertSame([], $adapter->locatedTitleIds, 'no title of the walked library is searched for');
        self::assertSame(['2'], $adapter->walked);
    }

    /** A library inside the scope is walked at its own folders, and one outside it is not priced. */
    public function testOnlyTheLibrariesThatHoldATitleAreWalkedInPlaceOfItsSearch(): void
    {
        $this->seedLocateSeries(2);
        $adapter = new FakeMediaServerSyncAdapter([$this->library('2', MediaKind::Series, '/media/Scrubs2'), $this->library('3', MediaKind::Series, '/other')]);

        $this->pipeline(targets: $this->targets())->syncScopedForPaths($adapter, MediaServerService::from('plex'), new stdClass(), ['/media'], false, false, null, MusicSectionMode::Exclude);

        self::assertSame([], $adapter->locatedTitleIds);
        self::assertSame(['2'], $adapter->walked);
    }

    /**
     * Makes title 1 the only stored title of the library, with `$files` files, and moves its
     * folder out of the scanned scope, so the library has a size and the pass does not read it by id.
     */
    private function seedALibraryOfFiles(string $libraryId, int $files): void
    {
        $old = self::OLD;
        $this->db()->exec("DELETE FROM mediaserver_titles WHERE remote_id = '99'");
        $this->db()->exec("UPDATE media_titles SET title_path = '/elsewhere/Movie' WHERE id = 1");
        $this->db()->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, leaf_count, created_at, updated_at) VALUES (1, 1, 'plex', '{$libraryId}', '77', 'series', {$files}, '{$old}', '{$old}')");
    }

    public function testAPlainPassLocatesAGoneTargetedItemInsteadOfWalking(): void
    {
        $this->seedKnownTitle();
        $this->db()->exec("UPDATE media_titles SET title = 'Film', kind = 'movie' WHERE id = 2");
        $adapter = new FakeMediaServerSyncAdapter([], fetchItem: static function (MediaServerSyncRun $run, int $titleId, array $item): bool {
            if ($item['remote_id'] === '100') {
                $run->stats->recordGoneTitle($titleId, $item['remote_id']);
            }
            return true;
        });
        $adapter->located = [2 => [['remote_id' => '101', 'library_type' => 'movie', 'remote_library_id' => '1']]];

        $this->pipeline()->syncScopedForPaths($adapter, MediaServerService::from('plex'), new stdClass(), ['/media/Film'], false, false, null, MusicSectionMode::Exclude);

        self::assertSame([2], $adapter->locatedTitleIds);
        self::assertSame(['100', '101'], $adapter->targetedRemoteIds);
        self::assertSame([], $adapter->walked);
    }

    /**
     * The read by id that learns the server no longer holds an id removes that title row at
     * once, rather than leaving it for a full pass's sweep, so the next read of the title does
     * not ask for the gone id again. The title's row of the same server in another library
     * stays, because only its own id was answered as gone, and the title is merged again.
     */
    public function testAPlainPassRemovesTheTitleRowOfAnIdTheServerNoLongerHolds(): void
    {
        $this->seedKnownTitle();
        $old = self::OLD;
        $this->db()->exec("UPDATE media_titles SET title = 'Film', kind = 'movie' WHERE id = 2");
        $this->db()->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES (2, 1, 'plex', '2', '102', 'movie', '{$old}', '{$old}')");
        $adapter = new FakeMediaServerSyncAdapter([$this->library('1', MediaKind::Movie)], fetchItem: static function (MediaServerSyncRun $run, int $titleId, array $item): bool {
            if ($item['remote_id'] === '100') {
                $run->stats->recordGoneTitle($titleId, '100');
            }
            return true;
        });
        self::assertSame(['100', '102'], $this->titleRowIds(2), 'before');

        $stats = $this->pipeline()->syncScopedForPaths($adapter, MediaServerService::from('plex'), new stdClass(), ['/media/Film'], false, false, null, MusicSectionMode::Exclude);

        self::assertSame(['102'], $this->titleRowIds(2), 'after');
        self::assertSame(1, $stats['plex_main']->getSwept());
        self::assertContains(2, $stats['plex_main']->changedRows()->titleIds(), 'the title is merged again');
    }

    /**
     * A request that failed says nothing about whether the server holds the id, as a timeout or
     * a server that is down does not, so the row stays.
     */
    public function testAFailedReadByIdRemovesNoTitleRow(): void
    {
        $this->seedKnownTitle();
        $this->db()->exec("UPDATE media_titles SET title = 'Film', kind = 'movie' WHERE id = 2");
        $adapter = new FakeMediaServerSyncAdapter([$this->library('1', MediaKind::Movie)], fetchItem: static fn(): bool => false);

        $stats = $this->pipeline()->syncScopedForPaths($adapter, MediaServerService::from('plex'), new stdClass(), ['/media/Film'], false, false, null, MusicSectionMode::Exclude);

        self::assertSame(['100'], $this->titleRowIds(2));
        self::assertSame(0, $stats['plex_main']->getSwept());
    }

    /**
     * A movie whose file was replaced has a new item id on Jellyfin and Emby, and the change
     * feed names it, so the pass fetches the title by that id and searches for no name.
     */
    public function testAGoneTitleTheFeedNamedIsFetchedByTheFeedsIdWithoutASearch(): void
    {
        $this->seedKnownTitle();
        $this->db()->exec("UPDATE media_titles SET title = 'Film', kind = 'movie' WHERE id = 2");
        $adapter = new FakeMediaServerSyncAdapter([$this->library('1', MediaKind::Movie)], fetchItem: static function (MediaServerSyncRun $run, int $titleId, array $item): bool {
            if ($item['remote_id'] === '100') {
                $run->stats->recordGoneTitle($titleId, $item['remote_id']);
            }
            return true;
        });

        $this->pipeline()->syncScopedForPaths($adapter, MediaServerService::from('plex'), new stdClass(), [], false, true, null, MusicSectionMode::Exclude, feedTitles: [
            'plex_main' => new MediaServerFeedTitles(['/media/Film'], ['/media/Film' => ['101']]),
        ]);

        self::assertSame([], $adapter->locatedTitleIds, 'no name search');
        self::assertSame(['100', '101'], $adapter->targetedRemoteIds);
        self::assertSame([], $adapter->walked);
    }

    /**
     * A gone title the feed's id read needs no walk, also when another title of the same pass
     * is searched for by name, so the search of the one does not send the other's folder to the walk.
     */
    public function testAGoneTitleTheFeedPlacedIsNotWalkedWhenAnotherTitleIsSearchedFor(): void
    {
        $this->seedKnownTitle();
        $this->db()->exec("UPDATE media_titles SET title = 'Film', kind = 'movie' WHERE id = 2");
        $this->seedLocateSeries(3);
        $adapter = new FakeMediaServerSyncAdapter([$this->library('1', MediaKind::Movie, '/media/Film'), $this->library('3', MediaKind::Series, '/media/Scrubs3')], fetchItem: static function (MediaServerSyncRun $run, int $titleId, array $item): bool {
            if ($item['remote_id'] === '100') {
                $run->stats->recordGoneTitle($titleId, $item['remote_id']);
            }
            return true;
        });

        $this->pipeline()->syncScopedForPaths($adapter, MediaServerService::from('plex'), new stdClass(), ['/media/Scrubs3'], false, true, null, MusicSectionMode::Exclude, feedTitles: [
            'plex_main' => new MediaServerFeedTitles(['/media/Film'], ['/media/Film' => ['101']]),
        ]);

        self::assertSame([3], $adapter->locatedTitleIds, 'only the title the feed did not place is searched for');
        self::assertSame([], $adapter->walked, 'and no library is walked for the title the feed placed');
    }

    /** A title with no stored id is fetched by the feed's id too, from the one library of its kind that holds its folder. */
    public function testANeverSyncedTitleTheFeedNamedIsFetchedByTheFeedsId(): void
    {
        $this->seedLocateSeries(2);
        $fetched = [];
        $adapter = new FakeMediaServerSyncAdapter([$this->library('7', MediaKind::Movie), $this->library('2', MediaKind::Series)], fetchItem: static function (MediaServerSyncRun $run, int $titleId, array $item) use (&$fetched): bool {
            $fetched[] = [$titleId, $item];

            return true;
        });

        $this->pipeline()->syncScopedForPaths($adapter, MediaServerService::from('plex'), new stdClass(), [], false, true, null, MusicSectionMode::Exclude, feedTitles: [
            'plex_main' => new MediaServerFeedTitles(['/media/Scrubs2'], ['/media/Scrubs2' => ['series-9']]),
        ]);

        self::assertSame([], $adapter->locatedTitleIds);
        self::assertSame([[2, ['remote_id' => 'series-9', 'library_type' => 'series', 'remote_library_id' => '2']]], $fetched, 'the id is fetched in the one series library that holds the folder');
        self::assertSame([], $adapter->walked, 'and no library is walked for it');
    }

    /**
     * A movie folder that holds two release files is two movie items on Jellyfin and Emby, and the
     * feed names both. Each is fetched, because a fetch of one leaves the other file with no row
     * while the title counts as read, which lab guest 633 showed on 2026-11-30.
     */
    public function testEveryIdTheFeedGaveOneFolderIsFetched(): void
    {
        $this->seedLocateSeries(2);
        $this->db()->exec("UPDATE media_titles SET kind = 'movie' WHERE id = 2");
        $fetched = [];
        $adapter = new FakeMediaServerSyncAdapter([$this->library('7', MediaKind::Movie)], fetchItem: static function (MediaServerSyncRun $run, int $titleId, array $item) use (&$fetched): bool {
            $fetched[] = [$titleId, $item['remote_id']];

            return true;
        });

        $this->pipeline()->syncScopedForPaths($adapter, MediaServerService::from('plex'), new stdClass(), [], false, true, null, MusicSectionMode::Exclude, feedTitles: [
            'plex_main' => new MediaServerFeedTitles(['/media/Scrubs2'], ['/media/Scrubs2' => ['movie-a', 'movie-b']]),
        ]);

        self::assertSame([[2, 'movie-a'], [2, 'movie-b']], $fetched, 'both items of the folder are fetched');
        self::assertSame([], $adapter->locatedTitleIds, 'with no search by name');
        self::assertSame([], $adapter->walked);
    }

    /**
     * A title with no kind, which a library path with no media type and no media manager gives,
     * takes its kind from the one server library that holds its folder, so a movie whose file was
     * replaced is fetched by the feed's id rather than walked.
     */
    public function testAGoneTitleWithNoKindIsFetchedByTheFeedsIdFromTheOneLibraryThatHoldsIt(): void
    {
        $this->seedKnownTitle();
        $this->db()->exec("UPDATE media_titles SET title = 'Film', kind = NULL WHERE id = 2");
        $fetched = [];
        $adapter = new FakeMediaServerSyncAdapter([
            $this->library('1', MediaKind::Movie, '/media/Film'),
            $this->library('2', MediaKind::Series, '/media/Shows'),
        ], fetchItem: static function (MediaServerSyncRun $run, int $titleId, array $item) use (&$fetched): bool {
            $fetched[] = $item;
            if ($item['remote_id'] === '100') {
                $run->stats->recordGoneTitle($titleId, $item['remote_id']);
            }
            return true;
        });

        $this->pipeline()->syncScopedForPaths($adapter, MediaServerService::from('plex'), new stdClass(), [], false, true, null, MusicSectionMode::Exclude, feedTitles: [
            'plex_main' => new MediaServerFeedTitles(['/media/Film'], ['/media/Film' => ['101']]),
        ]);

        self::assertSame([], $adapter->locatedTitleIds, 'no name search');
        self::assertSame(['remote_id' => '101', 'library_type' => 'movie', 'remote_library_id' => '1'], $fetched[1] ?? null, 'the id is fetched in the movie library that holds the folder');
        self::assertSame([], $adapter->walked, 'and no library is walked');
    }

    /** A new series with no kind, whose first episode the feed named, is fetched by the series id the feed gave. */
    public function testANeverSyncedTitleWithNoKindIsFetchedByTheFeedsId(): void
    {
        $this->seedLocateSeries(2);
        $this->db()->exec('UPDATE media_titles SET kind = NULL WHERE id = 2');
        $fetched = [];
        $adapter = new FakeMediaServerSyncAdapter([
            $this->library('7', MediaKind::Movie, '/media/Films'),
            $this->library('2', MediaKind::Series, '/media/Scrubs2'),
        ], fetchItem: static function (MediaServerSyncRun $run, int $titleId, array $item) use (&$fetched): bool {
            $fetched[] = [$titleId, $item];

            return true;
        });

        $this->pipeline()->syncScopedForPaths($adapter, MediaServerService::from('plex'), new stdClass(), [], false, true, null, MusicSectionMode::Exclude, feedTitles: [
            'plex_main' => new MediaServerFeedTitles(['/media/Scrubs2'], ['/media/Scrubs2' => ['series-9']]),
        ]);

        self::assertSame([[2, ['remote_id' => 'series-9', 'library_type' => 'series', 'remote_library_id' => '2']]], $fetched);
        self::assertSame([], $adapter->walked);
    }

    /**
     * A title with no kind is walked when its kind cannot be told from one library: two
     * libraries hold its folder, the one that holds it holds no kind a read by id fetches, or
     * none holds it.
     *
     * @param list<array{0: string, 1: ?MediaKind, 2: string}> $libraries
     * @param list<string> $walked the libraries the walk opens, which a music library or one of no kind never is in this pass
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('noSingleLibraryOfAFetchableKind')]
    public function testATitleWithNoKindIsWalkedWhenNoSingleLibraryTellsItsKind(array $libraries, array $walked): void
    {
        $this->seedLocateSeries(2);
        $this->db()->exec('UPDATE media_titles SET kind = NULL WHERE id = 2');
        $adapter = new FakeMediaServerSyncAdapter(array_map(fn(array $library): MediaServerLibrary => $this->library(...$library), $libraries));

        $this->pipeline()->syncScopedForPaths($adapter, MediaServerService::from('plex'), new stdClass(), [], false, true, null, MusicSectionMode::Exclude, feedTitles: [
            'plex_main' => new MediaServerFeedTitles(['/media/Scrubs2'], ['/media/Scrubs2' => ['series-9']]),
        ]);

        self::assertSame([], $adapter->targetedRemoteIds, 'the feed id is not fetched');
        self::assertSame([], $adapter->locatedTitleIds, 'a title with no kind is never searched by name');
        self::assertSame($walked, $adapter->walked);
    }

    /** @return iterable<string, array{0: list<array{0: string, 1: ?MediaKind, 2: string}>, 1: list<string>}> */
    public static function noSingleLibraryOfAFetchableKind(): iterable
    {
        yield 'a movie and a series library hold the folder' => [[['1', MediaKind::Movie, '/media'], ['2', MediaKind::Series, '/media/Scrubs2']], ['1', '2']];
        yield 'two series libraries hold the folder' => [[['2', MediaKind::Series, '/media/Scrubs2'], ['3', MediaKind::Series, '/media']], ['2', '3']];
        yield 'the one library holds music' => [[['2', MediaKind::Music, '/media/Scrubs2']], []];
        yield 'the one library holds no kind' => [[['2', null, '/media/Scrubs2']], []];
        yield 'no library holds the folder' => [[['2', MediaKind::Series, '/media/Other']], []];
    }

    /**
     * Two libraries of the title's kind over its folder leave the feed's id without a library,
     * and an id the server no longer holds proves nothing, so both titles are searched by name
     * as before.
     */
    public function testAFeedIdWithNoSingleLibraryOrThatIsGoneFallsBackToTheSearch(): void
    {
        $this->seedLocateSeries(2);
        $this->seedLocateSeries(3);
        $adapter = new FakeMediaServerSyncAdapter([
            $this->library('2', MediaKind::Series, '/media/Scrubs2'),
            $this->library('4', MediaKind::Series, '/media/Scrubs2'),
            $this->library('3', MediaKind::Series, '/media/Scrubs3'),
        ], fetchItem: static function (MediaServerSyncRun $run, int $titleId, array $item): bool {
            if ($item['remote_id'] === 'gone-3') {
                $run->stats->recordGoneTitle($titleId, $item['remote_id']);
            }
            return true;
        });

        $this->pipeline()->syncScopedForPaths($adapter, MediaServerService::from('plex'), new stdClass(), [], false, true, null, MusicSectionMode::Exclude, feedTitles: [
            'plex_main' => new MediaServerFeedTitles(['/media/Scrubs2', '/media/Scrubs3'], ['/media/Scrubs2' => ['two-libraries'], '/media/Scrubs3' => ['gone-3']]),
        ]);

        self::assertSame(['gone-3'], $adapter->targetedRemoteIds, 'the id with one library is tried');
        self::assertSame([2, 3], $adapter->locatedTitleIds, 'both are searched by name');
    }

    /**
     * A library that holds a title the change feed named is walked even when its stamp is
     * unchanged, because Jellyfin and Emby stamp a library with its newest item, which an edit
     * leaves as it was. A library that holds none keeps its stamp's answer.
     */
    public function testALibraryHoldingAFeedTitleIsWalkedWhateverItsStamp(): void
    {
        foreach (['1', '2'] as $id) {
            self::assertTrue($this->libraries()->upsertLibraryState(1, MediaServerService::from('plex'), $this->state($id), '2099-01-01 00:00:00')->isSuccess());
        }
        $adapter = new FakeMediaServerSyncAdapter([
            $this->library('1', MediaKind::Movie, '/media/Movies'),
            $this->library('2', MediaKind::Movie, '/media/Other'),
        ]);

        $stats = $this->pipeline()->syncConnection($adapter, $this->plex(), new stdClass(), null, false, true, null, MusicSectionMode::Include, feedTitlePaths: ['/media/Movies/Heat (1995)']);

        self::assertSame(['1'], $adapter->walked);
        self::assertSame(1, $stats->getSectionsFresh());
    }

    /**
     * A library the server reports unchanged is walked when Tabularr tracked a file under it since
     * its last walk, because the server may have held the file long before. When the scan read
     * the server's change feed up to the present, a new file whose title the feed did not name is
     * one the server has not scanned yet, so the library is not walked for it, on Plex as on
     * Jellyfin and Emby.
     */
    public function testAnUnchangedLibraryIsNotWalkedForANewFileTheFeedDidNotName(): void
    {
        self::assertTrue($this->libraries()->upsertLibraryState(1, MediaServerService::from('plex'), $this->state('1'), self::OLD)->isSuccess());
        $this->seedTitleChain(5, '/media/Movies/Late (2026)', '/media/Movies/Late (2026)/Late.mkv');
        $adapter = new FakeMediaServerSyncAdapter([$this->library('1', MediaKind::Movie, '/media/Movies')]);

        $stats = $this->pipeline()->syncConnection($adapter, $this->plex(), new stdClass(), null, false, true, null, MusicSectionMode::Include, cover: new MediaServerWalkCover(['/media/Movies/Other (2020)']));

        self::assertSame([], $adapter->walked);
        self::assertSame(1, $stats->getSectionsFresh());
    }

    /**
     * Without a cover, and for each file the feed cannot speak for, the unchanged library is still
     * walked: a file under a title the feed named, under a title the pass walks without having
     * asked the server about it, and in a library the scan fills for the first time.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('coversThatStillWalk')]
    public function testAnUnchangedLibraryIsStillWalkedForANewFileTheFeedCannotSpeakFor(?MediaServerWalkCover $cover): void
    {
        self::assertTrue($this->libraries()->upsertLibraryState(1, MediaServerService::from('plex'), $this->state('1'), self::OLD)->isSuccess());
        $this->seedTitleChain(5, '/media/Movies/Late (2026)', '/media/Movies/Late (2026)/Late.mkv');
        $adapter = new FakeMediaServerSyncAdapter([$this->library('1', MediaKind::Movie, '/media/Movies')]);

        $this->pipeline()->syncConnection($adapter, $this->plex(), new stdClass(), null, false, true, null, MusicSectionMode::Include, cover: $cover);

        self::assertSame(['1'], $adapter->walked);
    }

    /** @return iterable<string, array{MediaServerWalkCover|null}> */
    public static function coversThatStillWalk(): iterable
    {
        yield 'no cover' => [null];
        yield 'a title the pass did not ask about' => [new MediaServerWalkCover([], ['/media/Movies/Late (2026)'])];
        yield 'a library the scan fills for the first time' => [new MediaServerWalkCover([], [], ['/media/Movies'])];
    }

    /**
     * A pass hands its walk the titles it could not ask the server about by an id or by a search
     * for their name, because the feed cannot speak for a title the server may have held long
     * before, and leaves out the title it searched for.
     */
    public function testTheWalkCoverNamesTheTitlesThePassCouldNotAskAbout(): void
    {
        $this->seedLocateSeries(2);
        $this->seedLocateSeries(3);
        self::assertTrue($this->db()->exec('UPDATE media_titles SET kind = NULL WHERE id = 2'));
        $adapter = new FakeMediaServerSyncAdapter([
            $this->library('2', MediaKind::Series, '/media/Scrubs2'),
            $this->library('3', MediaKind::Series, '/media/Scrubs3'),
        ]);

        $this->pipeline()->syncScopedForPaths($adapter, MediaServerService::from('plex'), new stdClass(), ['/media'], false, false, null, MusicSectionMode::Exclude, walkCovers: ['plex_main' => new MediaServerWalkCover()]);

        self::assertSame(['2'], $adapter->walked);
        $cover = $adapter->walkCovers[0];
        self::assertNotNull($cover);
        self::assertTrue($cover->counts('/media/Scrubs2/S01E01.mkv'), 'The title with no kind was never asked about.');
        self::assertFalse($cover->counts('/media/Scrubs3/S01E01.mkv'), 'The title the pass searched for was asked about.');
    }

    /**
     * When the dispatch walks a library rather than read its titles by id, a pass whose walk
     * carries a cover still searches for a title with no stored id by its name, because the
     * cover leaves out a new file whose title the feed did not name only when the server was
     * asked about that title. The walk keeps its own scope, and the searched title does not
     * count toward its checks. A pass with no cover walks as it did, with no search.
     */
    public function testADispatchWalkWithACoverStillSearchesForTheNewTitles(): void
    {
        $this->db()->exec('BEGIN');
        $this->seedShowsKnownToTheMainConnection(SettingsRegistry::MEDIASERVER_MAX_TARGETED_ITEMS + 1);
        // The known shows could be searched for by name, and the walk reads them, so only the
        // new title is searched for.
        $this->db()->exec("UPDATE media_titles SET kind = 'series', title = 'Show ' || id WHERE id >= 100");
        $this->db()->exec('COMMIT');
        $this->seedLocateSeries(2);
        $adapter = new FakeMediaServerSyncAdapter([$this->library('1', MediaKind::Series, '/media')]);
        $bare = new FakeMediaServerSyncAdapter([$this->library('1', MediaKind::Series, '/media')]);

        $this->pipeline()->syncScopedForPaths($bare, MediaServerService::from('plex'), new stdClass(), ['/media'], false, false, null, MusicSectionMode::Exclude);
        $this->pipeline()->syncScopedForPaths($adapter, MediaServerService::from('plex'), new stdClass(), ['/media'], false, false, null, MusicSectionMode::Exclude, walkCovers: ['plex_main' => new MediaServerWalkCover()]);

        self::assertSame([], $bare->targetedRemoteIds, 'The dispatch walks the library rather than read the titles by id.');
        self::assertSame([], $bare->locatedTitleIds, 'With no cover, the walk is left to find the new title.');
        self::assertSame(['1'], $adapter->walked);
        self::assertSame([2], $adapter->locatedTitleIds, 'With a cover, the new title is searched for by its name.');
        $cover = $adapter->walkCovers[0];
        self::assertNotNull($cover);
        self::assertFalse($cover->counts('/media/Scrubs2/S01E01.mkv'), 'The searched title was asked about.');
    }

    /** A pass for a connection with no cover hands its walk none, so the walk's checks stay whole. */
    public function testAPassWithNoCoverHandsTheWalkNone(): void
    {
        $this->seedLocateSeries(2);
        self::assertTrue($this->db()->exec('UPDATE media_titles SET kind = NULL WHERE id = 2'));
        $adapter = new FakeMediaServerSyncAdapter([$this->library('2', MediaKind::Series, '/media/Scrubs2')]);

        $this->pipeline()->syncScopedForPaths($adapter, MediaServerService::from('plex'), new stdClass(), ['/media'], false, false, null, MusicSectionMode::Exclude);

        self::assertSame([null], $adapter->walkCovers);
    }

    /** A feed title joins only its own connection's scope. */
    public function testFeedTitlesOfOneConnectionNeverWidenAnother(): void
    {
        $pending = $this->seedShowsKnownToTheMainConnection(2);
        $this->db()->exec("INSERT INTO connections (id, config_key, name, type) VALUES (2, 'plex_music', 'Plex Music', 'plex')");
        $music = new Connection('plex_music', 'Plex Music', 'plex', true, 'fake.invalid', 1, false, '', 'fake', '');
        $adapter = new FakeMediaServerSyncAdapter([]);

        $out = $this->pipeline(connections: [$this->plex(), $music])->syncScopedForPaths($adapter, MediaServerService::from('plex'), new stdClass(), [], false, true, null, MusicSectionMode::Include, feedTitles: ['plex_main' => new MediaServerFeedTitles($pending)]);

        self::assertSame(['plex_main'], array_keys($out));
        self::assertSame(['1000', '1010'], $adapter->targetedRemoteIds);
    }

    /**
     * A title that lacks a kind or a path falls out of the search alone and keeps the walk for
     * itself, and the complete title beside it is still searched for.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('missingLocateIdentity')]
    public function testAnIncompleteTitleKeepsTheWalkForItselfAndTheOthersAreSearchedFor(string $column): void
    {
        $this->seedLocateSeries(2);
        $this->seedLocateSeries(3);
        $value = $column === 'title_path' ? "''" : 'NULL';
        self::assertTrue($this->db()->exec("UPDATE media_titles SET {$column} = {$value} WHERE id = 2"));
        $adapter = new FakeMediaServerSyncAdapter([
            $this->library('2', MediaKind::Series, $column === 'title_path' ? '/media' : '/media/Scrubs2'),
            $this->library('3', MediaKind::Series, '/media/Scrubs3'),
        ]);

        $this->pipeline()->syncScopedForPaths($adapter, MediaServerService::from('plex'), new stdClass(), ['/media'], false, false, null, MusicSectionMode::Exclude);

        self::assertSame([3], $adapter->locatedTitleIds);
        self::assertContains('2', $adapter->walked);
        if ($column !== 'title_path') {
            self::assertSame(['2'], $adapter->walked, 'The complete title was searched for, so its library is not walked.');
        }
    }

    /**
     * A title with no stored name is searched for under its folder's name, read without the
     * folder's year and id, and no library is walked for it. A title with a name is searched for
     * under that name, never under its folder's.
     */
    public function testATitleWithNoNameIsSearchedForUnderItsFolderName(): void
    {
        $this->seedTitleChain(2, '/media/Movies/1 1 (2018) {tmdb-413576}', '/media/Movies/1 1 (2018) {tmdb-413576}/1 1.mkv');
        $this->db()->exec("UPDATE media_titles SET title = NULL, kind = 'movie' WHERE id = 2");
        $this->seedTitleChain(3, '/media/Movies/Intouchables (2011) {tmdb-77338}', '/media/Movies/Intouchables (2011) {tmdb-77338}/Intouchables.mkv');
        $this->db()->exec("UPDATE media_titles SET title = 'The Intouchables', kind = 'movie' WHERE id = 3");
        $adapter = new FakeMediaServerSyncAdapter([$this->library('2', MediaKind::Movie, '/media/Movies')]);

        $this->pipeline()->syncScopedForPaths($adapter, MediaServerService::from('plex'), new stdClass(), ['/media/Movies'], false, false, null, MusicSectionMode::Exclude);

        self::assertSame([2 => '1 1', 3 => 'The Intouchables'], $adapter->locatedTitleNames);
        self::assertSame([], $adapter->walked);
    }

    /**
     * A title is handed to the search with the TMDB id Tabularr stores for it, or with the one its
     * folder names when it stores none, so Emby can place it by that id before its name.
     */
    public function testATitleIsSearchedForWithItsTmdbId(): void
    {
        $this->seedTitleChain(2, '/media/Movies/1 1 (2018) {tmdb-413576}', '/media/Movies/1 1 (2018) {tmdb-413576}/1 1.mkv');
        $this->db()->exec("UPDATE media_titles SET title = '1 1', kind = 'movie' WHERE id = 2");
        $this->seedTitleChain(3, '/media/Movies/Intouchables (2011) {tmdb-77338}', '/media/Movies/Intouchables (2011) {tmdb-77338}/Intouchables.mkv');
        $this->db()->exec("UPDATE media_titles SET title = 'The Intouchables', kind = 'movie', tmdb_id = 77339 WHERE id = 3");
        $this->seedTitleChain(4, '/media/Movies/Plain (2011)', '/media/Movies/Plain (2011)/Plain.mkv');
        $this->db()->exec("UPDATE media_titles SET title = 'Plain', kind = 'movie' WHERE id = 4");
        $adapter = new FakeMediaServerSyncAdapter([$this->library('2', MediaKind::Movie, '/media/Movies')]);

        $this->pipeline()->syncScopedForPaths($adapter, MediaServerService::from('emby'), new stdClass(), ['/media/Movies'], false, false, null, MusicSectionMode::Exclude);

        self::assertSame([2 => 413576, 3 => 77339, 4 => null], $adapter->locatedTmdbIds);
    }

    /** A music title with no path can be reached only by the walk of the full scope. */
    public function testARemainingTitleWithNoPathKeepsTheFullWalkScope(): void
    {
        $this->seedLocateSeries(2);
        $this->seedTitleChain(3, '', '/media/Music/Album/01.flac');
        $this->db()->exec("UPDATE media_titles SET title = 'Album', kind = 'album' WHERE id = 3");
        $adapter = new FakeMediaServerSyncAdapter([
            $this->library('2', MediaKind::Series, '/media/Scrubs2'),
            $this->library('3', MediaKind::Music, '/media/Music'),
        ]);

        $this->pipeline()->syncScopedForPaths($adapter, MediaServerService::from('plex'), new stdClass(), ['/media'], false, false, null, MusicSectionMode::Include);

        self::assertSame([2], $adapter->locatedTitleIds);
        self::assertContains('3', $adapter->walked);
    }

    /** @return iterable<string, array{string}> */
    public static function missingLocateIdentity(): iterable
    {
        foreach (['kind', 'title_path'] as $column) {
            yield $column => [$column];
        }
    }

    private function seedLocateSeries(int $id): void
    {
        $this->seedTitleChain($id, '/media/Scrubs' . $id, '/media/Scrubs' . $id . '/S01E01.mkv');
        $this->db()->exec("UPDATE media_titles SET title = 'Scrubs', kind = 'series' WHERE id = {$id}");
    }

    public function testAFailedLocateDoesNotWalkOrRecordAMissOrClaimTheFolderIsAbsent(): void
    {
        $this->seedLocateSeries(2);
        $adapter = new FakeMediaServerSyncAdapter([$this->library('2', MediaKind::Series)], unmatchedFiles: 12);
        $adapter->locateFails = true;
        $logger = new \Tests\Support\Logging\SpyLogger();
        $misses = $this->createMock(MediaServerUnmatchedSyncRepository::class);
        $misses->expects(self::never())->method('recordMiss');
        $pending = $this->createMock(MediaServerOwedReadRepository::class);
        $pending->expects(self::never())->method('forgetConnection');

        $stats = $this->pipeline(misses: $misses, owedReads: $pending, logger: $logger)->syncScopedForPaths($adapter, MediaServerService::from('plex'), new stdClass(), ['/media/Scrubs2'], false, true, null, MusicSectionMode::Exclude)['plex_main'];

        self::assertSame(1, $stats->getPagesFailed());
        self::assertSame([], $adapter->walked);
        self::assertSame([], $adapter->targetedRemoteIds);
        self::assertSame([], array_values(array_filter($logger->entries, static fn(array $entry): bool => is_string($entry['message']) && str_contains($entry['message'], 'not listed at their folder yet'))));
    }

    public function testGoneAndUnresolvedTitlesShareOneLocateBatch(): void
    {
        $this->seedKnownTitle();
        $this->db()->exec("UPDATE media_titles SET title = 'Film', kind = 'movie' WHERE id = 2");
        $this->seedLocateSeries(3);
        $adapter = new FakeMediaServerSyncAdapter([], fetchItem: static function (MediaServerSyncRun $run, int $id, array $item): bool {
            $run->stats->recordGoneTitle($id, $item['remote_id']);
            return true;
        });

        $this->pipeline()->syncScopedForPaths($adapter, MediaServerService::from('plex'), new stdClass(), ['/media'], false, false, null, MusicSectionMode::Exclude);

        self::assertSame([3, 2], $adapter->locatedTitleIds);
        self::assertSame(1, count(array_filter($adapter->calls, static fn(string $call): bool => $call === 'locateTitles')));
        self::assertSame([], $adapter->walked);
    }

    /** A title whose stored item is gone is searched for with the others, in as many batches as they need. */
    public function testGoneTitlesAreSearchedForInTheSameBatches(): void
    {
        $this->seedKnownTitle();
        $this->db()->exec("UPDATE media_titles SET title = 'Film', kind = 'movie' WHERE id = 2");
        for ($id = 3; $id < SettingsRegistry::MEDIASERVER_MAX_LOCATED_TITLES + 3; $id++) {
            $this->seedLocateSeries($id);
        }
        $adapter = new FakeMediaServerSyncAdapter([$this->library('2', MediaKind::Series)], fetchItem: static function (MediaServerSyncRun $run, int $id, array $item): bool {
            $run->stats->recordGoneTitle($id, $item['remote_id']);
            return true;
        });

        $this->pipeline()->syncScopedForPaths($adapter, MediaServerService::from('plex'), new stdClass(), ['/media'], false, false, null, MusicSectionMode::Exclude);

        self::assertCount(SettingsRegistry::MEDIASERVER_MAX_LOCATED_TITLES + 1, $adapter->locatedTitleIds);
        self::assertContains(2, $adapter->locatedTitleIds);
        self::assertSame([], $adapter->walked);
    }

    public function testTheLocateCapItselfStillLocates(): void
    {
        for ($id = 2; $id < SettingsRegistry::MEDIASERVER_MAX_LOCATED_TITLES + 2; $id++) {
            $this->seedLocateSeries($id);
        }
        $adapter = new FakeMediaServerSyncAdapter([$this->library('2', MediaKind::Series)]);

        $this->pipeline()->syncScopedForPaths($adapter, MediaServerService::from('plex'), new stdClass(), ['/media'], false, false, null, MusicSectionMode::Exclude);

        self::assertCount(SettingsRegistry::MEDIASERVER_MAX_LOCATED_TITLES, $adapter->locatedTitleIds);
        self::assertSame([], $adapter->walked);
    }

    public function testLocatingAVideoLeavesTheMusicWalkInScope(): void
    {
        $this->seedLocateSeries(2);
        $this->seedTitleChain(3, '/media/Music/Album', '/media/Music/Album/track.flac');
        $this->db()->exec("UPDATE media_titles SET title = 'Album', kind = 'album' WHERE id = 3");
        $adapter = new FakeMediaServerSyncAdapter([
            $this->library('2', MediaKind::Series, '/media/Scrubs2'),
            $this->library('3', MediaKind::Music, '/media/Music'),
        ]);

        $this->pipeline()->syncScopedForPaths($adapter, MediaServerService::from('plex'), new stdClass(), ['/media'], false, false, null, MusicSectionMode::Include);

        self::assertSame([2], $adapter->locatedTitleIds);
        self::assertSame(['3'], $adapter->walked);
    }

    protected function setUp(): void
    {
        $this->setUpSatelliteDatabase();
        $old = self::OLD;
        $db = $this->db();
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'plex_main', 'Plex', 'plex')");
        $db->exec("INSERT INTO media_titles (id, title, title_path, created_at, updated_at) VALUES (1, 'Movie', '/media/Movie', '{$old}', '{$old}')");
        // A row no run has restamped, in library 1, which a sweep of library 1 deletes.
        $db->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES (1, 1, 'plex', '1', '99', 'movie', '{$old}', '{$old}')");
    }

    /**
     * A server that answers as another one than the stored rows came from pauses the walk before
     * any library is listed. Nothing is walked or swept, no watermark is stored, and the run says why.
     */
    public function testAServerThatAnswersAsAnotherOnePausesTheWalk(): void
    {
        $adapter = new FakeMediaServerSyncAdapter([$this->library('1', MediaKind::Movie)]);
        $adapter->onConfirm = $this->answerAsAnotherServer(...);

        $stats = $this->pipeline(realPause: true)->syncConnection($adapter, $this->plex(), new stdClass(), null, true, false, null, MusicSectionMode::Include);

        self::assertSame(1, $adapter->confirms);
        self::assertSame([], $adapter->calls);
        self::assertSame(0, $stats->getSwept());
        self::assertStringContainsString('answers as another server', $stats->pausedBecause());
        self::assertGreaterThan(0, $stats->getPagesFailed());
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM mediaserver_titles'));
        self::assertSame(0, $this->rowCount('SELECT COUNT(*) FROM mediaserver_libraries'));
    }

    /**
     * A scoped pass of a paused connection fetches no stored item by id, locates nothing, walks
     * nothing, and refreshes no library name, because the stored ids name the earlier server's items.
     */
    public function testAPausedConnectionTakesNoScopedPass(): void
    {
        $this->seedLocateSeries(2);
        $this->db()->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES (2, 1, 'plex', '2', '77', 'series', '2000-01-01 00:00:00', '2000-01-01 00:00:00')");
        $this->answerAsAnotherServer();
        $adapter = new FakeMediaServerSyncAdapter([$this->library('2', MediaKind::Series)]);
        $adapter->located = [2 => [['remote_id' => 'new-series', 'library_type' => 'series', 'remote_library_id' => '2']]];

        foreach ([true, false] as $sweep) {
            $stats = $this->pipeline(realPause: true)->syncScopedForPaths($adapter, MediaServerService::from('plex'), new stdClass(), ['/media'], $sweep, false, null, MusicSectionMode::Include)['plex_main'];
            self::assertNotSame('', $stats->pausedBecause());
        }

        self::assertSame([], $adapter->calls);
        self::assertSame([], $adapter->targetedRemoteIds);
        self::assertSame([], $adapter->locatedTitleIds);
        self::assertSame(2, $this->rowCount('SELECT COUNT(*) FROM mediaserver_titles'));
    }

    /** A paused connection gives no library marks, so an owed read waits rather than reading. */
    public function testAPausedConnectionGivesNoLibraryMarks(): void
    {
        $this->answerAsAnotherServer();
        $adapter = new FakeMediaServerSyncAdapter([$this->library('1', MediaKind::Movie, '/media/Movie')]);

        self::assertNull($this->pipeline(realPause: true)->libraryMarks($adapter, $this->plex(), ['/media/Movie']));
        self::assertSame([], $adapter->calls);
    }

    /** A connection whose earlier server's data was kept or cleared walks again. */
    public function testAConnectionWithNoChangedServerWalks(): void
    {
        $this->db()->exec("UPDATE connections SET properties_json = '{\"plex.machine_identifier\":\"new\"}' WHERE id = 1");
        $adapter = new FakeMediaServerSyncAdapter([$this->library('1', MediaKind::Movie)]);

        $stats = $this->pipeline(realPause: true)->syncConnection($adapter, $this->plex(), new stdClass(), null, true, false, null, MusicSectionMode::Include);

        self::assertSame('', $stats->pausedBecause());
        self::assertSame(['1'], $adapter->walked);
    }

    private function answerAsAnotherServer(): void
    {
        $this->db()->exec("UPDATE connections SET properties_json = '{\"plex.machine_identifier\":\"new\",\"mediaserver.changed_from\":\"old\"}' WHERE id = 1");
    }

    public function testACompleteWalkJoinsTheSweepAndStoresItsWatermark(): void
    {
        $adapter = new FakeMediaServerSyncAdapter([$this->library('1', MediaKind::Movie)]);

        $stats = $this->sync($adapter);

        self::assertSame(['1'], $adapter->walked);
        self::assertSame(1, $stats->getSwept());
        self::assertSame(0, $this->rowCount('SELECT COUNT(*) FROM mediaserver_titles'));
        self::assertSame(1, $this->rowCount("SELECT COUNT(*) FROM mediaserver_libraries WHERE remote_library_id = '1' AND remote_updated_at = 500"));
        self::assertSame(['openWalk', 'listLibraries', 'finishWalks'], $adapter->calls);
    }

    /**
     * A narrowed walk stamped only what it fetched, so sweeping its library would delete
     * every row it legitimately skipped. It never joins the sweep, and it stores no
     * watermark, because it did not see the library in full. The next library is still
     * walked.
     */
    public function testANarrowedWalkNeverJoinsTheSweepAndStoresNoWatermark(): void
    {
        $adapter = new FakeMediaServerSyncAdapter([
            $this->library('1', MediaKind::Movie),
            $this->library('2', MediaKind::Movie),
        ], narrowedIds: ['1']);

        $stats = $this->sync($adapter);

        self::assertSame(['1', '2'], $adapter->walked);
        self::assertSame(0, $stats->getSwept());
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM mediaserver_titles'));
        self::assertSame(0, $this->rowCount("SELECT COUNT(*) FROM mediaserver_libraries WHERE remote_library_id = '1'"));
        self::assertSame(1, $this->rowCount("SELECT COUNT(*) FROM mediaserver_libraries WHERE remote_library_id = '2'"));
    }

    /** A failed page vetoes the sweep and leaves the watermark unstored. */
    public function testAFailedPageVetoesTheSweepAndTheWatermark(): void
    {
        $adapter = new FakeMediaServerSyncAdapter([$this->library('1', MediaKind::Movie)], failAPage: true);

        $stats = $this->sync($adapter);

        self::assertSame(1, $stats->getPagesFailed());
        self::assertSame(0, $stats->getSwept());
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM mediaserver_titles'));
        self::assertSame(0, $this->rowCount('SELECT COUNT(*) FROM mediaserver_libraries'));
    }

    /**
     * A page a walk failed belongs to the library it walked, so the stats name that library's
     * folder and a scan keeps open that library alone. A failed list of libraries belongs to no
     * library, so it names none, which keeps every library of the connection open.
     */
    public function testAFailedPageIsPlacedInTheLibraryItsWalkRead(): void
    {
        $failed = $this->sync(new FakeMediaServerSyncAdapter([$this->library('1', MediaKind::Music, '/media/Music')], failAPage: true));
        self::assertSame(['/media/Music'], $failed->failedFolders());

        self::assertSame([], $this->sync(new FakeMediaServerSyncAdapter([$this->library('1', MediaKind::Music, '/media/Music')]))->failedFolders());
        self::assertNull($this->sync(new FakeMediaServerSyncAdapter([], failListing: true))->failedFolders());
        $rooted = new MediaServerLibrary('1', 'Library 1', 'Plex/Library 1', MediaKind::Music, 'artist', ['/', '/media/Music'], [], $this->state('1'));
        self::assertNull($this->sync(new FakeMediaServerSyncAdapter([$rooted], failAPage: true))->failedFolders(), 'a library with a location at the root of the filesystem could hold any library');
    }

    /** A refused satellite write preserves stale rows and leaves the library watermark unstored. */
    #[\PHPUnit\Framework\Attributes\DataProvider('satelliteTransactionModes')]
    public function testARefusedSatelliteWriteVetoesTheSweepAndTheWatermark(bool $batch): void
    {
        self::assertTrue($this->db()->exec("CREATE TRIGGER refuse_title BEFORE INSERT ON mediaserver_titles BEGIN SELECT RAISE(FAIL, 'write refused'); END"));
        $logger = self::createStub(LoggerInterface::class);
        $database = $this->mainDatabase();
        $factory = new SqliteRunnerFactory();
        $writer = new \App\MediaServer\Sync\MediaServerSatelliteWriter(
            $this->titles(),
            $this->volumes(),
            $this->entries(),
            $this->files(),
            $this->targets(),
            new \App\MediaServer\Repositories\MediaServerAnotherWorkRepository($database, $factory, $logger, new \App\Library\Identity\PeopleRepository($database, $factory, $logger), self::createStub(\App\MetadataProvider\MetadataProviderIdChanges::class), new \App\Library\Merge\MediaTitleOwedMergeRepository($database, $logger, $factory, new \App\Library\Owed\OwedWorkLedger($database, $logger, $factory))),
            new \App\Library\Files\MediaWriteTransaction($database, $logger, $factory),
            new ResultHandler($logger),
            $logger,
            new \Tests\Support\MediaServer\NoKeptOrderReads(),
            new \Tests\Support\MediaServer\NoLeftFolders(),
        );
        $adapter = self::createStub(\App\MediaServer\Sync\MediaServerSyncAdapter::class);
        $adapter->method('openWalk')->willReturn(new stdClass());
        $adapter->method('listLibraries')->willReturn(Result::successWithArray([$this->library('1', MediaKind::Movie)]));
        $adapter->method('reportedState')->willReturn($this->state('1'));
        $adapter->method('walkLibrary')->willReturnCallback(
            static function (object $session, MediaServerSyncRun $run) use ($writer, $batch): \App\MediaServer\Sync\MediaServerLibraryWalk {
                $writer->eachPage(
                    $run->stats,
                    2,
                    static fn(int $start): Result => Result::successWithArray(['items' => [['Id' => '99']], 'total' => 1]),
                    static function (array $item) use ($writer, $run): void {
                        $writer->writeTitle($run, 1, ['remote_id' => '99', 'remote_library_id' => '1', 'library_type' => 'movie']);
                    },
                    $batch,
                    static fn(array $item): ?string => is_string($item['Id'] ?? null) ? $item['Id'] : null,
                );
                return \App\MediaServer\Sync\MediaServerLibraryWalk::complete(new MediaServerLibraryState('1', null, 'Library 1', 'movie', 500, 500, 500));
            },
        );
        $stats = $this->pipeline()->syncAll($adapter, MediaServerService::from('plex'), new stdClass())['plex_main'];
        self::assertSame(1, $stats->getPagesFailed());
        self::assertSame(0, $stats->getSwept());
        self::assertSame(self::OLD, $this->scalar('SELECT updated_at FROM mediaserver_titles'));
        self::assertSame(0, $this->rowCount('SELECT COUNT(*) FROM mediaserver_libraries'));
    }

    /**
     * A server the connection monitor holds unavailable is asked nothing, and its run counts as
     * left out with the outage, so nothing is swept and the task can say since when and why.
     */
    public function testAServerHeldUnavailableIsAskedNothing(): void
    {
        $adapter = new FakeMediaServerSyncAdapter([$this->library('1', MediaKind::Movie)]);
        $outage = new ConnectionOutage('2026-12-09 08:00:00', 'Nothing is accepting connections at plex.local:32400.');
        $reach = ConnectionReaches::with(self::createStub(ConnectionHealthLedger::class), self::createStub(Config::class), ['plex_main' => $outage]);

        $stats = $this->pipeline(reach: $reach)->syncAll($adapter, MediaServerService::from('plex'), new stdClass())['plex_main'];

        self::assertSame([], $adapter->calls);
        self::assertSame($outage, $stats->outage());
        self::assertSame(1, $stats->getPagesFailed());
        self::assertSame(0, $stats->getSwept());
    }

    /**
     * A server the pass left out inside a run, such as a scan's, is named in the run's watch with
     * since when and why, so the scan's closing line names it.
     */
    public function testAServerHeldInAScanIsNamedInTheScansWatch(): void
    {
        $adapter = new FakeMediaServerSyncAdapter([$this->library('1', MediaKind::Movie)]);
        $outage = new ConnectionOutage('2026-12-09 08:00:00', 'Nothing is accepting connections at plex.local:32400.');
        $reach = ConnectionReaches::with(self::createStub(ConnectionHealthLedger::class), self::createStub(Config::class), ['plex_main' => $outage]);
        $watch = new \App\Connections\Registry\ConnectionRunWatch($reach, self::createStub(ConnectionRegistry::class));
        $watch->begin();

        $this->pipeline(reach: $reach, runWatch: $watch)->syncAll($adapter, MediaServerService::from('plex'), new stdClass());

        self::assertSame(
            UnbrokenTimes::in('Plex was left out, so nothing was read from it, because it has been unavailable since 2026-12-09 08:00:00. Nothing is accepting connections at plex.local:32400.'),
            $watch->sentences('nothing was read from it', 'nothing was read from them'),
        );
    }

    /**
     * One server library spans a path that names the connection and one that names none.
     * The walk writes only the named path's file, and its sweep removes the row an earlier
     * run left under the other path, so unchecking a server clears it on the next full walk.
     */
    public function testAWalkOverALibrarySpanningANamedAndAnUnnamedPathWritesOnlyTheNamedFiles(): void
    {
        $old = self::OLD;
        $this->seedTitleChain(10, '/media/Named/Show', '/media/Named/Show/s01e01.mkv');
        $this->seedTitleChain(11, '/media/Unnamed/Show', '/media/Unnamed/Show/s01e01.mkv');
        $namedFile = (int) $this->db()->querySingle("SELECT id FROM media_files WHERE file_path = '/media/Named/Show/s01e01.mkv'");
        $unnamedFile = (int) $this->db()->querySingle("SELECT id FROM media_files WHERE file_path = '/media/Unnamed/Show/s01e01.mkv'");
        $this->db()->exec("INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_library_id, remote_id, remote_file_id, created_at, updated_at) VALUES ({$unnamedFile}, 1, 'plex', '1', 'left', 'left', '{$old}', '{$old}')");
        $logger = self::createStub(LoggerInterface::class);
        $writer = new \App\MediaServer\Sync\MediaServerSatelliteWriter(
            $this->titles(),
            $this->volumes(),
            $this->entries(),
            $this->files(),
            $this->targets(),
            new \App\MediaServer\Repositories\MediaServerAnotherWorkRepository($this->mainDatabase(), new SqliteRunnerFactory(), $logger, new \App\Library\Identity\PeopleRepository($this->mainDatabase(), new SqliteRunnerFactory(), $logger), self::createStub(\App\MetadataProvider\MetadataProviderIdChanges::class), new \App\Library\Merge\MediaTitleOwedMergeRepository($this->mainDatabase(), $logger, new SqliteRunnerFactory(), new \App\Library\Owed\OwedWorkLedger($this->mainDatabase(), $logger, new SqliteRunnerFactory()))),
            new \App\Library\Files\MediaWriteTransaction($this->mainDatabase(), $logger, new SqliteRunnerFactory()),
            new ResultHandler($logger),
            $logger,
            new \Tests\Support\MediaServer\NoKeptOrderReads(),
            new \Tests\Support\MediaServer\NoLeftFolders(),
        );
        $adapter = self::createStub(\App\MediaServer\Sync\MediaServerSyncAdapter::class);
        $adapter->method('openWalk')->willReturn(new stdClass());
        $adapter->method('types')->willReturn(['plex']);
        $adapter->method('listLibraries')->willReturn(Result::successWithArray([$this->library('1', MediaKind::Series)]));
        $adapter->method('reportedState')->willReturn($this->state('1'));
        $adapter->method('walkLibrary')->willReturnCallback(
            static function (object $session, MediaServerSyncRun $run) use ($writer): \App\MediaServer\Sync\MediaServerLibraryWalk {
                $writer->writeFiles($run, [
                    ['path' => '/media/Named/Show/s01e01.mkv', 'data' => ['remote_file_id' => 'named', 'remote_library_id' => '1']],
                    ['path' => '/media/Unnamed/Show/s01e01.mkv', 'data' => ['remote_file_id' => 'unnamed', 'remote_library_id' => '1']],
                ]);
                return \App\MediaServer\Sync\MediaServerLibraryWalk::complete(new MediaServerLibraryState('1', null, 'Library 1', 'show', 500, 500, 500));
            },
        );
        $paths = [
            ['id' => 1, 'path' => '/media/Named', 'media_type' => 'series', 'title_depth' => 1, 'media_server_connection_ids' => [1]],
            ['id' => 2, 'path' => '/media/Unnamed', 'media_type' => 'series', 'title_depth' => 1, 'media_server_connection_ids' => []],
        ];

        $stats = $this->pipeline(paths: $paths)->syncConnection($adapter, $this->plex(), new stdClass(), null, true, false, null, MusicSectionMode::Include);

        self::assertSame(0, $stats->getPagesFailed());
        self::assertSame(1, $stats->getFiles());
        self::assertSame(1, $stats->getFilesOutsidePaths());
        self::assertSame(0, $stats->getUnmatchedFiles());
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM mediaserver_files'));
        self::assertSame((string) $namedFile, $this->scalar('SELECT media_file_id FROM mediaserver_files'));
    }

    /** @return iterable<string, array{bool}> */
    public static function satelliteTransactionModes(): iterable
    {
        yield 'batched' => [true];
        yield 'unbatched' => [false];
    }

    /**
     * A library with no id, an unsupported kind, a library outside the app's paths, and
     * one outside the scan's scope are never walked, each is counted where the summary
     * reports it, and the loop goes on to the library after them.
     */
    public function testLibrariesTheGatesRejectAreNeverWalked(): void
    {
        $adapter = new FakeMediaServerSyncAdapter([
            $this->library('', MediaKind::Movie, '/media/Movies'),
            $this->library('1', null),
            $this->library('2', MediaKind::Movie, '/elsewhere'),
            $this->library('3', MediaKind::Series, '/media/Shows'),
            $this->library('4', MediaKind::Movie, '/media/Movies'),
        ]);

        $stats = $this->sync($adapter, ['/media/Movies/One']);

        self::assertSame(['4'], $adapter->walked);
        self::assertSame(2, $stats->getSectionsSkipped());
        self::assertSame(1, $stats->getSectionsOutOfScope());
    }

    /**
     * FABLE-SCAN 1. A pass notes the folders of each server library it read and of each title it
     * read by its ID, and none for a library that lies over none of Tabularr's folders, so a scan's
     * settle can tell a server that read nothing of a library, as a wrong path mapping leaves it.
     */
    public function testAPassNotesTheFoldersOfTheServerLibrariesAndTitlesItRead(): void
    {
        $walked = $this->sync(new FakeMediaServerSyncAdapter([
            $this->library('2', MediaKind::Movie, '/elsewhere'),
            $this->library('4', MediaKind::Movie, '/media/Movies'),
        ]), ['/media/Movies/One']);
        self::assertSame(['/media/Movies'], $walked->readFolders());

        self::assertSame([], $this->sync(new FakeMediaServerSyncAdapter([$this->library('2', MediaKind::Movie, '/elsewhere')]))->readFolders());

        $this->seedLocateSeries(2);
        $adapter = new FakeMediaServerSyncAdapter([$this->library('2', MediaKind::Series)]);
        $adapter->located = [2 => [['remote_id' => 'new-series', 'library_type' => 'series', 'remote_library_id' => '2']]];
        $located = $this->pipeline()->syncScopedForPaths($adapter, MediaServerService::from('plex'), new stdClass(), ['/media/Scrubs2'], false, true, null, MusicSectionMode::Exclude)['plex_main'];
        self::assertSame(['/media/Scrubs2'], $located->readFolders(), 'the series read by the ID its search found');
    }

    /**
     * A pass notes the folders of each library whose walk answered every change of the library
     * up to its start and read every page, a whole walk or a narrowed walk that read everything
     * saved since the last one, which Get Recent Changes from Managers and Servers keeps for the
     * rest of its run so it walks a library at most once. It notes none for a walk that failed a
     * page or read only part of a library.
     */
    public function testAPassNotesTheFoldersOfOnlyTheLibrariesWhoseWalkAnsweredEveryChange(): void
    {
        $library = fn(): array => [$this->library('4', MediaKind::Movie, '/media/Movies')];
        self::assertSame(['/media/Movies'], $this->sync(new FakeMediaServerSyncAdapter($library()))->walkedFolders());

        self::assertSame([], $this->sync(new FakeMediaServerSyncAdapter($library(), failAPage: true))->walkedFolders(), 'a walk that failed a page');
        self::assertSame([], $this->sync(new FakeMediaServerSyncAdapter($library(), narrowedIds: ['4']))->walkedFolders(), 'a walk that read part of the library');
        self::assertSame(['/media/Movies'], $this->sync(new FakeMediaServerSyncAdapter($library(), throughStartIds: ['4']))->walkedFolders(), 'a narrowed walk that answered every change up to its start');
        self::assertSame([], $this->sync(new FakeMediaServerSyncAdapter($library(), failAPage: true, throughStartIds: ['4']))->walkedFolders(), 'such a walk that failed a page');
    }

    /** A connection the path does not name walks nothing, though its library overlaps the path. */
    public function testAConnectionThePathDoesNotNameWalksNothing(): void
    {
        $adapter = new FakeMediaServerSyncAdapter([$this->library('4', MediaKind::Movie, '/media/Movies')]);

        $this->pipeline(servedBy: [2])->syncConnection($adapter, $this->plex(), new stdClass(), null, true, false, null, MusicSectionMode::Include);

        self::assertSame([], $adapter->walked);

        $named = new FakeMediaServerSyncAdapter([$this->library('4', MediaKind::Movie, '/media/Movies')]);
        $this->pipeline(servedBy: [1])->syncConnection($named, $this->plex(), new stdClass(), null, true, false, null, MusicSectionMode::Include);

        self::assertSame(['4'], $named->walked, 'the same library is walked once the path names the connection');
    }

    /** A music library held for the music split is never walked on a pass that excludes it. */
    public function testTheMusicSplitHoldsBackAMusicLibrary(): void
    {
        $adapter = new FakeMediaServerSyncAdapter([
            $this->library('2', MediaKind::Music),
            $this->library('1', MediaKind::Movie),
        ]);

        $this->sync($adapter, null, MusicSectionMode::Exclude);

        self::assertSame(['1'], $adapter->walked);
    }

    /**
     * On a plain scan a library whose stored watermark matches is skipped when the app
     * tracked nothing new under it, and the next library is still walked.
     */
    public function testAFreshLibraryIsSkippedOnAPlainScan(): void
    {
        self::assertTrue($this->libraries()->upsertLibraryState(1, MediaServerService::from('plex'), $this->state('1'), '2099-01-01 00:00:00')->isSuccess());
        $adapter = new FakeMediaServerSyncAdapter([
            $this->library('1', MediaKind::Movie),
            $this->library('2', MediaKind::Movie, '/media/Other'),
        ]);

        $stats = $this->pipeline()->syncConnection($adapter, $this->plex(), new stdClass(), null, false, true, null, MusicSectionMode::Include);

        self::assertSame(['2'], $adapter->walked);
        self::assertSame(1, $stats->getSectionsFresh());
    }

    /** A connection of a type the adapter does not speak is refused before any request. */
    public function testAConnectionOfAnotherTypeIsRefusedBeforeAnyRequest(): void
    {
        $this->db()->exec("INSERT INTO connections (id, config_key, name, type) VALUES (2, 'emby_main', 'Emby', 'emby')");
        $adapter = new FakeMediaServerSyncAdapter([$this->library('1', MediaKind::Movie)]);
        $emby = new Connection('emby_main', 'Emby', 'emby', true, 'emby.local', 8097, false, '', 'tok', '');

        $stats = $this->pipeline()->syncConnection($adapter, $emby, new stdClass(), null, true, false, null, MusicSectionMode::Include);

        self::assertSame([], $adapter->calls);
        self::assertSame(1, $stats->getPagesFailed());
        self::assertSame(0, $stats->getSwept());
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM mediaserver_titles'));
    }

    /** A connection with no `connections` row, or a blank token, is refused before any request. */
    public function testAConnectionThatCannotBeReachedIsRefusedBeforeAnyRequest(): void
    {
        $adapter = new FakeMediaServerSyncAdapter([$this->library('1', MediaKind::Movie)]);
        $unknown = new Connection('plex_other', 'Plex', 'plex', true, 'plex.local', 32400, false, '', 'tok', '');
        $blankToken = new Connection('plex_main', 'Plex', 'plex', true, 'plex.local', 32400, false, '', '  ', '');

        $unknownStats = $this->pipeline()->syncConnection($adapter, $unknown, new stdClass(), null, true, false, null, MusicSectionMode::Include);
        $blankTokenStats = $this->pipeline()->syncConnection($adapter, $blankToken, new stdClass(), null, true, false, null, MusicSectionMode::Include);

        self::assertSame([], $adapter->calls);
        self::assertSame(1, $unknownStats->getPagesFailed());
        self::assertSame(1, $blankTokenStats->getPagesFailed());
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM mediaserver_titles'));
    }

    /** A missing server URL records a failure and leaves stored satellite rows intact. */
    public function testAMissingBaseUrlCountsAsFailedWorkBeforeAnyRequest(): void
    {
        $adapter = new FakeMediaServerSyncAdapter([$this->library('1', MediaKind::Movie)]);

        $stats = $this->pipeline(baseUrl: '')->syncConnection($adapter, $this->plex(), new stdClass(), null, true, false, null, MusicSectionMode::Include);

        self::assertSame(1, $stats->getPagesFailed());
        self::assertSame([], $adapter->calls);
        self::assertSame(0, $stats->getSwept());
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM mediaserver_titles'));
    }

    /** Progress counts libraries, reported before each is opened and once at the end. */
    public function testProgressCountsLibrariesAsTheyAreOpened(): void
    {
        $adapter = new FakeMediaServerSyncAdapter([
            $this->library('1', MediaKind::Movie),
            $this->library('2', MediaKind::Movie),
        ]);
        $progress = new class implements WorkProgressListener {
            /** @var list<string> */
            public array $advances = [];

            public function advance(int $done, int $total, string $detail = ''): void
            {
                $this->advances[] = $done . '/' . $total . ' ' . $detail;
            }

            public function note(string $detail, float $unitFraction = 0.0, ?\App\Core\Progress\ProgressCount $count = null): void {}
        };

        $this->pipeline()->syncConnection($adapter, $this->plex(), new stdClass(), null, true, false, $progress, MusicSectionMode::Include);

        self::assertSame(['0/2 ', '0/2 Library 1', '1/2 Library 2', '2/2 finishing up'], $progress->advances);
    }

    /**
     * A music pass counts only the music sections it walks. Counting the libraries it skips at
     * once gave the music walk a third of the pass, so 1,500 of 1,850 tracks moved no bar.
     */
    public function testAMusicPassCountsOnlyTheSectionsItWalks(): void
    {
        $adapter = new FakeMediaServerSyncAdapter([
            $this->library('1', MediaKind::Movie),
            $this->library('2', MediaKind::Music),
            $this->library('3', MediaKind::Movie),
        ]);
        $progress = new class implements WorkProgressListener {
            /** @var list<string> */
            public array $advances = [];

            public function advance(int $done, int $total, string $detail = ''): void
            {
                $this->advances[] = $done . '/' . $total . ' ' . $detail;
            }

            public function note(string $detail, float $unitFraction = 0.0, ?\App\Core\Progress\ProgressCount $count = null): void {}
        };

        $this->pipeline()->syncConnection($adapter, $this->plex(), new stdClass(), null, true, false, $progress, MusicSectionMode::Only);

        self::assertSame(['2'], $adapter->walked);
        self::assertSame(['0/1 ', '0/1 Library 2', '1/1 finishing up'], $progress->advances);
    }

    /**
     * A scoped force pass over titles the connection already knows fetches them by id,
     * sweeps what the fetch did not restamp and merges them. Library names still refresh,
     * because the pass never lists the libraries otherwise.
     */
    public function testATargetedForcePassSweepsAndMergesTheTitlesItFetched(): void
    {
        $this->seedKnownTitle();
        $merge = $this->createMock(MetadataMergeService::class);
        $merge->expects(self::once())->method('mergeTitles')->with([2])->willReturnCallback($this->mergeThatChangesVolume77(...));
        $adapter = new FakeMediaServerSyncAdapter([$this->library('1', MediaKind::Movie)]);

        $stats = $this->pipeline($merge)->syncScopedForPaths($adapter, MediaServerService::from('plex'), new stdClass(), ['/media/Film'], true, false, null, MusicSectionMode::Include);
        self::assertSame([77], $stats['plex_main']->changedRows()->volumeIds());

        self::assertSame(['listLibraries', 'syncTargetedTitles'], $adapter->calls);
        self::assertSame([], $adapter->walked);
        self::assertSame(1, $stats['plex_main']->getSwept());
        self::assertSame(0, $this->rowCount('SELECT COUNT(*) FROM mediaserver_titles WHERE media_title_id = 2'));
    }

    /** A scan's pass hands the titles it fetched to the scan's final merge instead. */
    public function testATargetedPassWithADeferredMergeOwesItsTitlesInsteadOfMerging(): void
    {
        $this->seedKnownTitle();
        $merge = $this->createMock(MetadataMergeService::class);
        $merge->expects(self::never())->method('mergeTitles');
        $adapter = new FakeMediaServerSyncAdapter([$this->library('1', MediaKind::Movie)]);
        $deferred = new \App\Library\Merge\DeferredMerge();

        $this->pipeline($merge)->syncScopedForPaths($adapter, MediaServerService::from('plex'), new stdClass(), ['/media/Film'], true, false, null, MusicSectionMode::Include, $deferred);

        self::assertSame([2], $deferred->titleIds());
    }

    /**
     * A targeted plain pass that wrote a title recounts the connection's labels, as a walk does,
     * so a label a newly found title carries counts it in the same scan. One that wrote nothing
     * reads no label.
     */
    public function testATargetedPassThatWroteATitleRecountsItsLabels(): void
    {
        $this->seedKnownTitle();
        self::assertTrue($this->db()->exec("UPDATE mediaserver_titles SET labels_json = '[\"New Movie Releases\"]' WHERE media_title_id = 2"));
        self::assertTrue($this->db()->exec("INSERT INTO mediaserver_labels (connection_id, service, remote_tag_id, name, title_count) VALUES (1, 'plex', '1534744', 'New Movie Releases', 0)"));
        $merge = self::createStub(MetadataMergeService::class);
        $merge->method('mergeTitles')->willReturn(Result::successWithInt(0));

        $this->pipeline($merge)->syncScopedForPaths(new FakeMediaServerSyncAdapter([], targetedWrites: false), MediaServerService::from('plex'), new stdClass(), ['/media/Film'], false, false, null, MusicSectionMode::Include);
        self::assertSame(0, $this->rowCount('SELECT title_count FROM mediaserver_labels'));

        $this->pipeline($merge)->syncScopedForPaths(new FakeMediaServerSyncAdapter([]), MediaServerService::from('plex'), new stdClass(), ['/media/Film'], false, false, null, MusicSectionMode::Include);
        self::assertSame(1, $this->rowCount('SELECT title_count FROM mediaserver_labels'));
    }

    /**
     * On 2026-11-28 a read of titles ran 38 minutes past a limit of 10, because nothing inside the
     * read asked the limit. A read by id asks its caller between batches of about 15 seconds at
     * the server's measured cost, stops where it is told to, keeps what it fetched, says so, and
     * walks nothing more.
     */
    public function testAReadByIdStopsBetweenBatchesWhenItsCallerSaysSo(): void
    {
        $pending = $this->seedShowsKnownToTheMainConnection(200);
        $adapter = new FakeMediaServerSyncAdapter([$this->library('1', MediaKind::Series)]);
        $asks = 0;
        $mayGoOn = static function () use (&$asks): bool {
            return ++$asks < 2;
        };

        $stats = $this->pipeline()->syncScopedForPaths($adapter, MediaServerService::from('plex'), new stdClass(), [], false, true, null, MusicSectionMode::Include, null, ['plex_main' => $pending], $mayGoOn)['plex_main'];

        $batch = (int) ceil(SettingsRegistry::MEDIASERVER_TARGETED_STOP_BATCH_SECONDS * 1_000_000 / SettingsRegistry::PLEX_TARGETED_ITEM_COST_MICROSECONDS);
        self::assertSame(2, $asks, 'the caller is asked before the second batch and before the third');
        self::assertCount(2 * $batch, $adapter->targetedRemoteIds, 'two batches were fetched');
        self::assertSame(['syncTargetedTitles', 'syncTargetedTitles'], $adapter->calls, 'and nothing was walked after the stop');
        self::assertTrue($stats->stoppedEarly());
        self::assertSame(0, $stats->getPagesFailed(), 'a stop is not a failure');
        self::assertSame(2 * $batch, $stats->getTitles());
    }

    /** A read by id whose caller never says stop fetches every title, in batches. */
    public function testAReadByIdThatMayGoOnFetchesEveryTitle(): void
    {
        $pending = $this->seedShowsKnownToTheMainConnection(200);
        $adapter = new FakeMediaServerSyncAdapter([$this->library('1', MediaKind::Series)]);

        $stats = $this->pipeline()->syncScopedForPaths($adapter, MediaServerService::from('plex'), new stdClass(), [], false, true, null, MusicSectionMode::Include, null, ['plex_main' => $pending], static fn(): bool => true)['plex_main'];

        self::assertCount(200, $adapter->targetedRemoteIds);
        self::assertSame(['syncTargetedTitles', 'syncTargetedTitles', 'syncTargetedTitles'], $adapter->calls);
        self::assertFalse($stats->stoppedEarly());
    }

    /** A walk asks its caller before each library after the first, and stops there when told to. */
    public function testAWalkStopsBetweenLibrariesWhenItsCallerSaysSo(): void
    {
        $adapter = new FakeMediaServerSyncAdapter([
            $this->library('1', MediaKind::Movie),
            $this->library('2', MediaKind::Movie),
            $this->library('3', MediaKind::Movie),
        ]);
        $asks = 0;
        $mayGoOn = static function () use (&$asks): bool {
            return ++$asks < 2;
        };

        $stats = $this->pipeline()->syncConnection($adapter, $this->plex(), new stdClass(), null, false, false, null, MusicSectionMode::Include, null, $mayGoOn);

        self::assertSame(['1', '2'], $adapter->walked);
        self::assertSame(2, $asks);
        self::assertTrue($stats->stoppedEarly());
        self::assertSame(0, $stats->getPagesFailed());
        self::assertSame(1, $this->rowCount("SELECT COUNT(*) FROM mediaserver_libraries WHERE remote_library_id = '2' AND remote_updated_at = 500"), 'a library walked to the end stores its watermark');
        self::assertSame(0, $this->rowCount("SELECT COUNT(*) FROM mediaserver_libraries WHERE remote_library_id = '3'"), 'a library not walked stores none');
    }

    /**
     * MEDIA-SERVER-MATCHING-KEEPS-ITS-MARKS-WHILE-A-SERVER-IS-OFF: a series whose renamed files the server
     * gave no answer for is merged, which judges it, by the first pass that reads it, also one that
     * changed no row. A targeted pass answers for the titles it fetched, and a walk for the folders of
     * the libraries it read in full.
     */
    public function testThePassThatGetsTheAnswerMergesTheSeriesThatWaitedForIt(): void
    {
        $this->seedKnownTitle();
        $asked = [];
        $owedReads = self::createStub(MediaServerOwedReadRepository::class);
        $owedReads->method('answered')->willReturnCallback(static function (int $connectionId, array $titleIds, \App\Core\Utils\FolderRoots $folders) use (&$asked): Result {
            $asked[] = [$connectionId, $titleIds, $folders->holds('/media/Film')];

            return Result::successWithArray([2]);
        });
        $merge = $this->createMock(MetadataMergeService::class);
        $merge->expects(self::exactly(2))->method('mergeTitles')->with([2])->willReturn(Result::successWithInt(0));
        $pipeline = $this->pipeline($merge, owedReads: $owedReads);

        $pipeline->syncScopedForPaths(new FakeMediaServerSyncAdapter([], targetedWrites: false), MediaServerService::from('plex'), new stdClass(), ['/media/Film'], false, false, null, MusicSectionMode::Include);
        $pipeline->syncConnection(new FakeMediaServerSyncAdapter([$this->library('1', MediaKind::Movie)]), $this->plex(), new stdClass(), null, false, false, null, MusicSectionMode::Include);

        self::assertSame([[1, [2], false], [1, [], true]], $asked);
    }

    /** A targeted plain pass that wrote and swept nothing neither sweeps nor merges. */
    public function testATargetedPassThatChangedNothingMergesNothing(): void
    {
        $this->seedKnownTitle();
        $merge = $this->createMock(MetadataMergeService::class);
        $merge->expects(self::never())->method('mergeTitles');
        $adapter = new FakeMediaServerSyncAdapter([], targetedWrites: false);

        $stats = $this->pipeline($merge)->syncScopedForPaths($adapter, MediaServerService::from('plex'), new stdClass(), ['/media/Film'], false, false, null, MusicSectionMode::Include);

        self::assertSame(['syncTargetedTitles'], $adapter->calls);
        self::assertSame(0, $stats['plex_main']->getSwept());
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM mediaserver_titles WHERE media_title_id = 2'));
    }

    /**
     * A title in two libraries is refreshed in both, and each library loses only the rows
     * its own fetch did not restamp. When the resolver kept one remote id per title, the
     * pass fetched one library and its title-wide sweep deleted every row of the other.
     */
    public function testATargetedForcePassRefreshesAndKeepsBothLibrariesOfOneTitle(): void
    {
        $this->seedTitleInTwoLibraries();
        $merge = $this->createMock(MetadataMergeService::class);
        $merge->expects(self::once())->method('mergeTitles')->with([3])
            ->willReturn(Result::successWithInt(1, 'merged', LogLevel::Debug)->withCategory('test'));
        $adapter = new FakeMediaServerSyncAdapter([], fetchItem: $this->restampLibrary(...));

        $stats = $this->pipeline($merge)->syncScopedForPaths($adapter, MediaServerService::from('plex'), new stdClass(), ['/media/Documentary'], true, false, null, MusicSectionMode::Include);

        self::assertSame(['400', '500'], $adapter->targetedRemoteIds, 'both libraries are fetched');
        self::assertSame(2, $stats['plex_main']->getSwept(), 'one dropped episode in each library');
        foreach (['4', '5'] as $library) {
            self::assertSame(4, $this->libraryRows($library), 'library ' . $library . ' keeps every row its fetch restamped');
            self::assertSame(0, $this->rowCount("SELECT COUNT(*) FROM mediaserver_entries WHERE remote_id = '{$library}099'"));
        }
    }

    /** A failed fetch in either library skips the sweep for both. */
    public function testAFailedFetchInOneLibrarySweepsNeither(): void
    {
        $this->seedTitleInTwoLibraries();
        $adapter = new FakeMediaServerSyncAdapter([], fetchItem: fn(MediaServerSyncRun $run, int $titleId, array $item): bool => $item['remote_library_id'] !== '5' && $this->restampLibrary($run, $titleId, $item));

        $stats = $this->pipeline()->syncScopedForPaths($adapter, MediaServerService::from('plex'), new stdClass(), ['/media/Documentary'], true, false, null, MusicSectionMode::Include);

        self::assertSame(1, $stats['plex_main']->getPagesFailed());
        self::assertSame(0, $stats['plex_main']->getSwept());
        self::assertSame(5, $this->libraryRows('4'), 'the dropped episode of the fetched library waits for a clean pass');
        self::assertSame(5, $this->libraryRows('5'));
    }

    /** An item with no library joins the merge and is never swept. */
    public function testAnItemWithNoLibraryMergesWithoutBeingSwept(): void
    {
        $this->seedTitleChain(2, '/media/Film', '/media/Film/film.mkv');
        $old = self::OLD;
        $this->db()->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES (2, 1, 'plex', NULL, '100', 'movie', '{$old}', '{$old}')");
        $merge = $this->createMock(MetadataMergeService::class);
        $merge->expects(self::once())->method('mergeTitles')->with([2])
            ->willReturn(Result::successWithInt(1, 'merged', LogLevel::Debug)->withCategory('test'));
        $adapter = new FakeMediaServerSyncAdapter([]);

        $stats = $this->pipeline($merge)->syncScopedForPaths($adapter, MediaServerService::from('plex'), new stdClass(), ['/media/Film'], true, false, null, MusicSectionMode::Include);

        self::assertSame(0, $stats['plex_main']->getSwept());
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM mediaserver_titles WHERE media_title_id = 2'));
    }

    /** A scope of blank paths is no scope, and nothing is asked of the server. */
    public function testABlankScopeDoesNothing(): void
    {
        $adapter = new FakeMediaServerSyncAdapter([$this->library('1', MediaKind::Movie)]);

        self::assertSame([], $this->pipeline()->syncScopedForPaths($adapter, MediaServerService::from('plex'), new stdClass(), [' ', ''], true, false, null, MusicSectionMode::Include));
        self::assertSame([], $adapter->calls);
    }

    /**
     * A scope the dispatch walks costs every file of its titles' libraries at the scan's walk
     * cost, plus one request per library. Fetching one more show by id than the walk's
     * dispatch cost makes the dispatch walk library 1.
     */
    public function testAScanPricesAWalkedScopeAtTheScanWalkCostOfItsLibraries(): void
    {
        $files = LargeLibraryTargetRepository::FILES_PER_LIBRARY;
        $request = SettingsRegistry::PLEX_TARGETED_ITEM_COST_MICROSECONDS;
        $paths = $this->seedShowsKnownToTheMainConnection(intdiv($files * SettingsRegistry::PLEX_WALK_FILE_COST_MICROSECONDS + $request, $request) + 1);

        $seconds = $this->pipeline()->estimateScopedSeconds(MediaServerService::from('plex'), ['plex_main' => $paths]);

        self::assertEqualsWithDelta(($files * SettingsRegistry::PLEX_SCAN_WALK_FILE_COST_MICROSECONDS + $request) / 1_000_000, $seconds, 1e-9);
    }

    /** A title cheaper to fetch by id than to walk its library for costs its fetch. */
    public function testAScanPricesATargetedScopeAtItsFetch(): void
    {
        $this->seedKnownTitle();

        $seconds = $this->pipeline()->estimateScopedSeconds(MediaServerService::from('plex'), ['plex_main' => ['/media/Film']]);

        self::assertEqualsWithDelta(SettingsRegistry::PLEX_TARGETED_ITEM_COST_MICROSECONDS / 1_000_000, $seconds, 1e-9);
    }

    /** A blank scope, or one no tracked title or served path lies under, costs nothing. */
    public function testAScanPricesAScopeWithNothingToReadAtNothing(): void
    {
        $this->seedKnownTitle();

        self::assertSame(0.0, $this->pipeline()->estimateScopedSeconds(MediaServerService::from('plex'), ['plex_main' => [' ', '']]));
        self::assertSame(0.0, $this->pipeline()->estimateScopedSeconds(MediaServerService::from('plex'), ['plex_main' => ['/media/Nothing Here']]));
        self::assertSame(0.0, $this->pipeline()->estimateScopedSeconds(MediaServerService::from('plex'), ['plex_other' => ['/media/Film']]), 'another connection\'s paths');
        self::assertSame(0.0, $this->pipeline(servedBy: [2])->estimateScopedSeconds(MediaServerService::from('plex'), ['plex_main' => ['/media/Film']]));
    }

    /** The overlap test is bidirectional and never matches a sibling that shares a prefix. */
    public function testOverlapMatchesEitherDirectionAndNeverASibling(): void
    {
        $mapper = new PathMapper([]);

        self::assertTrue(MediaServerSyncPipeline::overlapsAnyPath(['/media'], $mapper, ['/media/Movies/One']));
        self::assertTrue(MediaServerSyncPipeline::overlapsAnyPath(['/media/Movies/One'], $mapper, ['/media']));
        self::assertTrue(MediaServerSyncPipeline::overlapsAnyPath(['/media/Movies'], $mapper, ['/media/Movies']));
        self::assertFalse(MediaServerSyncPipeline::overlapsAnyPath(['/media/Movies'], $mapper, ['/media/Movies2']));
        self::assertFalse(MediaServerSyncPipeline::overlapsAnyPath(['/media/Movies2'], $mapper, ['/media/Movies']));
        self::assertFalse(MediaServerSyncPipeline::overlapsAnyPath(['/media'], $mapper, []));
    }

    /**
     * A server location in another letter case overlaps the library path on Windows, where
     * the two are one folder, in either direction. On Linux they are two folders.
     */
    public function testALocationInAnotherLetterCaseOverlapsOnlyWhereNamesFold(): void
    {
        $mapper = new PathMapper([]);
        $folds = HostPlatform::current()->isWindows();

        self::assertSame($folds, MediaServerSyncPipeline::overlapsAnyPath(['D:\\Media'], $mapper, ['d:/media/TV']));
        self::assertSame($folds, MediaServerSyncPipeline::overlapsAnyPath(['D:\\MEDIA\\TV\\Show'], $mapper, ['d:/media/TV']));
    }

    /** A full pass in which every library sat outside the app's paths records a miss. */
    public function testAFullPassThatOverlapsNothingRecordsAMiss(): void
    {
        $misses = $this->createMock(MediaServerUnmatchedSyncRepository::class);
        $misses->expects(self::once())->method('recordMiss')->with('plex_main')->willReturn(Result::successWithInt(1));
        $misses->expects(self::never())->method('clear');

        $adapter = new FakeMediaServerSyncAdapter([$this->library('1', MediaKind::Movie, '/elsewhere')]);
        $this->pipeline(misses: $misses)->syncConnection($adapter, $this->plex(), new stdClass(), null, true, false, null, MusicSectionMode::Include);

        self::assertSame([], $adapter->walked);
    }

    /** A full pass that walked a library and matched none of its files records a miss. */
    public function testAFullPassThatMatchesNoFileRecordsAMiss(): void
    {
        $misses = $this->createMock(MediaServerUnmatchedSyncRepository::class);
        $misses->expects(self::once())->method('recordMiss')->with('plex_main')->willReturn(Result::successWithInt(1));

        $adapter = new FakeMediaServerSyncAdapter([$this->library('1', MediaKind::Movie)], unmatchedFiles: 3);
        $this->pipeline(misses: $misses)->syncConnection($adapter, $this->plex(), new stdClass(), null, true, false, null, MusicSectionMode::Include);
    }

    /**
     * A recorded miss ends the connection's owed reads, because no read of a server that
     * matched nothing lists a file. A pass that matched a file ends none.
     */
    public function testARecordedMissEndsTheConnectionsOwedReadsAndAMatchEndsNone(): void
    {
        $owedReads = $this->createMock(MediaServerOwedReadRepository::class);
        $owedReads->expects(self::once())->method('forgetConnection')->with(self::greaterThan(0))->willReturn(Result::successWithInt(4));
        $owedReads->method('answered')->willReturn(Result::successWithArray([]));

        $adapter = new FakeMediaServerSyncAdapter([$this->library('1', MediaKind::Movie, '/elsewhere')]);
        $this->pipeline(owedReads: $owedReads)->syncConnection($adapter, $this->plex(), new stdClass(), ['/media'], false, true, null, MusicSectionMode::Include);

        $kept = $this->createMock(MediaServerOwedReadRepository::class);
        $kept->expects(self::never())->method('forgetConnection');
        $kept->method('answered')->willReturn(Result::successWithArray([]));
        $matched = new FakeMediaServerSyncAdapter([$this->library('1', MediaKind::Movie)], matchedFiles: 1, unmatchedFiles: 3);
        $this->pipeline(owedReads: $kept)->syncConnection($matched, $this->plex(), new stdClass(), ['/media'], false, true, null, MusicSectionMode::Include);
    }

    /**
     * Library paths that cannot be read are not paths that name no server, so the pass fails
     * before it reads the server, and it neither clears nor records the no-match verdict.
     */
    public function testAPassWhoseLibraryPathsCannotBeReadFailsAndLeavesTheRecordAlone(): void
    {
        $misses = $this->createMock(MediaServerUnmatchedSyncRepository::class);
        $misses->expects(self::never())->method('recordMiss');
        $misses->expects(self::never())->method('clear');
        $adapter = new FakeMediaServerSyncAdapter([$this->library('1', MediaKind::Movie)], unmatchedFiles: 3);

        $stats = $this->pipeline(misses: $misses, pathsRead: false)->syncConnection($adapter, $this->plex(), new stdClass(), null, true, false, null, MusicSectionMode::Include);

        self::assertSame([1, []], [$stats->getPagesFailed(), $adapter->walked]);
        self::assertSame(self::UNREAD_PATHS, $stats->pausedBecause(), 'The sync task says why the server was not read.');
    }

    /**
     * A media server connection saved without its API key is not a server that failed, so the pass
     * ends before it asks the server, and the sync task says that the connection has no API key and
     * where to add it, rather than that the server could not be read completely.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('mediaServersWithoutAKey')]
    public function testAConnectionWithNoApiKeyIsNotReadAndSaysWhereToAddTheKey(string $type, string $name, string $key): void
    {
        $adapter = new FakeMediaServerSyncAdapter([$this->library('1', MediaKind::Movie)], types: [$type]);
        $connection = new Connection($type . '_main', $name, $type, true, 'media.local', 8096, false, '', $key, '');

        $stats = $this->pipeline()->syncConnection($adapter, $connection, new stdClass(), null, true, false, null, MusicSectionMode::Include);

        self::assertSame([1, []], [$stats->getPagesFailed(), $adapter->walked], 'Nothing is asked of the server.');
        self::assertSame(
            $name . ' has no API key, so Tabularr did not read it. Add its API key to the connection on the ' . SettingsPath::Connections->value . ' page.',
            $stats->pausedBecause(),
        );
    }

    /**
     * Each media server with no key, and with the placeholder older config.json templates
     * shipped, which Settings, Status also reports as a missing key, because it is a prompt
     * rather than a credential.
     *
     * @return iterable<string, array{string, string, string}>
     */
    public static function mediaServersWithoutAKey(): iterable
    {
        foreach ([['plex', 'Plex'], ['jellyfin', 'Jellyfin'], ['emby', 'Emby']] as [$type, $name]) {
            yield $name => [$type, $name, ''];
            yield $name . ' with the placeholder' => [$type, $name, Connection::PLACEHOLDER_API_KEY];
        }
    }

    /** The sentence the sync task shows for a pass whose library paths could not be read. */
    private const string UNREAD_PATHS = 'Tabularr could not read its library paths, so it did not read Plex this time.';

    /**
     * The failure ends with the read: a library path read that fails is not kept, so the next
     * sync reads the paths again and reads the server.
     */
    public function testTheNextSyncAfterTheLibraryPathsReadAgainReadsTheServer(): void
    {
        $adapter = new FakeMediaServerSyncAdapter([$this->library('1', MediaKind::Movie)]);
        $pipeline = $this->pipeline(pathReads: [
            Result::databaseFailure('database is locked'),
            Result::successWithArray([['id' => 1, 'path' => '/media', 'media_type' => 'movie', 'title_depth' => 1, 'media_server_connection_ids' => [1, 2]]]),
        ]);

        $failed = $pipeline->syncConnection($adapter, $this->plex(), new stdClass(), null, true, false, null, MusicSectionMode::Include);
        $next = $pipeline->syncConnection($adapter, $this->plex(), new stdClass(), null, true, false, null, MusicSectionMode::Include);

        self::assertSame([self::UNREAD_PATHS, ''], [$failed->pausedBecause(), $next->pausedBecause()]);
        self::assertSame(0, $next->getPagesFailed());
        self::assertSame(['1'], $adapter->walked);
    }

    /** A scoped pass whose library paths cannot be read fails too, rather than finding nothing to do. */
    public function testAScopedPassWhoseLibraryPathsCannotBeReadFails(): void
    {
        $adapter = new FakeMediaServerSyncAdapter([$this->library('1', MediaKind::Movie)]);

        $stats = $this->pipeline(pathsRead: false)->syncScopedForPaths($adapter, MediaServerService::from('plex'), new stdClass(), ['/media/Movies'], false, true, null, MusicSectionMode::Include)['plex_main'];

        self::assertSame(1, $stats->getPagesFailed());
        self::assertSame(self::UNREAD_PATHS, $stats->pausedBecause());
    }

    /** Any matched file clears the record, on a scoped pass as on a full one. */
    public function testAMatchedFileClearsTheRecord(): void
    {
        $misses = $this->createMock(MediaServerUnmatchedSyncRepository::class);
        $misses->expects(self::never())->method('recordMiss');
        $misses->expects(self::once())->method('clear')->with('plex_main')->willReturn(Result::successWithInt(1));

        $adapter = new FakeMediaServerSyncAdapter([$this->library('1', MediaKind::Movie)], matchedFiles: 1, unmatchedFiles: 3);
        $this->pipeline(misses: $misses)->syncConnection($adapter, $this->plex(), new stdClass(), ['/media'], false, true, null, MusicSectionMode::Include);
    }

    /**
     * A pass that left an overlapping library unread, or failed a page, saw part of the server
     * and leaves the record alone: one library outside the scope, one fresh, one held for the
     * music split, one read narrowed, and one full pass with a failed page.
     */
    public function testAPassThatLeftAnOverlappingLibraryUnreadLeavesTheRecordAlone(): void
    {
        $misses = $this->createMock(MediaServerUnmatchedSyncRepository::class);
        $misses->expects(self::never())->method('recordMiss');
        $misses->expects(self::never())->method('clear');
        $pipeline = $this->pipeline(misses: $misses);

        self::assertTrue($this->libraries()->upsertLibraryState(1, MediaServerService::from('plex'), $this->state('2'), '2099-01-01 00:00:00')->isSuccess());
        $fresh = new FakeMediaServerSyncAdapter([
            $this->library('1', MediaKind::Movie, '/media/Movies'),
            $this->library('2', MediaKind::Series, '/media/Shows'),
        ], unmatchedFiles: 3);
        $pipeline->syncConnection($fresh, $this->plex(), new stdClass(), ['/media'], false, true, null, MusicSectionMode::Include);
        self::assertSame(['1'], $fresh->walked);

        $outOfScope = new FakeMediaServerSyncAdapter([
            $this->library('1', MediaKind::Movie, '/media/Movies'),
            $this->library('2', MediaKind::Series, '/media/Shows'),
        ], unmatchedFiles: 3);
        $pipeline->syncConnection($outOfScope, $this->plex(), new stdClass(), ['/media/Movies'], true, false, null, MusicSectionMode::Include);
        self::assertSame(['1'], $outOfScope->walked);

        $held = new FakeMediaServerSyncAdapter([
            $this->library('1', MediaKind::Movie, '/media/Movies'),
            $this->library('3', MediaKind::Music, '/media/Music'),
        ], unmatchedFiles: 3);
        $pipeline->syncConnection($held, $this->plex(), new stdClass(), ['/media'], true, false, null, MusicSectionMode::Exclude);
        self::assertSame(['1'], $held->walked);

        $narrowed = new FakeMediaServerSyncAdapter([$this->library('1', MediaKind::Movie)], narrowedIds: ['1'], unmatchedFiles: 3);
        $pipeline->syncConnection($narrowed, $this->plex(), new stdClass(), ['/media'], false, false, null, MusicSectionMode::Include);

        $failed = new FakeMediaServerSyncAdapter([$this->library('1', MediaKind::Movie)], failAPage: true, unmatchedFiles: 3);
        $pipeline->syncConnection($failed, $this->plex(), new stdClass(), null, true, false, null, MusicSectionMode::Include);
    }

    /**
     * A scoped pass that read every overlapping library completely and matched none of its
     * files records a miss, as Scan & Update over a whole library does.
     */
    public function testAScopedPassThatReadEveryOverlappingLibraryAndMatchedNothingRecordsAMiss(): void
    {
        $misses = $this->createMock(MediaServerUnmatchedSyncRepository::class);
        $misses->expects(self::once())->method('recordMiss')->with('plex_main')->willReturn(Result::successWithInt(1));
        $misses->expects(self::never())->method('clear');

        $adapter = new FakeMediaServerSyncAdapter([
            $this->library('1', MediaKind::Movie, '/media/Movies'),
            $this->library('2', MediaKind::Series, '/elsewhere'),
        ], unmatchedFiles: 3);
        $this->pipeline(misses: $misses)->syncConnection($adapter, $this->plex(), new stdClass(), ['/media'], true, false, null, MusicSectionMode::Include);

        self::assertSame(['1'], $adapter->walked);
    }

    /**
     * A scoped pass in which no library the server lists overlaps an app path records a miss,
     * whatever its scope or music split, because the listing is complete. It walks nothing.
     */
    public function testAScopedPassThatOverlapsNothingRecordsAMissWithoutAWalk(): void
    {
        $misses = $this->createMock(MediaServerUnmatchedSyncRepository::class);
        $misses->expects(self::exactly(2))->method('recordMiss')->with('plex_main')->willReturn(Result::successWithInt(1));
        $misses->expects(self::never())->method('clear');
        $pipeline = $this->pipeline(misses: $misses);

        $libraries = [
            $this->library('1', MediaKind::Movie, '/data/movies'),
            $this->library('2', MediaKind::Music, '/data/music'),
        ];
        $plain = new FakeMediaServerSyncAdapter($libraries);
        $pipeline->syncConnection($plain, $this->plex(), new stdClass(), ['/media/Movies/One'], false, true, null, MusicSectionMode::Include);
        $split = new FakeMediaServerSyncAdapter($libraries);
        $pipeline->syncConnection($split, $this->plex(), new stdClass(), ['/media'], true, false, null, MusicSectionMode::Exclude);

        self::assertSame([[], []], [$plain->walked, $split->walked]);
    }

    /** A library that overlaps an app path, even one held for the music split, rules out the overlap miss. */
    public function testAHeldMusicLibraryThatOverlapsRulesOutTheOverlapMiss(): void
    {
        $misses = $this->createMock(MediaServerUnmatchedSyncRepository::class);
        $misses->expects(self::never())->method('recordMiss');

        $adapter = new FakeMediaServerSyncAdapter([
            $this->library('1', MediaKind::Movie, '/data/movies'),
            $this->library('2', MediaKind::Music, '/media/Music'),
        ]);
        $this->pipeline(misses: $misses)->syncConnection($adapter, $this->plex(), new stdClass(), ['/media'], true, false, null, MusicSectionMode::Exclude);
    }

    /** A targeted fetch that matched a file clears the record, since it lists no library. */
    public function testATargetedFetchThatMatchedAFileClearsTheRecord(): void
    {
        $this->seedKnownTitle();
        $misses = $this->createMock(MediaServerUnmatchedSyncRepository::class);
        $misses->expects(self::never())->method('recordMiss');
        $misses->expects(self::once())->method('clear')->with('plex_main')->willReturn(Result::successWithInt(1));

        $adapter = new FakeMediaServerSyncAdapter([], fetchItem: static function (MediaServerSyncRun $run): bool {
            $run->stats->incrementFiles();
            return true;
        });
        $this->pipeline(misses: $misses)->syncScopedForPaths($adapter, MediaServerService::from('plex'), new stdClass(), ['/media/Film'], false, false, null, MusicSectionMode::Include);

        self::assertSame(['100'], $adapter->targetedRemoteIds);
        self::assertSame([], $adapter->walked);
    }

    /** A connection bound to no library path had nothing to compare, so its record is cleared. */
    public function testAConnectionBoundToNoPathClearsTheRecord(): void
    {
        $misses = $this->createMock(MediaServerUnmatchedSyncRepository::class);
        $misses->expects(self::never())->method('recordMiss');
        $misses->expects(self::once())->method('clear')->with('plex_main')->willReturn(Result::successWithInt(0));

        $adapter = new FakeMediaServerSyncAdapter([$this->library('1', MediaKind::Movie, '/elsewhere')]);
        $this->pipeline(misses: $misses, servedBy: [])->syncConnection($adapter, $this->plex(), new stdClass(), null, true, false, null, MusicSectionMode::Include);
    }

    /**
     * @param list<string>|null $scopePaths
     */
    private function sync(FakeMediaServerSyncAdapter $adapter, ?array $scopePaths = null, MusicSectionMode $musicSections = MusicSectionMode::Include): MediaServerSyncStats
    {
        return $this->pipeline()->syncConnection($adapter, $this->plex(), new stdClass(), $scopePaths, true, false, null, $musicSections);
    }

    /** Removing a stale satellite places its canonical title in the merge scope. */
    public function testAFullWalkMergesTheTitlesWhoseStaleRowsAreSwept(): void
    {
        $merge = $this->createMock(MetadataMergeService::class);
        $merge->expects(self::once())->method('mergeTitles')->with([1])->willReturnCallback($this->mergeThatChangesVolume77(...));
        $adapter = new FakeMediaServerSyncAdapter([$this->library('1', MediaKind::Movie)]);
        $stats = $this->pipeline(merge: $merge)->syncConnection($adapter, $this->plex(), new stdClass(), null, true, false, null, MusicSectionMode::Include);
        self::assertSame(1, $stats->getSwept());
        self::assertSame([77], $stats->changedRows()->volumeIds(), 'The rows its own merge changed are its changed rows.');
    }

    /**
     * @param list<int> $titleIds
     * @return Result<int>
     */
    private function mergeThatChangesVolume77(array $titleIds, ?callable $onChunk = null, ?ChangedRows $changes = null): Result
    {
        $changes?->volume(77);

        return Result::successWithInt(count($titleIds), 'merged', LogLevel::Debug)->withCategory('test');
    }

    /** A plain pass preserves stale rows and skips a merge when it changes no title. */
    public function testAPlainPassKeepsStaleRowsAndDoesNotMergeUntouchedTitles(): void
    {
        $merge = $this->createMock(MetadataMergeService::class);
        $merge->expects(self::never())->method('mergeTitles');
        $adapter = new FakeMediaServerSyncAdapter([$this->library('1', MediaKind::Movie)]);
        $stats = $this->pipeline(merge: $merge)->syncConnection($adapter, $this->plex(), new stdClass(), null, false, false, null, MusicSectionMode::Include);
        self::assertSame(0, $stats->getSwept());
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM mediaserver_titles'));
    }

    /** New local files require a walk even when the remote freshness tuple remains unchanged. */
    public function testNewTrackedFilesReopenAFreshRemoteLibrary(): void
    {
        self::assertTrue($this->libraries()->upsertLibraryState(1, MediaServerService::from('plex'), $this->state('1'), self::OLD)->isSuccess());
        $this->seedTitleChain(2, '/media/New', '/media/New/file.mkv');
        $adapter = new FakeMediaServerSyncAdapter([$this->library('1', MediaKind::Movie)]);
        $stats = $this->pipeline()->syncConnection($adapter, $this->plex(), new stdClass(), null, true, true, null, MusicSectionMode::Include);
        self::assertSame(['1'], $adapter->walked);
        self::assertSame(0, $stats->getSectionsFresh());
    }

    /** A music pass cannot target movie titles through the scoped fast path. */
    public function testTargetedMovieTitlesDoNoWorkDuringAMusicOnlyPass(): void
    {
        $this->seedKnownTitle();
        $adapter = new FakeMediaServerSyncAdapter([]);
        $out = $this->pipeline()->syncScopedForPaths($adapter, MediaServerService::from('plex'), new stdClass(), ['/media/Film'], true, false, null, MusicSectionMode::Only);
        self::assertSame([], $adapter->targetedRemoteIds);
        self::assertSame([], $adapter->walked);
        self::assertSame(0, $out['plex_main']->getTitles());
    }

    /** A listing refreshes display metadata without claiming a completed library walk. */
    public function testLibraryNamesRefreshEvenWhenTheLibraryWalkIsSkipped(): void
    {
        self::assertTrue($this->libraries()->upsertLibraryState(1, MediaServerService::from('plex'), new MediaServerLibraryState('2', null, 'Old', 'music', null, null, null), self::OLD)->isSuccess());
        $adapter = new FakeMediaServerSyncAdapter([
            $this->library('', null),
            $this->library('2', MediaKind::Music),
        ]);
        $this->sync($adapter, musicSections: MusicSectionMode::Exclude);
        self::assertSame('Library 2', $this->libraries()->getLibraryStates(1)[2]->title);
        self::assertSame(self::OLD, $this->libraries()->getLibraryStates(1)[2]->lastWalkedAt);
    }

    /** An empty remote library supplies no unmatched file evidence for a health warning. */
    public function testAnEmptyWalkDoesNotClaimAConnectionMatchMiss(): void
    {
        $misses = $this->createMock(MediaServerUnmatchedSyncRepository::class);
        $misses->expects(self::never())->method('recordMiss');
        $misses->expects(self::never())->method('clear');
        $adapter = new FakeMediaServerSyncAdapter([$this->library('1', MediaKind::Movie)]);
        $this->pipeline(misses: $misses)->syncConnection($adapter, $this->plex(), new stdClass(), null, true, false, null, MusicSectionMode::Include);
    }

    /** A scoped pass fetches nothing for a connection the scanned path does not name. */
    public function testAScopedPassSkipsAConnectionThePathDoesNotName(): void
    {
        $this->seedKnownTitle();
        $this->db()->exec("INSERT INTO connections (id, config_key, name, type) VALUES (2, 'plex_second', 'Second Plex', 'plex')");
        $old = self::OLD;
        $this->db()->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES (2, 2, 'plex', '2', '200', 'movie', '{$old}', '{$old}')");
        $other = new Connection('plex_second', 'Second Plex', 'plex', true, 'fake.invalid', 1, false, '', 'fake', '');
        $adapter = new FakeMediaServerSyncAdapter([]);
        $out = $this->pipeline(servedBy: [2], connections: [$this->plex(), $other])->syncScopedForPaths($adapter, MediaServerService::from('plex'), new stdClass(), ['/media/Film'], false, false, null, MusicSectionMode::Include);
        self::assertSame(['200'], $adapter->targetedRemoteIds);
        self::assertSame(0, $out['plex_main']->getTitles());
        self::assertSame(1, $out['plex_second']->getTitles());
    }

    /** Every enabled connection contributes its own scoped result. */
    public function testAScopedPassReportsEveryEnabledConnection(): void
    {
        $this->seedKnownTitle();
        $this->db()->exec("INSERT INTO connections (id, config_key, name, type) VALUES (2, 'plex_second', 'Second Plex', 'plex')");
        $old = self::OLD;
        $this->db()->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES (2, 2, 'plex', '2', '200', 'movie', '{$old}', '{$old}')");
        $other = new Connection('plex_second', 'Second Plex', 'plex', true, 'fake.invalid', 1, false, '', 'fake', '');
        $adapter = new FakeMediaServerSyncAdapter([]);
        $out = $this->pipeline(connections: [$this->plex(), $other])->syncScopedForPaths($adapter, MediaServerService::from('plex'), new stdClass(), ['/media/Film'], false, false, null, MusicSectionMode::Include);
        self::assertSame(['plex_main', 'plex_second'], array_keys($out));
        self::assertSame(['100', '200'], $adapter->targetedRemoteIds);
        self::assertSame(1, $out['plex_main']->getTitles());
        self::assertSame(1, $out['plex_second']->getTitles());
    }

    /**
     * A scan of one title, with sixty titles due for another connection's follow-up reads,
     * fetches only that title on its own connection. Merged by type, the sixty would have
     * joined its scope too.
     */
    public function testOwedReadsOfOneConnectionNeverWidenAnother(): void
    {
        $this->seedKnownTitle();
        $pending = $this->seedShowsKnownToTheMainConnection(60);
        $this->db()->exec("INSERT INTO connections (id, config_key, name, type) VALUES (2, 'plex_music', 'Plex Music', 'plex')");
        $music = new Connection('plex_music', 'Plex Music', 'plex', true, 'fake.invalid', 1, false, '', 'fake', '');
        $adapter = new FakeMediaServerSyncAdapter([]);

        $out = $this->pipeline(connections: [$this->plex(), $music])->syncScopedForPaths($adapter, MediaServerService::from('plex'), new stdClass(), ['/media/Film'], false, true, null, MusicSectionMode::Include, null, ['plex_music' => $pending]);

        self::assertSame(['100'], $adapter->targetedRemoteIds, 'the main connection fetched its one scanned title');
        self::assertSame(1, $out['plex_main']->getTitles());
        self::assertSame(0, $out['plex_music']->getTitles(), 'the music connection holds none of its waiting titles');
    }

    /** Owed reads with no scanned path reach only the connection they belong to. */
    public function testOwedReadsAloneReachOnlyTheirConnection(): void
    {
        $pending = $this->seedShowsKnownToTheMainConnection(3);
        $this->db()->exec("INSERT INTO connections (id, config_key, name, type) VALUES (2, 'plex_music', 'Plex Music', 'plex')");
        $music = new Connection('plex_music', 'Plex Music', 'plex', true, 'fake.invalid', 1, false, '', 'fake', '');
        $adapter = new FakeMediaServerSyncAdapter([]);

        $out = $this->pipeline(connections: [$this->plex(), $music])->syncScopedForPaths($adapter, MediaServerService::from('plex'), new stdClass(), [], false, true, null, MusicSectionMode::Include, null, ['plex_main' => $pending]);

        self::assertSame(['plex_main'], array_keys($out));
        self::assertSame(['1000', '1010', '1020'], $adapter->targetedRemoteIds);
    }

    /**
     * Shows `/media/Show 0` onward, each with a stored item on the main connection, and
     * returns their title paths.
     *
     * @return list<string>
     */
    private function seedShowsKnownToTheMainConnection(int $count): array
    {
        $old = self::OLD;
        $paths = [];
        for ($i = 0; $i < $count; $i++) {
            $titleId = 100 + $i;
            $this->seedTitleChain($titleId, "/media/Show {$i}", "/media/Show {$i}/s01e01.mkv");
            $this->db()->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES ({$titleId}, 1, 'plex', '1', '{$titleId}0', 'series', '{$old}', '{$old}')");
            $paths[] = "/media/Show {$i}";
        }

        return $paths;
    }

    private function plex(): Connection
    {
        return new Connection('plex_main', 'Plex', 'plex', true, 'plex.local', 32400, false, '', 'tok', '');
    }

    /** Title 2, synced before under remote id 100 and not restamped since. */
    /** @return list<string> the remote ids of the title's rows on connection 1, in order */
    private function titleRowIds(int $titleId): array
    {
        $joined = $this->scalar('SELECT GROUP_CONCAT(remote_id) FROM mediaserver_titles WHERE connection_id = 1 AND media_title_id = ' . $titleId);
        $ids = $joined === '' ? [] : explode(',', $joined);
        sort($ids);

        return $ids;
    }

    private function seedKnownTitle(): void
    {
        $old = self::OLD;
        $this->seedTitleChain(2, '/media/Film', '/media/Film/film.mkv');
        $this->db()->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES (2, 1, 'plex', '1', '100', 'movie', '{$old}', '{$old}')");
    }

    /**
     * Title 3, one show under a folder two libraries share. Each library holds its title,
     * volume, entry and file rows, plus an entry row for an episode the server dropped.
     */
    private function seedTitleInTwoLibraries(): void
    {
        $old = self::OLD;
        $db = $this->db();
        $this->seedTitleChain(3, '/media/Documentary', '/media/Documentary/s01e01.mkv');
        $volumeId = (int) $db->querySingle('SELECT id FROM media_volumes WHERE media_title_id = 3');
        $entryId = (int) $db->querySingle('SELECT id FROM media_entries WHERE media_title_id = 3');
        $fileId = (int) $db->querySingle('SELECT mf.id FROM media_files mf JOIN media_items mi ON mi.id = mf.media_item_id WHERE mi.media_title_id = 3');
        foreach (['4', '5'] as $library) {
            $db->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, library_type, created_at, updated_at) VALUES (3, 1, 'plex', '{$library}', '{$library}00', 'series', '{$old}', '{$old}')");
            $db->exec("INSERT INTO mediaserver_volumes (media_volume_id, connection_id, service, remote_library_id, remote_id, created_at, updated_at) VALUES ({$volumeId}, 1, 'plex', '{$library}', '{$library}01', '{$old}', '{$old}')");
            $db->exec("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_library_id, remote_id, created_at, updated_at) VALUES ({$entryId}, 1, 'plex', '{$library}', '{$library}02', '{$old}', '{$old}')");
            $db->exec("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_library_id, remote_id, created_at, updated_at) VALUES ({$entryId}, 1, 'plex', '{$library}', '{$library}099', '{$old}', '{$old}')");
            $db->exec("INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_library_id, remote_id, remote_file_id, created_at, updated_at) VALUES ({$fileId}, 1, 'plex', '{$library}', '{$library}03', '{$library}03', '{$old}', '{$old}')");
        }
    }

    /**
     * What a clean fetch of one remote item writes: every row of its library restamped,
     * except the episode the server dropped.
     *
     * @param array{remote_id: string, library_type: string|null, remote_library_id: string|null} $item
     */
    private function restampLibrary(MediaServerSyncRun $run, int $titleId, array $item): bool
    {
        $library = (string) $item['remote_library_id'];
        foreach (['mediaserver_titles', 'mediaserver_volumes', 'mediaserver_entries', 'mediaserver_files'] as $table) {
            $this->db()->exec("UPDATE {$table} SET updated_at = '{$run->runNow}' WHERE connection_id = 1 AND remote_library_id = '{$library}' AND remote_id <> '{$library}099'");
        }

        return true;
    }

    /** The satellite rows one library holds across the four tables. */
    private function libraryRows(string $library): int
    {
        $count = 0;
        foreach (['mediaserver_titles', 'mediaserver_volumes', 'mediaserver_entries', 'mediaserver_files'] as $table) {
            $count += $this->rowCount("SELECT COUNT(*) FROM {$table} WHERE connection_id = 1 AND remote_library_id = '{$library}'");
        }

        return $count;
    }

    private function library(string $id, ?MediaKind $kind, string $location = '/media'): MediaServerLibrary
    {
        return new MediaServerLibrary(
            id: $id,
            name: 'Library ' . $id,
            label: 'Plex/Library ' . $id,
            kind: $kind,
            type: $kind === null ? 'photo' : strtolower($kind->name),
            locations: [$location],
            raw: [],
            listingState: $id === '' ? null : $this->state($id),
        );
    }

    private function state(string $id): MediaServerLibraryState
    {
        return new MediaServerLibraryState($id, 'uuid-' . $id, 'Library ' . $id, 'movie', 500, 500, 500);
    }

    /**
     * The pipeline uses the supplied connections or the default Plex fixture. The one library
     * path names connection rows 1 and 2 unless `$servedBy` says otherwise, because a path
     * that names no server is served by none.
     *
     * @param list<int> $servedBy the connection row ids `/media` names
     * @param list<Connection>|null $connections
     * @param list<array{id: int, path: string, media_type: string, title_depth: int, media_server_connection_ids: list<int>}>|null $paths
     *        library path rows that replace the one `/media` row
     * @param non-empty-list<Result<mixed>>|null $pathReads what each read of the library paths answers, in order
     */
    private function pipeline(?MetadataMergeService $merge = null, ?MediaServerUnmatchedSyncRepository $misses = null, array $servedBy = [1, 2], string $baseUrl = 'http://plex.local:32400', ?array $connections = null, ?MediaServerOwedReadRepository $owedReads = null, ?LoggerInterface $logger = null, ?array $paths = null, bool $realPause = false, ?\App\MediaServer\Repositories\MediaServerTargetRepository $targets = null, ?ConnectionReach $reach = null, ?\App\Connections\Registry\ConnectionRunWatch $runWatch = null, bool $pathsRead = true, ?array $pathReads = null): MediaServerSyncPipeline
    {
        $logger ??= self::createStub(LoggerInterface::class);
        $database = $this->mainDatabase();
        $factory = new SqliteRunnerFactory();

        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('buildConnectionBaseUrl')->willReturn($baseUrl);
        $registry->method('getEnabledConnections')->willReturn($connections ?? [$this->plex()]);

        $libraryPathCache = self::createStub(LibraryPathCache::class);
        if ($pathReads !== null) {
            // Each read of the library paths answers the next of these, and the last one after.
            $libraryPathCache->method('getAll')->willReturnCallback(static function () use (&$pathReads): Result {
                return count($pathReads) > 1 ? array_shift($pathReads) : $pathReads[0];
            });
        } else {
            $libraryPathCache->method('getAll')->willReturn($pathsRead ? Result::successWithArray($paths ?? [
                ['id' => 1, 'path' => '/media', 'media_type' => 'movie', 'title_depth' => 1, 'media_server_connection_ids' => $servedBy],
            ]) : Result::databaseFailure('no such table: library_path_media_servers'));
        }

        if ($merge === null) {
            $merge = self::createStub(MetadataMergeService::class);
            $merge->method('mergeTitles')->willReturn(Result::successWithInt(0, 'merged', LogLevel::Debug)->withCategory('test'));
        }

        $connections = new ConnectionRepository($database, $factory, $logger, $this->sweeps(), new \App\Connections\Registry\ConnectionDataClearRepository($database, $logger, $factory));

        return new MediaServerSyncPipeline(
            $registry,
            $connections,
            $libraryPathCache,
            $this->libraries(),
            $this->sweeps(),
            $targets ?? $this->largeLibraryTargets(),
            $merge,
            new ResultHandler($logger),
            $logger,
            $misses ?? $this->unmatchedSyncsStub(),
            $owedReads ?? $this->owedReadsStub(),
            self::createStub(\App\Library\Identity\MusicTagIdentityRefiner::class),
            new \App\MediaServer\Repositories\MediaServerTagRepository($database, $factory, $logger),
            $realPause ? new \App\MediaServer\MediaServerPause($connections, new ResultHandler($logger)) : self::createStub(\App\MediaServer\MediaServerPause::class),
            $reach,
            $runWatch,
        );
    }

    private function owedReadsStub(): MediaServerOwedReadRepository
    {
        $owedReads = self::createStub(MediaServerOwedReadRepository::class);
        $owedReads->method('forgetConnection')->willReturn(Result::successWithInt(0));
        $owedReads->method('answered')->willReturn(Result::successWithArray([]));

        return $owedReads;
    }

    private function unmatchedSyncsStub(): MediaServerUnmatchedSyncRepository
    {
        $misses = self::createStub(MediaServerUnmatchedSyncRepository::class);
        $misses->method('recordMiss')->willReturn(Result::successWithInt(1));
        $misses->method('clear')->willReturn(Result::successWithInt(0));

        return $misses;
    }
}
