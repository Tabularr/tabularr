<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Services;

use App\Connections\Servarr\Clients\LidarrAlbumClient;
use App\Connections\Servarr\Clients\LidarrTrackClient;
use App\Connections\Servarr\Clients\LidarrTrackFileClient;
use App\Connections\Servarr\Clients\ServarrBulkClient;
use App\Connections\Servarr\Clients\ServarrCustomFormatClient;
use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrFilesClient;
use App\Connections\Servarr\Clients\ServarrItemClient;
use App\Connections\Servarr\Clients\ServarrLookupClient;
use App\Connections\Servarr\Clients\ServarrQualityProfileClient;
use App\Connections\Servarr\Clients\ServarrTagClient;
use App\Connections\Servarr\Clients\SonarrEpisodeClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Resolution\LidarrArtistResolver;
use App\Connections\Servarr\Services\ServarrContextProcessor;
use App\Connections\Servarr\Services\ServarrRootFolderRecorder;
use App\Connections\Servarr\Services\ServarrSyncService;
use App\Connections\Servarr\Updates\ServarrOwedPathSender;
use App\Core\Cache\VersionedCache;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Progress\WorkProgressListener;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Exclusions\ScanExclusionPolicy;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Merge\DeferredMerge;
use App\Library\Merge\MetadataMergeService;
use App\Library\Scanner\ScanFence;
use App\Library\TitleNames\TitleNameRepository;
use App\MediaManager\MediaManagerSyncStats;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaManager\Repositories\MediaManagerTitleAbsenceRepository;
use App\MediaManager\Repositories\MediaManagerTitleRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Connections\ServarrSyncGraph;
use Tests\Support\Contracts\RecordedSyncDatabaseTest;
use Tests\Support\Logging\SpyLogger;

/** Verifies sync writes and verdicts through fake HTTP and temporary SQLite. */
final class ServarrSyncPersistenceTest extends RecordedSyncDatabaseTest
{
    /** @var array<array-key, mixed> */
    private array $item;
    private string $titlePath;
    private bool $removed = false;

    /** The ID in the folder name of title 1, or null for a folder without one. */
    private ?string $folderId = null;
    private bool $lookupFails = false;
    private bool $filesFail = false;
    private bool $bulkFailure = false;
    private bool $detailFailure = false;
    private bool $catalogFailure = false;
    /** @var array<array-key, mixed>|null */
    private ?array $itemResponse = null;
    private ServarrFetchFailureTracker $failures;
    /** @var list<array<string, mixed>> */
    private array $catalog = [];
    /** @var list<array<array-key, mixed>>|null */
    private ?array $fileResponse = null;
    /** @var list<string> */
    private array $exclusions = [];
    /** @var list<list<int>> */
    private array $merged = [];

    /** @return list<array{string}> */
    public static function products(): array
    {
        return [['sonarr'], ['radarr']];
    }

    /** A changed-title ledger writes each title once and reports the stored file matches. */
    #[DataProvider('products')]
    public function testQuickScopeDeduplicatesTitlesAndReportsWrittenRows(string $product): void
    {
        $service = $this->service($product);
        $this->execute('UPDATE media_titles SET title_path = \'/outside/Neighbor\' WHERE id = 2');
        $progress = self::createStub(WorkProgressListener::class);
        $advances = [];
        $progress->method('advance')->willReturnCallback(static function (int $done, int $total) use (&$advances): void {
            $advances[] = [$done, $total];
        });
        $deferred = new DeferredMerge();
        $stats = $service->syncChangedTitles(
            $product,
            [dirname($this->titlePath), $this->titlePath . '/', '', $this->titlePath],
            progress: $progress,
            deferredMerge: $deferred,
        );

        self::assertSame([1, 0, 0, 0], $this->counts($stats));
        self::assertSame([1], $stats->getUpdatedTitleIds());
        self::assertSame([1], $stats->getUpsertedFileIds());
        self::assertSame(count(self::recordedRows($product, 'files')), $stats->getFilesFetched());
        self::assertSame(1, $stats->getFilesMatched());
        self::assertSame([[0, 1], [1, 1]], $advances);
        self::assertSame([1], $deferred->titleIds());
        self::assertSame([], $this->merged);
        self::assertSame('1', $this->db->querySingle('SELECT group_concat(media_title_id) FROM mediamanager_titles'));
        self::assertSame(2, $this->db->querySingle('SELECT count(*) FROM media_titles'));
    }

    /** Identical force checks keep the update ledger empty while refreshing components. */
    #[DataProvider('products')]
    public function testForceDistinguishesUnchangedAndChangedTitleValues(string $product): void
    {
        $service = $this->service($product);
        $this->catalog = $this->catalogOfRecordedFiles($product);
        $first = $service->syncChangedTitles($product, [$this->titlePath]);
        self::assertSame([1, 0, 0, 0], $this->counts($first));
        $service->syncForceForDirectories($product, [$this->titlePath]);
        $unchanged = $service->syncForceForDirectories($product, [$this->titlePath]);
        self::assertSame([0, 1, 0, 0], $this->counts($unchanged));
        self::assertSame([], $unchanged->getUpdatedTitleIds());
        self::assertSame([1], $unchanged->getUpsertedFileIds());
        self::assertSame(['titles' => [], 'volumes' => [], 'entries' => [], 'files' => []], $unchanged->changedRows()->toArray(), 'a pass that changed nothing announces nothing');
        self::assertContains(self::fixture($product, 'item-detail')->url, $this->requests);

        $this->execute('UPDATE mediamanager_titles SET title = \'Old title\' WHERE media_title_id = 1');
        $changed = $service->syncForceForDirectories($product, [$this->titlePath]);
        self::assertSame([1, 0, 0, 0], $this->counts($changed));
        self::assertSame([1], $changed->getUpdatedTitleIds());
        self::assertSame(Cast::toString($this->item['title']), $this->db->querySingle('SELECT title FROM mediamanager_titles WHERE media_title_id = 1'));
        self::assertSame([[1], [1], [1], [1]], $this->merged);
    }

    /**
     * A title whose own fields stayed counts as changed when its media manager row or one of
     * its file rows changed, and a pass that changes neither counts it unchanged.
     */
    #[DataProvider('products')]
    public function testForceCountsAMonitoredOrFileQualityChangeAsChanged(string $product): void
    {
        $service = $this->service($product);
        $this->catalog = $this->catalogOfRecordedFiles($product);
        $service->syncChangedTitles($product, [$this->titlePath]);
        $service->syncForceForDirectories($product, [$this->titlePath]);
        self::assertSame([0, 1, 0, 0], $this->counts($service->syncForceForDirectories($product, [$this->titlePath])));

        $this->execute('UPDATE mediamanager_titles SET monitored = 0 WHERE media_title_id = 1');
        $remonitored = $service->syncForceForDirectories($product, [$this->titlePath]);
        self::assertSame([1, 0, 0, 0], $this->counts($remonitored));
        self::assertSame([1], $remonitored->getUpdatedTitleIds());
        self::assertSame(['titles' => [1], 'volumes' => [], 'entries' => [], 'files' => []], $remonitored->changedRows()->toArray());
        self::assertSame(1, $this->db->querySingle('SELECT monitored FROM mediamanager_titles WHERE media_title_id = 1'));
        self::assertSame([0, 1, 0, 0], $this->counts($service->syncForceForDirectories($product, [$this->titlePath])));

        $quality = $this->db->querySingle('SELECT quality_name FROM mediamanager_files WHERE media_file_id = 1');
        $this->execute("UPDATE mediamanager_files SET quality_name = 'SDTV' WHERE media_file_id = 1");
        $requalified = $service->syncForceForDirectories($product, [$this->titlePath]);
        self::assertSame([1, 0, 0, 0], $this->counts($requalified));
        self::assertSame([1], $requalified->getUpdatedTitleIds());
        self::assertSame(['titles' => [], 'volumes' => [], 'entries' => [], 'files' => [1]], $requalified->changedRows()->toArray(), 'a changed file announces itself and not its whole title');
        self::assertSame($quality, $this->db->querySingle('SELECT quality_name FROM mediamanager_files WHERE media_file_id = 1'));
        self::assertSame([0, 1, 0, 0], $this->counts($service->syncForceForDirectories($product, [$this->titlePath])));
    }

    /**
     * A file record that names a file this app saw leave is stale. It is counted apart from the
     * records no rescan explains, and only those raise the path mapping warning.
     */
    #[DataProvider('products')]
    public function testARecordNamingAFileThatLeftIsStaleRatherThanMismapped(string $product): void
    {
        $spy = new SpyLogger();
        $this->logger = $spy;
        $service = $this->service($product);
        $this->fileResponse = [self::recordedRows($product, 'files')[0]];
        $this->execute('UPDATE media_files SET deleted_at = :now WHERE id = 1', [':now' => '2026-10-12 00:00:00']);

        $stale = $service->syncForceForDirectories($product, [$this->titlePath]);

        self::assertSame(0, $stale->getFilesMatched());
        self::assertSame(1, $stale->getFilesStale());
        self::assertSame(1, $stale->getFilesFetched());
        self::assertSame([], self::pathMappingWarnings($spy));

        $this->execute('UPDATE media_files SET file_path = :path WHERE id = 1', [':path' => '/elsewhere/renamed.mkv']);
        $mismapped = $service->syncForceForDirectories($product, [$this->titlePath]);

        self::assertSame(0, $mismapped->getFilesStale());
        self::assertCount(1, self::pathMappingWarnings($spy));
    }

    /** @return list<string> */
    private static function pathMappingWarnings(SpyLogger $spy): array
    {
        return array_values(array_filter(
            $spy->messagesAt(LogLevel::Warning),
            static fn(string $message): bool => str_contains($message, 'path mapping'),
        ));
    }

    /** An empty quick scope makes no writes, while an empty force scope walks every title. */
    #[DataProvider('products')]
    public function testEmptyQuickAndForceScopesHaveDifferentEffects(string $product): void
    {
        $service = $this->service($product);
        $before = $this->writes();
        self::assertSame([0, 0, 0, 0], $this->counts($service->syncChangedTitles($product, ['', ' '])));
        self::assertSame([], $this->requests);
        self::assertSame($before, $this->writes());
        $stats = $service->syncForceForDirectories($product, [], preferBulkPathLookup: true);
        self::assertSame([2, 0, 0, 0], $this->counts($stats));
        self::assertSame([1, 2], $stats->getUpdatedTitleIds());
        self::assertSame('1,2', $this->db->querySingle('SELECT group_concat(media_title_id) FROM mediamanager_titles'));
    }

    /** Deferred titles and another connection type produce no remote work or probe verdict. */
    #[DataProvider('products')]
    public function testDeferredAndOtherTypeScopesStayUntouched(string $product): void
    {
        $service = $this->service($product);
        $before = $this->writes();
        $deferred = $service->syncForceForDirectories($product, [$this->titlePath], skipTitleIds: [1]);
        self::assertSame([0, 0, 1, 0], $this->counts($deferred));
        $other = $service->syncForceForDirectories($product === 'sonarr' ? 'radarr' : 'sonarr', [$this->titlePath]);
        self::assertSame([0, 0, 0, 0], $this->counts($other));
        self::assertSame([], $this->requests);
        self::assertSame([], $this->merged);
        self::assertSame($before, $this->writes());
    }

    /** A completed negative probe is removed once the title obtains a satellite row. */
    #[DataProvider('products')]
    public function testMatchedTitleDeletesOnlyItsStaleProbe(string $product): void
    {
        $service = $this->service($product);
        $this->execute('INSERT INTO mediamanager_title_absences (media_title_id, probed_at) VALUES (1, \'2000-01-01 00:00:00\'), (2, \'2000-01-01 00:00:00\')');
        $service->syncChangedTitles($product, [$this->titlePath]);

        self::assertSame('2', $this->db->querySingle('SELECT group_concat(media_title_id) FROM mediamanager_title_absences'));
        self::assertSame(2, $this->db->querySingle('SELECT count(*) FROM media_titles'));
    }

    /**
     * A manager that answers it no longer holds a title keeps the title's identity, records one
     * negative probe, and lets the title go, so none of its rows of the title stay. The
     * connection holds a second title the pass does not ask about, so the answer is not one
     * that lists none of the connection's titles.
     */
    #[DataProvider('products')]
    public function testRemoteAbsenceKeepsIdentityReleasesTheManagersRowsAndRecordsOneNegativeProbe(string $product): void
    {
        $service = $this->service($product);
        $service->syncChangedTitles($product, [$this->titlePath]);
        $this->holdTitle(2, $product);
        $this->removed = true;
        $stats = $service->syncForceForDirectories($product, [$this->titlePath], preferBulkPathLookup: true);

        self::assertSame([0, 0, 0, 0], $this->counts($stats));
        self::assertSame([$product => 1], $stats->unlisted()->byConnection(), 'The manager answered, so the title is no failure.');
        self::assertSame([], $stats->getUpdatedTitleIds());
        self::assertSame([], $stats->getUpsertedFileIds());
        self::assertSame(2, $this->db->querySingle('SELECT count(*) FROM media_titles'));
        self::assertSame('2', $this->db->querySingle('SELECT group_concat(media_title_id) FROM mediamanager_titles'));
        self::assertSame(0, $this->db->querySingle('SELECT count(*) FROM mediamanager_files'));
        self::assertSame('1', $this->db->querySingle('SELECT group_concat(media_title_id) FROM mediamanager_title_absences'));
        self::assertSame([[1], [1]], $this->merged);
    }

    /**
     * Sonarr and Radarr answer a lookup by the ID in a folder name from their metadata service, also
     * for a title they do not have. Such an answer is no match on any route: the title is recorded as
     * one the manager does not have, what it was held with moves to the released titles, the next
     * sync asks nothing more about it than it asks about a folder without an ID, and once the title
     * is back in the manager the next sync holds it.
     */
    #[DataProvider('productsAndRoutes')]
    public function testATitleItsManagerOnlyLooksUpIsLetGoAndHeldAgainOnceItIsBack(string $product, bool $preferBulkPathLookup): void
    {
        $service = $this->service($product);
        $this->folderId = '4242';
        $service->syncChangedTitles($product, [$this->titlePath]);
        $this->holdTitle(2, $product);
        $this->execute("UPDATE mediamanager_titles SET quality_profile = 'HD-1080p', monitored = 0 WHERE media_title_id = 1");
        $files = $this->db->querySingle('SELECT count(*) FROM media_files');
        $remoteId = $this->db->querySingle('SELECT remote_id FROM mediamanager_titles WHERE media_title_id = 1');
        $this->removed = true;

        $stats = $service->syncForceForDirectories($product, [$this->titlePath], preferBulkPathLookup: $preferBulkPathLookup);

        self::assertSame([[0, 0, 0, 0], [$product => 1]], [$this->counts($stats), $stats->unlisted()->byConnection()]);
        self::assertSame([1], $stats->changedRows()->titleIds(), 'The title lost its rows, so it is drawn again.');
        self::assertSame(0, $this->db->querySingle('SELECT count(*) FROM mediamanager_titles WHERE media_title_id = 1'));
        self::assertSame(
            [$product, 'HD-1080p', 0],
            array_values((array) $this->db->querySingle('SELECT service, quality_profile, monitored FROM mediamanager_released_titles WHERE media_title_id = 1', true)),
        );
        self::assertSame([2, $files], [$this->db->querySingle('SELECT count(*) FROM media_titles'), $this->db->querySingle('SELECT count(*) FROM media_files')]);
        self::assertSame('1', $this->db->querySingle('SELECT group_concat(media_title_id) FROM mediamanager_title_absences'));

        $again = $service->syncForceForDirectories($product, [$this->titlePath], preferBulkPathLookup: $preferBulkPathLookup);
        self::assertSame([], $again->changedRows()->titleIds(), 'The same answer again changes nothing.');
        self::assertSame(1, $this->db->querySingle('SELECT count(*) FROM mediamanager_released_titles'));

        $this->removed = false;
        self::assertSame([1, 0, 0, 0], $this->counts($service->syncForceForDirectories($product, [$this->titlePath], preferBulkPathLookup: $preferBulkPathLookup)));
        self::assertSame($remoteId, $this->db->querySingle('SELECT remote_id FROM mediamanager_titles WHERE media_title_id = 1'));
        self::assertSame([0, 0], [$this->db->querySingle('SELECT count(*) FROM mediamanager_released_titles'), $this->db->querySingle('SELECT count(*) FROM mediamanager_title_absences')]);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function productsAndRoutes(): iterable
    {
        foreach (['sonarr', 'radarr'] as $product) {
            yield $product . ', catalog first' => [$product, true];
            yield $product . ', lookup first' => [$product, false];
        }
    }

    /** A lookup its manager could not answer, as while its metadata service is down, keeps the title and its rows. */
    #[DataProvider('productsAndRoutes')]
    public function testALookupTheManagerCouldNotAnswerLetsNoTitleGo(string $product, bool $preferBulkPathLookup): void
    {
        $service = $this->service($product);
        $this->folderId = '4242';
        $service->syncChangedTitles($product, [$this->titlePath]);
        $this->holdTitle(2, $product);
        $this->removed = true;
        $this->lookupFails = true;

        $stats = $service->syncForceForDirectories($product, [$this->titlePath], preferBulkPathLookup: $preferBulkPathLookup);

        self::assertSame([1, []], [$stats->getFailed(), $stats->unlisted()->byConnection()]);
        self::assertSame('1,2', $this->db->querySingle('SELECT group_concat(media_title_id ORDER BY media_title_id) FROM mediamanager_titles'));
        self::assertSame([0, 0], [$this->db->querySingle('SELECT count(*) FROM mediamanager_released_titles'), $this->db->querySingle('SELECT count(*) FROM mediamanager_title_absences')]);
    }

    /**
     * An earlier version kept a row for a title the manager only looked up, with no ID of the
     * manager's own. The row is no holding: it goes with the next sync, and it neither counts as a
     * title the manager holds nor goes against one the manager keeps.
     */
    #[DataProvider('products')]
    public function testARowOfATitleOnlyLookedUpGoesWhileTheTitlesOfAnEmptyAnswerStay(string $product): void
    {
        $service = $this->service($product);
        $this->execute('INSERT INTO mediamanager_titles (media_title_id, connection_id, service, title, created_at, updated_at) VALUES (1, 1, :service, \'Looked up\', \'2000-01-01\', \'2000-01-01\')', [':service' => $product]);
        $root = dirname($this->titlePath);
        foreach ([3, 4] as $id) {
            $this->seedTrackedFile($id, $root . '/Gone ' . $id . '/gone.mkv', 'Gone ' . $id, $product === 'sonarr' ? 'series' : 'movie');
            $this->holdTitle($id, $product);
        }
        $this->removed = true;

        $service->syncForceForDirectories($product, [$root], preferBulkPathLookup: true);

        self::assertSame('3,4', $this->db->querySingle('SELECT group_concat(media_title_id ORDER BY media_title_id) FROM mediamanager_titles'));
        self::assertSame(0, $this->db->querySingle('SELECT count(*) FROM mediamanager_released_titles'));
    }

    /**
     * An answer that lists none of the titles a connection holds releases none of them, because
     * an empty catalog or a wrong path mapping answers that way, and the warning names the
     * connection and the count it kept.
     */
    #[DataProvider('products')]
    public function testAnAnswerThatListsNoneOfTheConnectionsTitlesReleasesNoneAndSaysWhy(string $product): void
    {
        $spy = new SpyLogger();
        $this->logger = $spy;
        $service = $this->service($product);
        $service->syncForceForDirectories($product, [], preferBulkPathLookup: true);
        self::assertSame('1,2', $this->db->querySingle('SELECT group_concat(media_title_id ORDER BY media_title_id) FROM mediamanager_titles'));
        $filesBefore = $this->db->querySingle('SELECT count(*) FROM mediamanager_files');
        $this->removed = true;

        $stats = $service->syncForceForDirectories($product, [], preferBulkPathLookup: true);

        self::assertSame([0, 0, 0, 0], $this->counts($stats));
        self::assertSame([[$product => 2], [$product => 2]], [$stats->unlisted()->byConnection(), $stats->unlisted()->connectionsWithoutAny()]);
        self::assertSame('1,2', $this->db->querySingle('SELECT group_concat(media_title_id ORDER BY media_title_id) FROM mediamanager_titles'));
        self::assertSame($filesBefore, $this->db->querySingle('SELECT count(*) FROM mediamanager_files'));
        $titles = $product === 'sonarr' ? '2 series' : '2 movies';
        self::assertContains(
            $product . ' listed none of the ' . $titles . ' Tabularr holds for it, so Tabularr kept all of them as managed by ' . $product
            . '. Check ' . SettingsPath::Connections->then('Path Mappings') . '.',
            $spy->messagesAt(LogLevel::Warning),
        );
    }

    /**
     * 519 26: the one title of a connection that holds one title is released when the app's
     * complete answer no longer lists it, as an app whose one series a person deleted answers, and
     * no warning says it was kept.
     */
    #[DataProvider('products')]
    public function testTheOneTitleOfAConnectionIsReleasedWhenTheCompleteAnswerNoLongerListsIt(string $product): void
    {
        $spy = new SpyLogger();
        $this->logger = $spy;
        $service = $this->service($product);
        $service->syncChangedTitles($product, [$this->titlePath]);
        $this->removed = true;

        $service->syncForceForDirectories($product, [$this->titlePath], preferBulkPathLookup: true);

        self::assertSame(0, $this->db->querySingle('SELECT count(*) FROM mediamanager_titles WHERE media_title_id = 1'));
        self::assertSame([], array_values(array_filter($spy->messagesAt(LogLevel::Warning), static fn(string $line): bool => str_contains($line, 'kept'))));
    }

    /**
     * 519 26: a pass whose answer from a connection held a failure releases none of its titles,
     * because a partial answer may leave out a title the app holds. Here the stored ID of one title
     * goes unanswered while the catalog lists no title, which would release the other.
     */
    #[DataProvider('products')]
    public function testAPartialAnswerReleasesNoTitle(string $product): void
    {
        $service = $this->service($product);
        $service->syncChangedTitles($product, [$this->titlePath]);
        $this->holdTitle(2, $product);
        $this->removed = true;
        $this->detailFailure = true;

        $stats = $service->syncForceForDirectories($product, [dirname($this->titlePath), dirname(Cast::toString(self::recordedRows($product, 'bulk-catalog')[1]['path']))]);

        self::assertGreaterThan(0, $this->failures->count(), 'The stored ID of title 1 went unanswered.');
        self::assertSame([1, 1], [$stats->getFailed(), $stats->unlisted()->total()], 'The title that went unanswered failed, and the other is one the manager answered that it does not have.');
        self::assertSame([], $stats->unlisted()->connectionsWithoutAny(), 'An answer in part says nothing of every title.');
        self::assertSame('1,2', $this->db->querySingle('SELECT group_concat(media_title_id ORDER BY media_title_id) FROM mediamanager_titles'));
    }

    /**
     * 519 26: a sync whose answer matched none of ten or more titles and kept every title the
     * connection holds logs one warning, the one that names the libraries and the path mappings,
     * and not a second that it kept them.
     */
    #[DataProvider('products')]
    public function testASyncThatKeepsEveryTitleLogsOneWarning(string $product): void
    {
        $spy = new SpyLogger();
        $this->logger = $spy;
        $service = $this->service($product);
        $kind = $product === 'sonarr' ? 'series' : 'movie';
        $root = dirname($this->titlePath);
        foreach (range(3, 12) as $id) {
            $this->seedTrackedFile($id, $root . '/Gone ' . $id . '/gone.mkv', 'Gone ' . $id, $kind);
            $this->holdTitle($id, $product);
        }
        $this->removed = true;

        $service->syncForceForDirectories($product, [$root], preferBulkPathLookup: true);

        self::assertSame(10, $this->db->querySingle('SELECT count(*) FROM mediamanager_titles'), 'Every title stays.');
        $warnings = $spy->messagesAt(LogLevel::Warning);
        self::assertCount(1, $warnings, implode("\n", $warnings));
        self::assertStringContainsString('matched none of the', $warnings[0]);
    }

    /**
     * The releases of one pass commit together, so a delete that fails partway through the second
     * title rolls back the first title's release and the second title's earlier deletes.
     */
    #[DataProvider('products')]
    public function testAFailedDeleteRollsBackEveryReleaseOfThePass(string $product): void
    {
        $service = $this->service($product);
        $service->syncForceForDirectories($product, [], preferBulkPathLookup: true);
        $this->seedTrackedFile(3, '/elsewhere/Third/third.mkv', 'Third', $product === 'sonarr' ? 'series' : 'movie');
        $this->holdTitle(3, $product);
        $neighborPath = Cast::toString($this->db->querySingle('SELECT title_path FROM media_titles WHERE id = 2'));
        $titlesBefore = $this->db->querySingle('SELECT group_concat(media_title_id ORDER BY media_title_id) FROM mediamanager_titles');
        $filesBefore = $this->db->querySingle('SELECT group_concat(media_file_id ORDER BY media_file_id) FROM mediamanager_files');
        self::assertSame('1,2,3', $titlesBefore);
        $this->execute('CREATE TEMP TRIGGER refuse_second_release BEFORE DELETE ON main.mediamanager_titles WHEN old.media_title_id = 2 BEGIN SELECT RAISE(ABORT, \'refused\'); END');
        $this->removed = true;

        $service->syncForceForDirectories($product, [$this->titlePath, $neighborPath], preferBulkPathLookup: true);

        self::assertSame($titlesBefore, $this->db->querySingle('SELECT group_concat(media_title_id ORDER BY media_title_id) FROM mediamanager_titles'));
        self::assertSame($filesBefore, $this->db->querySingle('SELECT group_concat(media_file_id ORDER BY media_file_id) FROM mediamanager_files'));
    }

    /** Gives connection 1 a row of the title, as a sync that matched it writes one. */
    private function holdTitle(int $titleId, string $product): void
    {
        $this->execute(
            'INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, created_at, updated_at) VALUES (:id, 1, :service, :remote, \'2000-01-01 00:00:00\', \'2000-01-01 00:00:00\')',
            [':id' => $titleId, ':service' => $product, ':remote' => 9000 + $titleId],
        );
    }

    /** A failed lookup leaves the title unprobed so recovery can retry it. */
    #[DataProvider('products')]
    public function testFailedConnectionCountsTheTitleWithoutRecordingAbsence(string $product): void
    {
        $service = $this->service($product);
        $this->bulkFailure = true;
        $stats = $service->syncForceForDirectories($product, [$this->titlePath], preferBulkPathLookup: true);

        self::assertSame([0, 0, 0, 1], $this->counts($stats));
        self::assertSame(1, $this->failures->count());
        self::assertSame(0, $this->db->querySingle('SELECT count(*) FROM mediamanager_title_absences'));
        self::assertSame(0, $this->db->querySingle('SELECT count(*) FROM mediamanager_titles'));
        self::assertSame([], $this->merged);
        $this->bulkFailure = false;
        self::assertSame([1, 0, 0, 0], $this->counts($service->syncChangedTitles($product, [$this->titlePath])));
    }

    /** A failed component page withdraws freshness and a later quick sync fills the gap. */
    #[DataProvider('products')]
    public function testFailedFilePageStaysRetryableAcrossRuns(string $product): void
    {
        $service = $this->service($product);
        $this->filesFail = true;
        $partial = $service->syncChangedTitles($product, [$this->titlePath]);
        self::assertSame([1, 0, 0, 0], $this->counts($partial));
        self::assertSame([], $partial->getUpsertedFileIds());
        self::assertSame(1, $this->failures->count());
        self::assertNull($this->db->querySingle('SELECT remote_updated_at FROM mediamanager_titles WHERE media_title_id = 1'));
        self::assertSame(0, $this->db->querySingle('SELECT count(*) FROM mediamanager_files'));
        $this->filesFail = false;
        $retried = $service->syncChangedTitles($product, [$this->titlePath]);

        self::assertSame([1, 0, 0, 0], $this->counts($retried));
        self::assertSame(1, $this->failures->count());
        self::assertNotNull($this->db->querySingle('SELECT remote_updated_at FROM mediamanager_titles WHERE media_title_id = 1'));
        self::assertSame(1, $this->db->querySingle('SELECT count(*) FROM mediamanager_files'));
    }

    /** File rows store provider values and ignore remote files without a local match. */
    #[DataProvider('products')]
    public function testFileRowsStoreLanguagesFormatsAndReleaseFields(string $product): void
    {
        $service = $this->service($product);
        $file = self::recordedRows($product, 'files')[0];
        $file['edition'] = 'Extended';
        $this->fileResponse = [$file];
        $stats = $service->syncChangedTitles($product, [$this->titlePath]);
        $row = $this->db->querySingle('SELECT * FROM mediamanager_files WHERE media_file_id = 1', true);
        self::assertIsArray($row);
        self::assertSame((string) Cast::toInt($file['id']), $row['remote_file_id']);
        self::assertSame(['English'], json_decode(Cast::toString($row['languages_json']), true, flags: JSON_THROW_ON_ERROR));
        self::assertSame(Cast::toString($file['releaseGroup']), $row['release_group']);
        self::assertSame($product === 'sonarr' ? 'WEBDL-1080p' : 'Bluray-1080p', $row['quality_name']);
        self::assertSame($product === 'sonarr' ? 'web' : 'bluray', $row['quality_source']);
        self::assertSame(1080, $row['quality_resolution']);
        self::assertSame('Extended', $row['edition']);
        self::assertSame(Cast::toInt($file['customFormatScore']), $row['custom_format_score']);
        self::assertSame([1], $stats->getUpsertedFileIds());
        self::assertIsArray($file['customFormats']);
        self::assertSame(count($file['customFormats']), $this->db->querySingle('SELECT count(*) FROM mediamanager_file_custom_formats'));
    }

    /** Enrichment exclusions prevent file decoration while the title still syncs. */
    #[DataProvider('products')]
    public function testSuppressedFilesAreNeitherCountedNorWritten(string $product): void
    {
        $service = $this->service($product);
        $this->exclusions = [$this->titlePath . '/*'];
        $stats = $service->syncChangedTitles($product, [$this->titlePath]);

        self::assertSame([1, 0, 0, 0], $this->counts($stats));
        self::assertSame(0, $stats->getFilesFetched());
        self::assertSame([], $stats->getUpsertedFileIds());
        self::assertSame(0, $this->db->querySingle('SELECT count(*) FROM mediamanager_files'));
    }

    /** A complete catalog trims names and deletes only omitted ids from its connection. */
    public function testCatalogPrunesOnlyItsConnectionAndKeepsRenameFlags(): void
    {
        $service = $this->service('radarr');
        $this->seedCatalogs();
        $this->fileResponse = [];
        $this->catalog = [
            ['id' => 1, 'name' => '  Kept  ', 'includeCustomFormatWhenRenaming' => true],
            ['id' => 3, 'name' => 'New', 'includeCustomFormatWhenRenaming' => false],
            ['id' => 0, 'name' => 'Invalid'], ['name' => 'Missing id'],
            ['id' => 4, 'name' => '  '],
        ];
        $service->syncChangedTitles('radarr', [$this->titlePath]);

        self::assertSame('1,3', $this->db->querySingle('SELECT group_concat(remote_id) FROM mediamanager_custom_formats WHERE connection_id = 1'));
        self::assertSame('Kept', $this->db->querySingle('SELECT name FROM mediamanager_custom_formats WHERE connection_id = 1 AND remote_id = 1'));
        self::assertSame(1, $this->db->querySingle('SELECT include_when_renaming FROM mediamanager_custom_formats WHERE connection_id = 1 AND remote_id = 1'));
        self::assertSame(0, $this->db->querySingle('SELECT include_when_renaming FROM mediamanager_custom_formats WHERE connection_id = 1 AND remote_id = 3'));
        self::assertSame('Other', $this->db->querySingle('SELECT name FROM mediamanager_custom_formats WHERE connection_id = 2'));
    }

    /** Failure preserves the catalog, while a successful empty response deletes its definitions. */
    public function testFailedAndEmptyCatalogsHaveDifferentDeletionEffects(): void
    {
        $service = $this->service('radarr');
        $this->seedCatalogs();
        $this->fileResponse = [];
        $this->catalogFailure = true;
        $service->syncChangedTitles('radarr', [$this->titlePath]);
        self::assertSame(3, $this->db->querySingle('SELECT count(*) FROM mediamanager_custom_formats'));

        $this->catalogFailure = false;
        $service->syncForceForDirectories('radarr', [$this->titlePath]);
        self::assertSame(0, $this->db->querySingle('SELECT count(*) FROM mediamanager_custom_formats WHERE connection_id = 1'));
        self::assertSame('Other', $this->db->querySingle('SELECT name FROM mediamanager_custom_formats WHERE connection_id = 2'));
    }

    /**
     * A quick retry of every library uses the bulk catalog even when the incomplete row holds a
     * remote id. A quick retry of one folder downloads no catalog, as a scan over selected paths
     * does not, so it leaves the row as it was for the next scan of its library.
     */
    #[DataProvider('products')]
    public function testQuickRetryDoesNotUseTheForceTargetedLookup(string $product): void
    {
        $service = $this->service($product);
        $service->syncChangedTitles($product, [$this->titlePath]);
        $this->execute('UPDATE mediamanager_titles SET remote_updated_at = NULL WHERE media_title_id = 1');
        $this->requests = [];
        $stats = $service->syncQuick($product, $this->titlePath);

        self::assertSame([0, 0, 0, 0], $this->counts($stats));
        self::assertNotContains(self::fixture($product, 'bulk-catalog')->url, $this->requests);
        self::assertNull($this->db->querySingle('SELECT remote_updated_at FROM mediamanager_titles WHERE media_title_id = 1'));

        $service->syncQuick($product);

        self::assertNotNull($this->db->querySingle('SELECT remote_updated_at FROM mediamanager_titles WHERE media_title_id = 1'));
        self::assertContains(self::fixture($product, 'bulk-catalog')->url, $this->requests);
        self::assertNotContains(self::fixture($product, 'item-detail')->url, $this->requests);
        self::assertSame(1, $this->db->querySingle('SELECT count(*) FROM mediamanager_titles WHERE media_title_id = 1'));
    }

    /** A scoped force pass fetches the title holding a remote id by it, and sends only its neighbor to the catalog. */
    #[DataProvider('products')]
    public function testForceFetchesTheStoredIdAndSendsOnlyTheNewTitleToTheCatalog(string $product): void
    {
        $service = $this->service($product);
        $service->syncChangedTitles($product, [$this->titlePath]);
        $this->requests = [];
        $stats = $service->syncForceForDirectories($product, ['/fixtures/media']);

        self::assertSame(2, $stats->getUpdated() + $stats->getUnchanged());
        self::assertContains(self::fixture($product, 'bulk-catalog')->url, $this->requests);
        self::assertContains(self::fixture($product, 'item-detail')->url, $this->requests);
        self::assertSame(2, $this->db->querySingle('SELECT count(*) FROM mediamanager_titles'));
    }

    /** An owed read writes the owed title, retires its debt and leaves a neighbor's probe alone. */
    #[DataProvider('products')]
    public function testAnOwedReadWritesTheOwedTitleRetiresItsDebtAndLeavesANeighborAlone(string $product): void
    {
        $service = $this->service($product);
        $this->execute('INSERT INTO mediamanager_title_absences (media_title_id, probed_at) VALUES (2, \'2000-01-01 00:00:00\')');
        $this->oweReads([$this->titlePath]);
        $stats = $service->syncOwedTitles($product, ScanFence::everyLibrary());

        self::assertSame([1, 0, 0, 0], $this->counts($stats));
        self::assertSame([1], $stats->getUpdatedTitleIds());
        self::assertSame('1', $this->db->querySingle('SELECT group_concat(media_title_id) FROM mediamanager_titles'));
        self::assertSame('2', $this->db->querySingle('SELECT group_concat(media_title_id) FROM mediamanager_title_absences'));
        self::assertSame(0, $this->db->querySingle("SELECT count(*) FROM scan_owed_work_items WHERE reason = 'media-manager-read'"), 'the answered read retires the debt');
        $before = $this->writes();
        $this->requests = [];
        $service->syncOwedTitles($product, ScanFence::everyLibrary());
        self::assertSame([], $this->requests);
        self::assertSame($before, $this->writes());
    }

    /** Sonarr episode metadata follows canonical season and episode ordinals. */
    public function testSonarrEpisodesPersistEveryRecordedField(): void
    {
        $this->service('sonarr')->syncChangedTitles('sonarr', [$this->titlePath]);
        $episodes = self::recordedRows('sonarr', 'episodes');
        $rows = $this->db->query('SELECT s.*, (SELECT value FROM shared_strings WHERE id = s.summary_id) AS summary, v.number AS season, e.number AS episode FROM mediamanager_entries s JOIN media_entries e ON e.id = s.media_entry_id JOIN media_volumes v ON v.id = e.media_volume_id ORDER BY CAST(s.remote_id AS INTEGER)');
        self::assertNotFalse($rows);
        foreach ($episodes as $episode) {
            $row = $rows->fetchArray(SQLITE3_ASSOC);
            self::assertIsArray($row);
            self::assertSame(Cast::toString($episode['id']), $row['remote_id']);
            self::assertSame(Cast::toInt($episode['seasonNumber']), $row['season']);
            self::assertSame(Cast::toInt($episode['episodeNumber']), $row['episode']);
            self::assertSame(Cast::toString($episode['title']), $row['title']);
            self::assertSame(Cast::toFloat($episode['runtime']) * 60.0, $row['duration']);
            // The broadcast day, not the UTC day of `airDateUtc`.
            self::assertSame($episode['airDate'] ?? null, $row['release_date']);
            self::assertSame(Cast::toBool($episode['monitored']) ? 1 : 0, $row['monitored']);
            self::assertSame($episode['absoluteEpisodeNumber'] ?? null, $row['absolute_number']);
            self::assertSame(Cast::toString($episode['overview']), $row['summary']);
        }
        self::assertFalse($rows->fetchArray(SQLITE3_ASSOC));
        $rows->finalize();
    }

    /** A changed episode or season reaches the rows that show it, and not every row of its series. */
    public function testAChangedEpisodeOrSeasonIsRecordedAtItsOwnLevel(): void
    {
        $service = $this->service('sonarr');
        $this->catalog = $this->catalogOfRecordedFiles('sonarr');
        $service->syncChangedTitles('sonarr', [$this->titlePath]);
        $service->syncForceForDirectories('sonarr', [$this->titlePath]);
        $entryId = $this->db->querySingle('SELECT media_entry_id FROM mediamanager_entries ORDER BY media_entry_id LIMIT 1');
        $volumeId = $this->db->querySingle('SELECT media_volume_id FROM mediamanager_volumes ORDER BY media_volume_id LIMIT 1');
        $this->execute("UPDATE mediamanager_entries SET title = 'Old name' WHERE media_entry_id = " . Cast::toInt($entryId));
        $this->execute('UPDATE mediamanager_volumes SET monitored = 1 - monitored WHERE media_volume_id = ' . Cast::toInt($volumeId));

        $changed = $service->syncForceForDirectories('sonarr', [$this->titlePath])->changedRows()->toArray();

        self::assertSame(['titles' => [], 'volumes' => [$volumeId], 'entries' => [$entryId], 'files' => []], $changed);
    }

    /** A custom format renamed in the media manager shows on every file that carries it, whose row holds ids. */
    #[DataProvider('products')]
    public function testARenamedCustomFormatIsAChangeOfTheFilesThatCarryIt(string $product): void
    {
        $service = $this->service($product);
        $this->catalog = $this->catalogOfRecordedFiles($product);
        $service->syncChangedTitles($product, [$this->titlePath]);
        $service->syncForceForDirectories($product, [$this->titlePath]);
        $carried = $this->db->querySingle('SELECT mediamanager_custom_format_id FROM mediamanager_file_custom_formats LIMIT 1');
        self::assertNotNull($carried, 'The recorded file carries a custom format.');
        $this->execute("UPDATE mediamanager_custom_formats SET name = 'Old name' WHERE id = " . Cast::toInt($carried));

        self::assertSame([1], $service->syncForceForDirectories($product, [$this->titlePath])->changedRows()->fileIds());
        self::assertSame([], $service->syncForceForDirectories($product, [$this->titlePath])->changedRows()->fileIds());
    }

    /** Creates stale definitions for the active connection and a separate connection. */
    private function seedCatalogs(): void
    {
        $this->execute('INSERT INTO connections (id, config_key, name, type) VALUES (2, \'other\', \'Other\', \'radarr\')');
        $this->execute('INSERT INTO mediamanager_custom_formats (connection_id, remote_id, name) VALUES (1, 1, \'Old\'), (1, 2, \'Deleted\'), (2, 2, \'Other\')');
    }

    /** A suppressed file does not prevent a later eligible file from being decorated. */
    public function testSuppressedFileDoesNotEndTheFileWalk(): void
    {
        $service = $this->service('radarr');
        $file = self::recordedRows('radarr', 'files')[0];
        $excluded = $file;
        $excluded['path'] = $this->titlePath . '/excluded.mkv';
        $this->fileResponse = [$excluded, $file];
        $this->exclusions = [Cast::toString($excluded['path'])];
        $stats = $service->syncChangedTitles('radarr', [$this->titlePath]);

        self::assertSame(1, $stats->getFilesFetched());
        self::assertSame([1], $stats->getUpsertedFileIds());
        self::assertSame(1, $this->db->querySingle('SELECT count(*) FROM mediamanager_files'));
    }

    /** A remote file without a local path match is counted as fetched and creates no identity. */
    public function testUnmatchedFileDoesNotPreventALaterMatch(): void
    {
        $service = $this->service('radarr');
        $file = self::recordedRows('radarr', 'files')[0];
        $unmatched = $file;
        $unmatched['path'] = $this->titlePath . '/untracked.mkv';
        $this->fileResponse = [$unmatched, $file];
        $stats = $service->syncChangedTitles('radarr', [$this->titlePath]);

        self::assertSame(2, $stats->getFilesFetched());
        self::assertSame([1], $stats->getUpsertedFileIds());
        self::assertSame(2, $this->db->querySingle('SELECT count(*) FROM media_files'));
        self::assertSame(1, $this->db->querySingle('SELECT count(*) FROM mediamanager_files'));
    }

    /** Missing release metadata stores null scalars and empty language and format lists. */
    public function testFileWithoutReleaseMetadataStoresNullsAndEmptyLists(): void
    {
        $service = $this->service('radarr');
        $file = self::recordedRows('radarr', 'files')[0];
        $file['quality'] = [];
        $file['languages'] = [];
        $file['customFormats'] = [];
        $file['releaseGroup'] = '';
        $file['edition'] = '';
        $file['dateAdded'] = '';
        $this->fileResponse = [$file];
        $service->syncChangedTitles('radarr', [$this->titlePath]);
        $row = $this->db->querySingle('SELECT * FROM mediamanager_files WHERE media_file_id = 1', true);
        self::assertIsArray($row);

        foreach (['release_group', 'quality_name', 'quality_source', 'quality_resolution', 'edition', 'remote_added_at'] as $field) {
            self::assertNull($row[$field], $field);
        }
        self::assertSame([], json_decode(Cast::toString($row['languages_json']), true, flags: JSON_THROW_ON_ERROR));
        self::assertSame(0, $this->db->querySingle('SELECT count(*) FROM mediamanager_file_custom_formats'));
    }

    /**
     * A Sonarr series read whole deletes the file row of a file Sonarr no longer lists while the
     * file stays on disk, so the file counts as one Sonarr does not manage again. The file, its item, and the series' identity chain stay, and the title counts
     * as changed, so the merge after the sync matches it again.
     */
    public function testAWholeSonarrReadDropsTheRowOfAFileSonarrNoLongerLists(): void
    {
        $service = $this->service('sonarr');
        $service->syncChangedTitles('sonarr', [$this->titlePath]);
        $this->seedDroppedFile();
        $chain = $this->identityChain();

        $stats = $service->syncChangedTitles('sonarr', [$this->titlePath]);

        self::assertSame([1], $this->fileRowIds(), 'The listed file keeps its row and the dropped one loses it.');
        self::assertSame($chain, $this->identityChain());
        self::assertContains(1, $stats->getUpdatedTitleIds());

        $this->execute("INSERT INTO mediamanager_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at) VALUES (3, 1, 'sonarr', '99', '2000-01-01', '2000-01-01')");
        $this->fileResponse = [];
        $this->service('sonarr', seeded: true)->syncChangedTitles('sonarr', [$this->titlePath]);
        self::assertSame([], $this->fileRowIds(), 'Sonarr lists no file of the series, so no row stays.');
        self::assertSame($chain, $this->identityChain());
    }

    /**
     * A files read that failed deletes no file row, and neither does a read with a file a library
     * exclusion keeps from being looked up, because the list of the files Sonarr listed may lack it.
     */
    public function testAFailedOrPartFilesReadDropsNoFileRow(): void
    {
        $service = $this->service('sonarr');
        $this->seedDroppedFile();
        $this->filesFail = true;
        $service->syncChangedTitles('sonarr', [$this->titlePath]);
        self::assertSame([3], $this->fileRowIds());

        $this->filesFail = false;
        $this->exclusions = [$this->titlePath . '/*'];
        $this->service('sonarr', seeded: true)->syncChangedTitles('sonarr', [$this->titlePath]);
        self::assertSame([3], $this->fileRowIds());
    }

    /**
     * A file Sonarr lists at a path Tabularr has not seen yet, as after Sonarr renamed or moved it
     * and before the next library scan, may be a file that has a row under its old path, so the read
     * deletes no file row: Sonarr still lists that file, and dropping its row would match it by its
     * old file name until the scan and the next sync put the row back.
     */
    public function testAFileSonarrListsAtAPathTabularrHasNotSeenDropsNoFileRow(): void
    {
        $service = $this->service('sonarr');
        $service->syncChangedTitles('sonarr', [$this->titlePath]);
        self::assertSame([1], $this->fileRowIds());
        $renamed = self::recordedRows('sonarr', 'files')[0];
        $renamed['path'] = $this->titlePath . '/Renamed by Sonarr.mkv';
        $renamed['relativePath'] = 'Renamed by Sonarr.mkv';
        $this->fileResponse = [$renamed];

        $this->service('sonarr', seeded: true)->syncChangedTitles('sonarr', [$this->titlePath]);

        self::assertSame([1], $this->fileRowIds(), 'Sonarr still lists the file, under the path it renamed it to.');
    }

    /** Radarr's file rows are left as they were, because the rule is Sonarr's. */
    public function testARadarrReadDropsNoFileRow(): void
    {
        $service = $this->service('radarr');
        $this->seedDroppedFile('radarr');
        $service->syncChangedTitles('radarr', [$this->titlePath]);
        self::assertSame([1, 3], $this->fileRowIds());
    }

    /** A second file of title 1 with a file row of the connection, which the recorded files do not list. */
    private function seedDroppedFile(string $service = 'sonarr'): void
    {
        $this->execute("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (3, 1, '2000-01-01 00:00:00', '2000-01-01 00:00:00')");
        $this->execute("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (3, 3, :path, 'Dropped.mkv', 'mkv', 1, 1, '2000-01-01 00:00:00')", [':path' => $this->titlePath . '/Dropped.mkv']);
        $this->execute("INSERT INTO mediamanager_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at) VALUES (3, 1, :service, '99', '2000-01-01', '2000-01-01')", [':service' => $service]);
    }

    /**
     * @return list<int> The media file ids that have a file row, in order.
     * @phpstan-impure
     */
    private function fileRowIds(): array
    {
        $ids = [];
        $result = $this->db->query('SELECT media_file_id FROM mediamanager_files ORDER BY media_file_id');
        if ($result === false) {
            self::fail($this->db->lastErrorMsg());
        }
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $ids[] = Cast::toInt($row[0]);
        }

        return $ids;
    }

    /** @return array<string, int> The rows of each table of the identity chain and of the files. */
    private function identityChain(): array
    {
        $counts = [];
        foreach (['media_titles', 'media_volumes', 'media_entries', 'media_items', 'media_files'] as $table) {
            $counts[$table] = Cast::toInt($this->db->querySingle('SELECT count(*) FROM ' . $table));
        }

        return $counts;
    }

    /** A successful empty file response keeps the title fresh without inventing matches. */
    public function testEmptyFilePageKeepsItsFreshnessStamp(): void
    {
        $service = $this->service('radarr');
        $this->fileResponse = [];
        $stats = $service->syncChangedTitles('radarr', [$this->titlePath]);

        self::assertSame(0, $this->failures->count());
        self::assertSame(0, $stats->getFilesFetched());
        self::assertSame([], $stats->getUpsertedFileIds());
        self::assertNotNull($this->db->querySingle('SELECT remote_updated_at FROM mediamanager_titles WHERE media_title_id = 1'));
    }

    /** Failed targeted and bulk lookups preserve decoration and count one failed title. */
    #[DataProvider('products')]
    public function testFailedTargetedLookupDoesNotRecordAbsence(string $product): void
    {
        $service = $this->service($product);
        $service->syncChangedTitles($product, [$this->titlePath]);
        $this->detailFailure = true;
        $this->bulkFailure = true;
        $this->requests = [];
        $stats = $service->syncForceForDirectories($product, [$this->titlePath]);

        self::assertSame([0, 0, 0, 1], $this->counts($stats));
        self::assertSame(2, $this->failures->count());
        self::assertContains(self::fixture($product, 'item-detail')->url, $this->requests);
        self::assertContains(self::fixture($product, 'bulk-catalog')->url, $this->requests);
        self::assertSame(0, $this->db->querySingle('SELECT count(*) FROM mediamanager_title_absences'));
        self::assertSame(1, $this->db->querySingle('SELECT count(*) FROM mediamanager_titles'));
        self::assertSame(1, $this->db->querySingle('SELECT count(*) FROM mediamanager_files'));
        self::assertSame([[1]], $this->merged);
    }

    /** A successful bulk fallback reports an unchanged title and one failed request. */
    #[DataProvider('products')]
    public function testFailedTargetedLookupCanRecoverThroughBulk(string $product): void
    {
        $service = $this->service($product);
        $this->catalog = $this->catalogOfRecordedFiles($product);
        $this->itemResponse = self::recordedRows($product, 'bulk-catalog')[0];
        $service->syncChangedTitles($product, [$this->titlePath]);
        $this->itemResponse = null;
        $this->detailFailure = true;
        $this->requests = [];
        $stats = $service->syncForceForDirectories($product, [$this->titlePath]);

        self::assertSame([0, 1, 0, 0], $this->counts($stats));
        self::assertSame(1, $this->failures->count());
        self::assertContains(self::fixture($product, 'item-detail')->url, $this->requests);
        self::assertContains(self::fixture($product, 'bulk-catalog')->url, $this->requests);
        self::assertSame([1], $stats->getUpsertedFileIds());
        self::assertNotNull($this->db->querySingle('SELECT remote_updated_at FROM mediamanager_titles WHERE media_title_id = 1'));
        self::assertSame(0, $this->db->querySingle('SELECT count(*) FROM mediamanager_title_absences'));
    }

    /** Season flags persist independently of episode presence and allow an unknown flag. */
    public function testSeasonWritesIncludeEmptyAndUnmonitoredSeasons(): void
    {
        $service = $this->service('sonarr');
        $service->syncChangedTitles('sonarr', [$this->titlePath]);
        $this->itemResponse = array_replace($this->item, ['seasons' => [
            ['seasonNumber' => 1, 'monitored' => false],
            ['seasonNumber' => 8, 'monitored' => true],
            ['seasonNumber' => 9],
            [],
        ]]);
        $service->syncForceForDirectories('sonarr', [$this->titlePath]);

        self::assertSame(0, $this->db->querySingle('SELECT s.monitored FROM mediamanager_volumes s JOIN media_volumes v ON v.id = s.media_volume_id WHERE v.number = 1'));
        self::assertSame(1, $this->db->querySingle('SELECT s.monitored FROM mediamanager_volumes s JOIN media_volumes v ON v.id = s.media_volume_id WHERE v.number = 8'));
        self::assertNull($this->db->querySingle('SELECT s.monitored FROM mediamanager_volumes s JOIN media_volumes v ON v.id = s.media_volume_id WHERE v.number = 9'));
        self::assertSame(0, $this->db->querySingle('SELECT count(*) FROM media_entries e JOIN media_volumes v ON v.id = e.media_volume_id WHERE v.number IN (8, 9)'));
    }

    /** A season keeps its number and Sonarr's figures of it, which an empty season answers with zeros. */
    public function testASeasonKeepsSonarrsFiguresOfIt(): void
    {
        $service = $this->service('sonarr');
        $service->syncChangedTitles('sonarr', [$this->titlePath]);
        $this->itemResponse = array_replace($this->item, ['seasons' => [
            ['seasonNumber' => 1, 'monitored' => true, 'statistics' => ['episodeFileCount' => 3, 'totalEpisodeCount' => 10, 'sizeOnDisk' => 4_000_000_000]],
            ['seasonNumber' => 8, 'monitored' => true, 'statistics' => ['episodeFileCount' => 0, 'totalEpisodeCount' => 0, 'sizeOnDisk' => 0]],
            ['seasonNumber' => 9],
        ]]);
        $service->syncForceForDirectories('sonarr', [$this->titlePath]);

        $rows = [];
        $result = $this->db->query('SELECT v.number, s.volume_number, s.episode_file_count, s.total_episode_count, s.size_on_disk FROM mediamanager_volumes s JOIN media_volumes v ON v.id = s.media_volume_id WHERE v.number IN (1, 8, 9) ORDER BY v.number');
        while ($result !== false && ($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $rows[] = $row;
        }
        self::assertSame([[1, 1, 3, 10, 4_000_000_000], [8, 8, 0, 0, 0], [9, 9, null, null, null]], $rows);
    }

    /** Title writes retain provider metadata and normalize lists, ratings, and timestamps. */
    #[DataProvider('products')]
    public function testTitleWritesStoreMetadataAndNormalizedValues(string $product): void
    {
        $service = $this->service($product);
        $service->syncChangedTitles($product, [$this->titlePath]);
        $this->itemResponse = array_replace($this->item, [
            'title' => 'Stored title', 'sortTitle' => 'Ordered title', 'originalTitle' => 'Original title',
            'titleSlug' => 'stored-title', 'status' => 'ended', 'year' => 1984,
            'originalLanguage' => ['name' => 'Japanese'], 'runtime' => 7,
            'tvdbId' => 456, 'tmdbId' => 789, 'imdbId' => 'tt0000001', 'tvMazeId' => 123,
            'certification' => 'PG', 'genres' => [' Drama ', 'Action', 'Drama', ''],
            'tags' => [2, 2, 1, 0, -1], 'studio' => 'Studio', 'network' => 'Network',
            'overview' => 'Summary', 'monitored' => false, 'added' => '2020-01-02T03:04:05+02:00',
            'firstAired' => '2001-02-03T00:00:00Z', 'inCinemas' => '2001-02-03T00:00:00Z',
            'releaseDate' => '2002-04-05T00:00:00Z',
            'collection' => ['title' => 'The Films', 'tmdbId' => 8],
            'ratings' => ['value' => 8.5, 'imdb' => ['value' => 7.5], 'tmdb' => ['value' => 6.5],
                'metacritic' => ['value' => 63], 'rottenTomatoes' => ['value' => 83], 'trakt' => ['value' => 4.5]],
        ]);
        $stats = $service->syncForceForDirectories($product, [$this->titlePath]);
        self::assertSame([1, 0, 0, 0], $this->counts($stats));
        $row = $this->db->querySingle('SELECT s.*, (SELECT value FROM shared_strings WHERE id = s.summary_id) AS summary FROM mediamanager_titles s WHERE media_title_id = 1', true);
        self::assertIsArray($row);
        foreach ([
            'title' => 'Stored title', 'title_sort' => 'Ordered title', 'original_title' => 'Original title',
            'collection' => 'The Films',
            'slug' => 'stored-title', 'status' => 'ended', 'year' => 1984, 'duration' => 420.0,
            'tvdb_id' => 456, 'tmdb_id' => 789, 'imdb_id' => 'tt0000001', 'tvmaze_id' => 123,
            'certification' => 'PG', 'studio' => 'Studio', 'original_language' => 'Japanese',
            'summary' => 'Summary', 'monitored' => 0, 'release_date' => '2001-02-03',
            'home_release_date' => $product === 'radarr' ? '2002-04-05' : null,
            'remote_added_at' => '2020-01-02 01:04:05', 'rating_imdb' => 7.5, 'rating_tmdb' => 6.5,
            'rating_metacritic' => 63, 'rating_rt_critic' => 83,
            'rating_community' => $product === 'sonarr' ? 8.5 : 4.5,
        ] as $field => $expected) {
            self::assertSame($expected, $row[$field], $field);
        }
        self::assertSame([1, 2], json_decode(Cast::toString($row['tags_json']), true, flags: JSON_THROW_ON_ERROR));
        self::assertSame(['Action', 'Drama'], json_decode(Cast::toString($row['genres_json']), true, flags: JSON_THROW_ON_ERROR));
    }

    /**
     * A Sonarr that serves another source's data answers a TheTVDB id field that TheTVDB never
     * issued: a proxy in front of Sonarr makes 1,000,000,000 plus the TMDB id, 2,000,000,000
     * plus the TVmaze id, and 2,147,000,000 plus the AniDB id for a series TheTVDB does not list,
     * and a fork of Sonarr makes a negative number. None is stored as a TheTVDB id, and the
     * series keeps the TMDB id beside it. A real TheTVDB id that such a Sonarr carries over from
     * TMDB's links is kept.
     *
     * @return list<array{int, ?int}>
     */
    public static function sonarrTvdbIds(): array
    {
        return [
            [1_000_012_345, null],
            [2_000_000_077, null],
            [2_147_000_123, null],
            [100_000_000, null],
            [-3, null],
            [0, null],
            [484_365, 484_365],
            [99_999_999, 99_999_999],
        ];
    }

    #[DataProvider('sonarrTvdbIds')]
    public function testASonarrTvdbIdThatTheTvdbNeverIssuedIsNotStored(int $answered, ?int $stored): void
    {
        $service = $this->service('sonarr');
        $service->syncChangedTitles('sonarr', [$this->titlePath]);
        $this->itemResponse = array_replace($this->item, ['tvdbId' => $answered, 'tmdbId' => 12_345, 'tvMazeId' => 0, 'imdbId' => '']);

        $service->syncForceForDirectories('sonarr', [$this->titlePath]);

        $row = $this->db->querySingle('SELECT tvdb_id, tmdb_id, tvmaze_id, imdb_id FROM mediamanager_titles WHERE media_title_id = 1', true);
        self::assertSame(['tvdb_id' => $stored, 'tmdb_id' => 12_345, 'tvmaze_id' => null, 'imdb_id' => null], $row);
    }

    /**
     * The `/customformat` catalog that lists every format the recorded file rows carry, as a
     * Servarr instance lists them. An empty catalog prunes those formats on each pass.
     *
     * @return list<array<string, mixed>>
     */
    private function catalogOfRecordedFiles(string $product): array
    {
        $catalog = [];
        foreach (self::recordedRows($product, 'files') as $file) {
            foreach (is_array($file['customFormats'] ?? null) ? $file['customFormats'] : [] as $format) {
                if (is_array($format)) {
                    $catalog[Cast::toInt($format['id'] ?? 0)] = ['id' => Cast::toInt($format['id'] ?? 0), 'name' => Cast::toString($format['name'] ?? '')];
                }
            }
        }

        return array_values($catalog);
    }

    /** @return array{int, int, int, int} */
    private function counts(MediaManagerSyncStats $stats): array
    {
        return [$stats->getUpdated(), $stats->getUnchanged(), $stats->getSkipped(), $stats->getFailed()];
    }

    /**
     * Records the titles offered to canonical materialization.
     * @param list<int> $ids
     * @return Result<int>
     */
    private function recordMerge(array $ids): Result
    {
        $this->merged[] = $ids;
        return Result::successWithInt(0);
    }

    /**
     * Builds real clients and repositories around recorded responses and controlled failures, and
     * seeds the database unless an earlier call of the same test did, so a second service starts
     * with empty response caches.
     */
    private function service(string $product, bool $seeded = false): ServarrSyncService
    {
        $this->item = self::fixture($product, 'item-detail')->bodyArray();
        $this->titlePath = Cast::toString($this->item['path']);
        $kind = $product === 'sonarr' ? 'series' : 'movie';
        if (!$seeded) {
            $files = self::recordedRows($product, 'files');
            $this->seedTrackedFile(1, Cast::toString($files[0]['path']), 'Tracked', $kind);
            $this->execute('UPDATE media_titles SET title_path = :path WHERE id = 1', [':path' => $this->titlePath]);
            $neighbor = self::recordedRows($product, 'bulk-catalog')[1];
            $this->seedTrackedFile(2, Cast::toString($neighbor['path']) . '/neighbor.mkv', 'Neighbor', $kind);
            $this->execute('INSERT INTO connections (id, config_key, name, type) VALUES (1, :key, :name, :type)', [':key' => $product, ':name' => $product, ':type' => $product]);
        }
        $fixtures = [];
        foreach (['bulk-catalog', 'item-detail', 'files', 'quality-profile', 'tags'] as $case) {
            $fixture = self::fixture($product, $case);
            $fixtures[$fixture->url] = $fixture;
        }
        if ($product === 'sonarr') {
            $fixture = self::fixture($product, 'episodes');
            $fixtures[$fixture->url] = $fixture;
        }
        $http = $this->http(function (string $url) use ($fixtures, $product): array {
            if (str_ends_with($url, '/customformat')) {
                return [$this->catalogFailure ? 503 : 200, json_encode($this->catalog, JSON_THROW_ON_ERROR)];
            }
            if (str_ends_with($url, '/system/status')) {
                return [200, json_encode(['appName' => ucfirst($product)], JSON_THROW_ON_ERROR)];
            }
            if (str_contains($url, '/lookup?term=')) {
                // The metadata service knows the title either way, and only a held one has an ID of the manager's own.
                return $this->lookupFails ? [503, ''] : [200, json_encode([$this->removed ? array_diff_key($this->item, ['id' => 1, 'path' => 1]) : $this->item], JSON_THROW_ON_ERROR)];
            }
            $fixture = $fixtures[$url] ?? null;
            if (preg_match('~/90\d\d$~', $url) === 1 || ($this->removed && !$this->detailFailure && $fixture?->case === 'item-detail')) {
                return [404, ''];
            }
            if ($fixture === null) {
                return [503, ''];
            }
            if (($this->filesFail && $fixture->case === 'files') || ($this->bulkFailure && $fixture->case === 'bulk-catalog') || ($this->detailFailure && $fixture->case === 'item-detail')) {
                return [503, ''];
            }
            if ($this->removed && $fixture->case === 'bulk-catalog') {
                return [200, '[]'];
            }

            if ($fixture->case === 'files' && $this->fileResponse !== null) {
                return [200, json_encode($this->fileResponse, JSON_THROW_ON_ERROR)];
            }
            if ($fixture->case === 'item-detail' && $this->itemResponse !== null) {
                return [200, json_encode($this->itemResponse, JSON_THROW_ON_ERROR)];
            }
            return [$fixture->status, $fixture->bodyJson()];
        });
        $factory = new SqliteRunnerFactory();
        $repository = new MediaManagerSatelliteRepository($this->main, $this->logger, $factory, self::createStub(VersionedCache::class), new MediaIdentityRepository($this->main, $this->logger, $factory), resultHandler: new \App\Core\Utils\ResultHandler($this->logger), );
        $contexts = self::createStub(ServarrContextProcessor::class);
        $meta = ServarrTypeMeta::forType($product);
        if ($meta === null) {
            self::fail('The fixture product has no Servarr type.');
        }
        $contexts->method('create')->willReturnCallback(static fn(string $path): ServarrContext => new ServarrContext($meta, $path, 'http://' . $product . '.fixture', 'fixture-token', 1, $product));
        $contexts->method('extractExternalId')->willReturnCallback(fn(string $path): ?string => $path === $this->titlePath ? $this->folderId : null);
        $contexts->method('coveredLibraryPaths')->willReturn([dirname($this->titlePath)]);
        $merge = self::createStub(MetadataMergeService::class);
        $merge->method('mergeTitles')->willReturnCallback($this->recordMerge(...));
        $failures = $this->failures = new ServarrFetchFailureTracker();
        $policy = self::createStub(ScanExclusionPolicyFactory::class);
        $policy->method('current')->willReturnCallback(fn(): ScanExclusionPolicy => ScanExclusionPolicy::fromLists([], [], [], $this->exclusions));

        $itemClient = new ServarrItemClient($this->logger, $http, $failures);

        return ServarrSyncGraph::service(
            $this->logger,
            $contexts,
            new ServarrBulkClient($this->logger, $http, $failures),
            $itemClient,
            new ServarrLookupClient($this->logger, $http, $failures, $itemClient),
            new ServarrTagClient($this->logger, $http, $failures),
            new SonarrEpisodeClient($this->logger, $http, $failures),
            new LidarrAlbumClient($this->logger, $http, $failures),
            new LidarrTrackClient($this->logger, $http, $failures),
            new LidarrTrackFileClient($this->logger, $http, $failures),
            new ServarrFilesClient($this->logger, $http, $failures),
            $repository,
            new MediaManagerTitleRepository($this->main, $this->logger, $factory, new TitleNameRepository($this->main, $this->logger, $factory)),
            new MediaManagerTitleAbsenceRepository($this->main, $this->logger, $factory),
            new ServarrQualityProfileClient($this->logger, $http, $failures),
            $merge,
            new MediaWriteTransaction($this->main, $this->logger, $factory),
            new ResultHandler($this->logger),
            $failures,
            self::createStub(LidarrArtistResolver::class),
            $policy,
            new ServarrCustomFormatClient($http, $this->logger),
            self::createStub(ServarrRootFolderRecorder::class),
            self::createStub(ServarrOwedPathSender::class),
            $this->owedReads($factory),
            self::createConfiguredStub(\App\Library\Identity\AbsoluteEpisodeLinks::class, ['linkTitle' => \App\Core\Models\Result::successWithArray([])]),
            self::createConfiguredStub(\App\MediaManager\SonarrFilePlacer::class, ['place' => \App\Core\Models\Result::successWithArray(['files' => [], 'entries' => []]), 'withAnotherFilesRecord' => \App\Core\Models\Result::successWithArray([])]),
            self::createConfiguredStub(\App\Connections\Servarr\Services\ServarrHistoryLookup::class, ['recentImports' => \App\Connections\Servarr\Models\ServarrHistoryImports::none()]),
            self::createStub(\App\Connections\Servarr\Resolution\ServarrTitlesElsewhere::class),
        );
    }
}
