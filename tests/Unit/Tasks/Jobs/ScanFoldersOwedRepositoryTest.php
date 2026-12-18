<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Jobs;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Files\SameFileOnDisk;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Progress\Stage;
use App\Core\Progress\StageSnapshot;
use App\Core\Progress\StageState;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Libraries\LibraryRepository;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\QueuedScanJoin;
use App\Tasks\Jobs\QueuedWatchScanHandover;
use App\Tasks\Jobs\RunningScanIntakeReader;
use App\Tasks\Jobs\ScanFoldersOwedRepository;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Jobs\TaskQueueRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Files\FakeSameFileOnDisk;
use Tests\Support\Tasks\TaskKeys;

/**
 * The folders scans owe: every source of a scan adds its folders to one waiting scan of its kind,
 * a running plain scan takes in the folders it walked, and a worker takes a waiting scan's folders
 * into its run. Each case the queued-path intake was fixed for keeps a test here, over the schema a
 * fresh database gets.
 */
final class ScanFoldersOwedRepositoryTest extends TestCase
{
    use AssertsResults;

    private SqliteConnection $db;
    private MainDatabase $main;
    private ScanFoldersOwedRepository $owed;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->enableExceptions(true);
        self::assertTrue($this->db->exec("ATTACH DATABASE ':memory:' AS runtime"));
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $this->main = $main;
        (new CurrentSchema($main, new SchemaDdlOperations($main, self::createStub(LoggerInterface::class))))->create();
        (new RuntimeSchema())->ensure($this->db);
        $this->owed = $this->onDisk(new SameFileOnDisk(null));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testAFolderJoinsTheWaitingScan(): void
    {
        $this->waitingScan(90, ['/media/Movies/One']);

        self::assertSame(90, self::assertSucceeded($this->owed->addAutomaticFolders(['/media/Series/Two'])));

        self::assertSame(['/media/Movies/One', '/media/Series/Two'], $this->foldersOf(90));
        self::assertSame('[]', $this->db->querySingle('SELECT target_paths_json FROM jobs WHERE id = 90'), 'The waiting scan holds no paths of its own.');
        self::assertSame(['watch' => 1], $this->requestsOf(90), 'The launch that queued the scan is its own trigger source, and each join counts.');
    }

    /**
     * A join forgets the folders of scans that ended by reading the jobs those folders name, so its cost
     * follows the folders that wait and not every run Tabularr keeps a record of.
     */
    public function testAJoinReadsOnlyTheJobsOfTheFoldersThatWait(): void
    {
        $this->db->exec('BEGIN');
        $this->db->exec("WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 20000)
            INSERT INTO jobs (id, task_key, status, target_paths_json, options_json, finished_at) SELECT 1000 + i, 'other', 'completed', '[]', '{}', '2026-12-18 00:00:00' FROM n");
        $this->db->exec('COMMIT');
        $this->waitingScan(90, ['/media/Movies/One', '/media/Movies/Two']);
        $this->db->exec('ANALYZE');

        [, $statements] = $this->db->recordingStatements(fn() => $this->owed->addAutomaticFolders(['/media/Series/Two']));

        $writes = array_values(array_filter($statements, static fn(string $sql): bool => preg_match('/^\s*(DELETE FROM|UPDATE) (scan_owed_folders|jobs)\b/', $sql) === 1));
        self::assertNotSame([], $writes);
        foreach ($writes as $write) {
            $plan = '';
            $result = $this->db->query('EXPLAIN QUERY PLAN ' . $write);
            self::assertNotFalse($result);
            while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
                $plan .= RowCast::string($row['detail'] ?? null) . "\n";
            }
            self::assertStringNotContainsString('SCAN jobs', $plan, $write . "\n" . $plan);
        }
    }

    /**
     * The files a watcher's events named join the waiting scan with their folders, each once, so
     * the scan reads the edge hash of every one, and a join that names none keeps the job's own.
     */
    public function testTheFilesTheEventsNamedJoinTheWaitingScan(): void
    {
        $this->waitingScan(90, ['/media/Movies/One']);

        self::assertSame(90, self::assertSucceeded($this->owed->addAutomaticFolders(['/media/Movies/One'], watchedFiles: ['/media/Movies/One/a.mkv'])));
        self::assertSame(90, self::assertSucceeded($this->owed->addAutomaticFolders(['/media/Series/Two'], watchedFiles: ['/media/Movies/One/a.mkv', '/media/Series/Two/b.mkv'])));
        self::assertSame(90, self::assertSucceeded($this->owed->addAutomaticFolders(['/media/Series/Two'])));

        $options = $this->optionsOf(90);
        self::assertSame(['/media/Movies/One/a.mkv', '/media/Series/Two/b.mkv'], $options[TaskJob::WATCHED_FILES_OPTION] ?? null);
        self::assertSame('scan', $options['scan_gates'] ?? null);
        self::assertSame(['/media/Movies/One', '/media/Series/Two'], $this->foldersOf(90));
        $read = self::assertSucceeded($this->owed->foldersWithin(['/media/Movies'], 0));
        self::assertSame(['/media/Movies/One'], $read->folders);
        self::assertSame(['/media/Movies/One/a.mkv'], $read->files, 'A running scan reads the files inside its roots with the folders.');
    }

    /**
     * A waiting scan behind a long scan gathers the files of every folder change, and on 2026-11-27
     * one held 73,717 of them, 14 MB of JSON. A join leaves the held list in the database, so its
     * cost to PHP stays the same however long the list grows.
     */
    public function testAJoinNeverLoadsTheFilesTheWaitingScanHolds(): void
    {
        $held = [];
        for ($i = 0; $i < 100_000; $i++) {
            $held[] = sprintf('/media/Series/Show %05d/Season 01/Show %05d - S01E01 - A Rather Long Episode Title.mkv', $i, $i);
        }
        $this->waitingScan(90, ['/media/Series'], options: ['scan_gates' => 'scan', TaskJob::WATCHED_FILES_OPTION => $held]);
        unset($held);

        $before = memory_get_usage();
        memory_reset_peak_usage();
        self::assertSame(90, self::assertSucceeded($this->owed->addAutomaticFolders(['/media/Series'], watchedFiles: ['/media/Series/New/new.mkv', '/media/Series/Show 00007/Season 01/Show 00007 - S01E01 - A Rather Long Episode Title.mkv'])));
        $grew = memory_get_peak_usage() - $before;

        self::assertLessThan(4 * 1024 * 1024, $grew, 'The join decoded the held list.');
        self::assertSame(100_001, $this->db->querySingle("SELECT json_array_length(options_json, '$." . TaskJob::WATCHED_FILES_OPTION . "') FROM jobs WHERE id = 90"));
        self::assertSame('/media/Series/New/new.mkv', $this->db->querySingle("SELECT json_extract(options_json, '$." . TaskJob::WATCHED_FILES_OPTION . "[#-1]') FROM jobs WHERE id = 90"));
    }

    /**
     * A folder that arrives under a running scan's folders after its walk passed it waits in one
     * scan whichever of the watcher and the change feed names it first.
     */
    public function testALateFolderTheFeedAndTheWatcherBothNameWaitsInOneScan(): void
    {
        $this->waitingScan(92, ['/media/Movies/Late (2024)']);
        self::assertSame(92, self::assertSucceeded($this->owed->addAutomaticFolders(['/media/Movies/Late (2024)'], TaskQueueRepository::RECENT_CHANGES_TRIGGER)));

        $this->db->exec('DELETE FROM jobs');
        $this->waitingScan(93, ['/media/Movies/Late (2024)'], TaskQueueRepository::RECENT_CHANGES_TRIGGER);
        self::assertSame(93, self::assertSucceeded($this->owed->addAutomaticFolders(['/media/Movies/Late (2024)'])));

        self::assertSame(1, $this->db->querySingle("SELECT COUNT(*) FROM jobs WHERE status = 'queued'"));
        self::assertSame(['/media/Movies/Late (2024)'], $this->foldersOf(93));
        self::assertSame(['watch' => 1], $this->requestsOf(93));
    }

    /** A folder the waiting scan holds already is written again and not added twice. */
    public function testAFolderTheWaitingScanHoldsIsWrittenAgainOnce(): void
    {
        $this->waitingScan(91, ['/media/Movies/One']);
        $before = Cast::toInt($this->db->querySingle('SELECT written_seq FROM scan_owed_folders WHERE job_id = 91'));

        self::assertSame(91, self::assertSucceeded($this->owed->addAutomaticFolders(['/media/Movies/One'])));

        self::assertSame(['/media/Movies/One'], $this->foldersOf(91));
        self::assertGreaterThan($before, Cast::toInt($this->db->querySingle('SELECT written_seq FROM scan_owed_folders WHERE job_id = 91')));
    }

    /** A folder that differs only in case is another folder on Linux, so its change joins the waiting scan. */
    public function testAFolderThatDiffersOnlyInCaseJoinsWhereTheHostTellsThemApart(): void
    {
        if (HostPlatform::current()->hasCaseInsensitiveNames()) {
            self::markTestSkipped('This host finds both names as one folder.');
        }
        $this->waitingScan(91, ['/media/Movies/One']);

        self::assertSame(91, self::assertSucceeded($this->owed->addAutomaticFolders(['/media/Movies/ONE'])));
        self::assertSame(['/media/Movies/One', '/media/Movies/ONE'], $this->foldersOf(91));
    }

    /**
     * The ids each media server's change gave a folder join the waiting scan with the folder, the
     * ids of a title it holds already added to that title's, so the scan fetches every title by
     * them. A join that brings none keeps the ids, and the watched files of a join beside them.
     */
    public function testTheIdsTheChangesGaveJoinTheWaitingScan(): void
    {
        $this->waitingScan(95, ['/media/Movies/One'], TaskQueueRepository::RECENT_CHANGES_TRIGGER);

        self::assertSame(95, self::assertSucceeded($this->owed->addAutomaticFolders(['/media/Movies/One'], 'recent-changes', [], ['jellyfin_main' => ['/media/Movies/One' => ['a1']]])));
        self::assertSame(95, self::assertSucceeded($this->owed->addAutomaticFolders(['/media/Series/Two'], 'recent-changes', [], [
            'jellyfin_main' => ['/media/Movies/One' => ['a2', 'a1']],
            'emby_main'     => ['/media/Series/Two' => ['77']],
        ])));
        self::assertSame(95, self::assertSucceeded($this->owed->addAutomaticFolders(['/media/Series/Two'], watchedFiles: ['/media/Series/Two/b.mkv'])));

        $options = $this->optionsOf(95);
        self::assertSame([
            'jellyfin_main' => ['/media/Movies/One' => ['a1', 'a2']],
            'emby_main'     => ['/media/Series/Two' => ['77']],
        ], TaskJob::feedItemIdsOf($options));
        self::assertSame(['/media/Series/Two/b.mkv'], $options[TaskJob::WATCHED_FILES_OPTION] ?? null);
        self::assertSame(['/media/Movies/One', '/media/Series/Two'], $this->foldersOf(95));
    }

    /**
     * A running scan has read its media servers' change feeds before it reaches a waiting scan's
     * folders, so it does not take in a scan that carries the ids a change gave its folders, which
     * then runs on its own and fetches the titles by them.
     */
    public function testARunningScanLeavesAWaitingScanThatCarriesFeedIds(): void
    {
        $this->waitingScan(96, ['/media/Movies/One'], TaskQueueRepository::RECENT_CHANGES_TRIGGER, ['scan_gates' => 'scan', TaskJob::FEED_ITEM_IDS_OPTION => [['jellyfin_main', '/media/Movies/One', ['a1']]]]);
        $this->waitingScan(97, ['/media/Movies/Two'], TaskQueueRepository::RECENT_CHANGES_TRIGGER, ['scan_gates' => 'scan', 'run_all' => false]);

        self::assertSame(['/media/Movies/Two'], self::assertSucceeded($this->owed->foldersWithin(['/media/Movies'], 0))->folders);
    }

    /** A scan a worker runs already takes no folder, and no person's waiting scan takes the app's. */
    public function testOnlyAWaitingScanOfTheAppTakesTheFolders(): void
    {
        $this->db->exec("INSERT INTO jobs (id, task_key, status, target_paths_json, trigger_source, origin, options_json)
            VALUES (92, '" . TaskKeys::scan('scan') . "', 'running', '[\"/media/Movies/One\"]', 'watch', 'watch', '{\"scan_gates\":\"scan\"}')");
        $this->waitingScan(93, ['/media/Movies'], 'manual', origin: 'manual');

        self::assertSame(0, self::assertSucceeded($this->owed->addAutomaticFolders(['/media/Series/Two'])));
        self::assertSame('["/media/Movies/One"]', $this->db->querySingle('SELECT target_paths_json FROM jobs WHERE id = 92'));
        self::assertSame(['/media/Movies'], $this->foldersOf(93));
    }

    public function testAParentFolderReplacesAChildTheScanWaitsFor(): void
    {
        $this->waitingScan(94, ['/media/Movies/One']);

        self::assertSame(94, self::assertSucceeded($this->owed->addAutomaticFolders(['/media/Movies'])));

        self::assertSame(['/media/Movies'], $this->foldersOf(94));
    }

    public function testAChildFolderAddsNothingWhereTheParentWaits(): void
    {
        $this->waitingScan(95, ['/media/Movies']);

        self::assertSame(95, self::assertSucceeded($this->owed->addAutomaticFolders(['/media/Movies/One'])));

        self::assertSame(['/media/Movies'], $this->foldersOf(95));
    }

    public function testTheOldestWaitingScanTakesTheFolders(): void
    {
        $this->waitingScan(96, ['/media/A']);
        $this->waitingScan(97, ['/media/B']);

        self::assertSame(96, self::assertSucceeded($this->owed->addAutomaticFolders(['/media/C'])));

        self::assertSame(['/media/A', '/media/C'], $this->foldersOf(96));
        self::assertSame(['/media/B'], $this->foldersOf(97));
    }

    /** The watcher's folders join a plain scan an import hook queued, and the watcher vouches for no file. */
    public function testTheWatchersFoldersJoinAScanAnImportQueued(): void
    {
        $this->waitingScan(60, ['/media/Series/A/E01.mkv'], 'sonarr', handsOver: true);

        self::assertSame(60, self::assertSucceeded($this->owed->addAutomaticFolders(['/media/Series/B'])));

        self::assertSame(['/media/Series/A/E01.mkv', '/media/Series/B'], $this->foldersOf(60));
        self::assertSame(0, $this->db->querySingle('SELECT writer_handover FROM jobs WHERE id = 60'), 'the watcher vouches for no file');
        self::assertSame(['watch' => 1], $this->requestsOf(60));
    }

    /** A Re-read MediaInfo shares the plain scan's task key and does other work, so the watcher's folders never join it. */
    public function testAScanOfAnotherKindTakesNoFolder(): void
    {
        $this->waitingScan(61, ['/media/Series/A'], 'auto', ['scan_gates' => 'force-mediainfo']);

        self::assertSame(0, self::assertSucceeded($this->owed->addAutomaticFolders(['/media/Series/B'])));
        self::assertSame(['/media/Series/A'], $this->foldersOf(61));
    }

    /**
     * A schedule's run, a retry, and a scan whose folders are its own keep them, and the app's
     * launch joins such a job only where its scope holds every folder already.
     */
    public function testAJobWithFoldersOfItsOwnTakesNoNewFolder(): void
    {
        $this->db->exec("INSERT INTO jobs (id, task_key, status, target_paths_json, trigger_source, origin, options_json)
            VALUES (62, '" . TaskKeys::scan('scan') . "', 'queued', '[\"/media/Series/A\"]', 'auto', 'auto', '{\"scan_gates\":\"scan\"}')");

        self::assertSame(0, self::assertSucceeded($this->owed->addAutomaticFolders(['/media/Series/B'])));
        self::assertSame(62, self::assertSucceeded($this->owed->addAutomaticFolders(['/media/Series/A/Season 01'])), 'A folder its scope covers adds nothing to it.');
        self::assertSame('["/media/Series/A"]', $this->db->querySingle('SELECT target_paths_json FROM jobs WHERE id = 62'));
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM scan_owed_folders'));
    }

    /** A folder whose name is not UTF-8 costs a waiting scan no folder, its own included. */
    public function testAFolderThatIsNotUtf8Joins(): void
    {
        $this->waitingScan(95, ['/media/Movies/One']);

        self::assertSame(95, self::assertSucceeded($this->owed->addAutomaticFolders(["/media/Movies/W\xE9"])));
        self::assertSame(95, self::assertSucceeded($this->owed->addAutomaticFolders(["/media/Movies/W\xE8"])));

        self::assertSame(['/media/Movies/One', "/media/Movies/W\xE9", "/media/Movies/W\xE8"], $this->foldersOf(95));
        self::assertSame(3, self::assertSucceeded($this->owed->takeForRun(95)));
        self::assertSame(['/media/Movies/One', "/media/Movies/W\xE9", "/media/Movies/W\xE8"], Json::decodeStored(Cast::toString($this->db->querySingle('SELECT target_paths_json FROM jobs WHERE id = 95')), $error));
    }

    /** One folder under two spellings joins as one only where the disk says they are one. */
    public function testAFolderUnderAnotherSpellingJoinsAsOneOnlyWhereItIsOne(): void
    {
        $one = ['C:/TV/Show' => '1:10', 'C:/TV/show' => '1:10'];
        $two = ['C:/TV/Show' => '1:10', 'C:/TV/show' => '1:11'];
        foreach ([[$one, ['C:/TV/Show']], [$two, ['C:/TV/Show', 'C:/TV/show']]] as [$identities, $folders]) {
            $owed = $this->onDisk(new FakeSameFileOnDisk(HostPlatform::Windows, $identities));
            $this->waitingScan(180, ['C:/TV/Show'], owed: $owed);

            self::assertSame(180, self::assertSucceeded($owed->addAutomaticFolders(['C:/TV/show'])));
            self::assertSame($folders, $this->foldersOf(180));
            $read = self::assertSucceeded($owed->foldersWithin([], 9));
            $taken = self::assertSucceeded($owed->takeWalked($read, ['C:/TV/show'], 9));
            self::assertSame($identities === $one ? ['C:/TV/Show'] : ['C:/TV/show'], $taken->folders);
            $this->db->exec('DELETE FROM jobs');
            $this->db->exec('DELETE FROM scan_owed_folders');
        }
    }

    /**
     * A running scan takes in a plain scan an import hook, the API, the watcher, or a restore
     * queued. A person's, a schedule's, another kind, and one whose delayed start has not come
     * run as themselves.
     */
    public function testARunningScanTakesInEveryAutomaticPlainScan(): void
    {
        $this->waitingScan(70, ['/media/Series/A/E01.mkv'], 'sonarr');
        $this->waitingScan(71, ['/media/Series/B'], 'external', ['run_all' => false]);
        $this->waitingScan(72, ['/media/Series/C'], 'auto');
        $this->waitingScan(73, ['/media/Series/D'], 'search-bar', ['run_all' => false], origin: 'search-bar');
        $this->waitingScan(75, ['/media/Series/E'], 'auto', ['scan_gates' => 'force-mediainfo']);
        $this->waitingScan(76, ['/media/Series/F'], 'bazarr', ['run_all' => false]);
        $this->db->exec("UPDATE jobs SET not_before = '2099-01-01 00:00:00' WHERE id = 76");
        $this->db->exec("INSERT INTO jobs (id, task_key, status, target_paths_json, trigger_source, origin, schedule_id, options_json)
            VALUES (74, '" . TaskKeys::scan('scan') . "', 'queued', '[\"/media/Series\"]', 'schedule', 'schedule', 3, '{}')");

        $read = self::assertSucceeded($this->owed->foldersWithin(['/media/Series'], 9));
        self::assertSame(['/media/Series/A/E01.mkv', '/media/Series/B', '/media/Series/C'], $read->folders);

        $taken = self::assertSucceeded($this->owed->takeWalked($read, $read->folders, 9));

        self::assertSame([70, 71, 72], $taken->endedJobIds);
        foreach ([73, 74, 75, 76] as $own) {
            self::assertSame('queued', $this->db->querySingle('SELECT status FROM jobs WHERE id = ' . $own));
        }
    }

    /**
     * A waiting scan whose folders all sit inside what the running scan walked ends completed, its
     * line naming the running job, and one with a folder outside keeps only that folder.
     */
    public function testARunningScanTakesTheFoldersItWalked(): void
    {
        $this->waitingScan(80, ['/media/Movies/One', '/media/Movies/Two', '/media/Movies/Three', '/media/Music/Four']);
        $this->waitingScan(82, ['/media/Movies/Five'], 'manual', origin: 'manual');

        $read = self::assertSucceeded($this->owed->foldersWithin(['/media/Movies'], 7));
        self::assertSame(['/media/Movies/One', '/media/Movies/Two', '/media/Movies/Three'], $read->folders);
        self::assertSame(['/media/Movies/One', '/media/Movies/Two', '/media/Movies/Three', '/media/Music/Four'], $this->foldersOf(80), 'the read changes no folder');

        $taken = self::assertSucceeded($this->owed->takeWalked($read, ['/media/Movies'], 7));

        self::assertSame(['/media/Movies/One', '/media/Movies/Two', '/media/Movies/Three'], $taken->folders);
        self::assertSame([], $taken->endedJobIds);
        self::assertSame(0, $taken->askedAgain);
        self::assertSame(TaskKeys::scan('scan'), $taken->taskKey);
        self::assertSame('queued', $this->db->querySingle('SELECT status FROM jobs WHERE id = 80'));
        self::assertSame(['/media/Music/Four'], $this->foldersOf(80));
        self::assertSame(['/media/Movies/Five'], $this->foldersOf(82), 'A person\'s scan is what the person asked for.');

        $read = self::assertSucceeded($this->owed->foldersWithin([], 7));
        $taken = self::assertSucceeded($this->owed->takeWalked($read, ['/media/Music'], 7));
        self::assertSame([80], $taken->endedJobIds);
        self::assertSame('completed', $this->db->querySingle('SELECT status FROM jobs WHERE id = 80'));
        self::assertSame(100, $this->db->querySingle('SELECT percent FROM jobs WHERE id = 80'));
        self::assertSame('Scanned by the library scan that was already running, #7.', $this->db->querySingle('SELECT latest_log_line FROM jobs WHERE id = 80'));
        self::assertSame('["/media/Music/Four"]', $this->db->querySingle('SELECT target_paths_json FROM jobs WHERE id = 80'), 'The ended scan\'s record names the folder scanned for it.');
    }

    /** A scan of every library reads every folder, and a scan of every library that waits stays. */
    public function testAScanOfEveryLibraryReadsEveryFolderButNotAWholeLibraryScan(): void
    {
        $this->waitingScan(84, ['/media/Movies/One']);
        $this->db->exec("INSERT INTO jobs (id, task_key, status, target_paths_json, trigger_source, origin, options_json) VALUES
            (85, '" . TaskKeys::scan('scan') . "', 'queued', '[]', 'watch', 'watch', '{\"scan_gates\":\"scan\"}')");

        $read = self::assertSucceeded($this->owed->foldersWithin([], 0));
        self::assertSame(['/media/Movies/One'], $read->folders);
        $taken = self::assertSucceeded($this->owed->takeWalked($read, ['/media/Movies/One'], 0));

        self::assertSame([84], $taken->endedJobIds);
        self::assertSame('Scanned by the library scan that was already running.', $this->db->querySingle('SELECT latest_log_line FROM jobs WHERE id = 84'));
        self::assertSame('queued', $this->db->querySingle('SELECT status FROM jobs WHERE id = 85'));
    }

    /**
     * A folder the running scan read and did not walk stays owed, and its scan stays queued to walk
     * it, so a share that did not answer loses no change.
     */
    public function testAFolderTheScanDidNotWalkStaysOwed(): void
    {
        $this->waitingScan(87, ['/media/Series/X', '/media/Series/Y']);

        $read = self::assertSucceeded($this->owed->foldersWithin([], 7));
        $taken = self::assertSucceeded($this->owed->takeWalked($read, ['/media/Series/Y'], 7));

        self::assertSame(['/media/Series/Y'], $taken->folders);
        self::assertSame('queued', $this->db->querySingle('SELECT status FROM jobs WHERE id = 87'));
        self::assertSame(['/media/Series/X'], $this->foldersOf(87));
    }

    /**
     * A folder the watcher reports again after the read stays owed even when the walk passed it,
     * because its second change may come after the walk did. The old intake judged this by the
     * job's updated_at at a whole second, and a change in the same second as the read was lost;
     * the sequence tells every write after the read apart.
     */
    public function testAFolderWrittenAgainAfterTheReadStaysOwed(): void
    {
        $this->waitingScan(88, ['/media/Series/X']);

        $read = self::assertSucceeded($this->owed->foldersWithin([], 7));
        self::assertSame(88, self::assertSucceeded($this->owed->addAutomaticFolders(['/media/Series/X'])));
        $taken = self::assertSucceeded($this->owed->takeWalked($read, ['/media/Series/X'], 7));

        self::assertSame([], $taken->folders);
        self::assertSame(1, $taken->askedAgain);
        self::assertSame([], $taken->endedJobIds);
        self::assertSame('queued', $this->db->querySingle('SELECT status FROM jobs WHERE id = 88'));
        self::assertSame(['/media/Series/X'], $this->foldersOf(88));
    }

    /** A folder added after the read is not in it, so the take leaves it for its scan. */
    public function testAFolderAddedAfterTheReadWaitsForItsScan(): void
    {
        $this->waitingScan(89, ['/media/Series/X']);

        $read = self::assertSucceeded($this->owed->foldersWithin([], 7));
        self::assertSame(89, self::assertSucceeded($this->owed->addAutomaticFolders(['/media/Series/Y'])));
        $taken = self::assertSucceeded($this->owed->takeWalked($read, ['/media/Series'], 7));

        self::assertSame(['/media/Series/X'], $taken->folders);
        self::assertSame([], $taken->endedJobIds);
        self::assertSame(['/media/Series/Y'], $this->foldersOf(89));
    }

    /**
     * A waiting scan that took a folder while the running scan walked the folders it read shows
     * once, as its own Library Scan, because the take leaves that folder to it. Before the write
     * the waiting scan shows as a line on the running scan.
     */
    public function testAWaitingScanWrittenDuringTheWalkShowsOnlyAsItsOwnScan(): void
    {
        $scan = TaskKeys::scan('scan');
        $this->db->exec("INSERT INTO jobs (id, task_key, status, target_paths_json, trigger_source, origin, options_json)
            VALUES (7, '" . $scan . "', 'running', '[\"/media/Movies\"]', 'manual', 'manual', '{\"scan_gates\":\"scan\"}')");
        $this->waitingScan(90, ['/media/Movies/One']);
        $logger = self::createStub(LoggerInterface::class);
        $mercure = self::createStub(MercurePublisher::class);
        $mercure->method('publishJobQueued')->willReturn(Result::success());
        $handover = new QueuedWatchScanHandover($this->owed, $mercure, $logger, new ResultHandler($logger));
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('progressStages')->willReturn(Result::successWithObject(new StageSnapshot([
            new Stage('mediainfo', 'MediaInfo', StageState::Active),
        ])));
        $reader = new RunningScanIntakeReader(new TaskRegistry(), $jobs, self::createStub(LibraryRepository::class), new ResultHandler($logger), $this->owed);

        $read = self::assertSucceeded($handover->foldersWithin(['/media/Movies'], 7));
        self::assertTrue($reader->read($this->activeJobs())->takesIn(90), 'The waiting scan read before the walk is taken in.');
        self::assertSame('1 folder changed during the running scan', $reader->read($this->activeJobs())->lineForRunningJob(7));

        self::assertSame(90, self::assertSucceeded($this->owed->addAutomaticFolders(['/media/Movies/Two'])));
        $during = $reader->read($this->activeJobs());
        self::assertFalse($during->takesIn(90), 'The waiting scan written during the walk shows as its own scan.');
        self::assertSame('', $during->lineForRunningJob(7));

        self::assertSame(0, self::assertSucceeded($handover->takeWalked($read, ['/media/Movies/One', '/media/Movies/Two'], 7)));
        self::assertSame('queued', $this->db->querySingle('SELECT status FROM jobs WHERE id = 90'));
        self::assertSame(['/media/Movies/Two'], $this->foldersOf(90));
        self::assertFalse($reader->read($this->activeJobs())->takesIn(90), 'The waiting scan the take left stays its own scan.');
    }

    /** The read records on the running scan the last write it saw, which the task list compares. */
    public function testTheReadIsRecordedOnTheRunningScan(): void
    {
        $this->db->exec("INSERT INTO jobs (id, task_key, status, options_json) VALUES (7, '" . TaskKeys::scan('scan') . "', 'running', '{\"scan_gates\":\"scan\"}')");
        $this->waitingScan(90, ['/media/Movies/One']);

        $read = self::assertSucceeded($this->owed->foldersWithin([], 7));

        self::assertSame($read->readSeq, $this->job(7)->owedReadSeq());
        self::assertSame([90 => $read->readSeq], self::assertSucceeded($this->owed->lastWritesOf([90, 0])));
        self::assertArrayNotHasKey(TaskJob::OWED_READ_OPTION, $this->job(7)->taskOptions(), 'The record is no option of the run.');
    }

    /**
     * The worker that starts a waiting scan takes its folders into the run's own target paths, one
     * folder for two spellings and for a folder inside another, so the run's record names what it
     * scans, and the launches after it queue a scan of their own.
     */
    public function testTheWorkerTakesTheFoldersIntoTheRun(): void
    {
        $this->waitingScan(113, ['/media/Movies/One']);
        self::assertSame(113, self::assertSucceeded($this->owed->addAutomaticFolders(['/media/Movies'])));

        self::assertSame(1, self::assertSucceeded($this->owed->takeForRun(113)));

        self::assertSame('["/media/Movies"]', $this->db->querySingle('SELECT target_paths_json FROM jobs WHERE id = 113'));
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM scan_owed_folders'));
        self::assertFalse($this->job(113)->holdsOwedFolders());
        self::assertSame(['watch' => 1], $this->job(113)->scanRequests(), 'The run still says who asked for it.');
        self::assertNull(self::assertSucceeded($this->owed->takeForRun(113)), 'A run with folders of its own keeps them.');
    }

    /** A waiting scan whose every folder a running scan took ends at its start with nothing to do. */
    public function testAWaitingScanWithNoFolderLeftHasNothingToRun(): void
    {
        $this->waitingScan(114, ['/media/Movies/One']);
        $this->db->exec('DELETE FROM scan_owed_folders');

        self::assertSame(0, self::assertSucceeded($this->owed->takeForRun(114)));
    }

    /** A scan a worker claimed before its folders moved keeps them, because the worker runs it already. */
    public function testAScanClaimedBeforeItsFoldersMovedKeepsThem(): void
    {
        $this->db->exec("INSERT INTO jobs (id, task_key, status, target_paths_json, trigger_source, origin, options_json)
            VALUES (115, '" . TaskKeys::scan('scan') . "', 'running', '[\"/media/Movies/One\"]', 'watch', 'watch', '{\"scan_gates\":\"scan\"}')");

        self::assertFalse(self::assertSucceeded($this->owed->holdFoldersOf(115, 'watch')));

        self::assertSame('["/media/Movies/One"]', $this->db->querySingle('SELECT target_paths_json FROM jobs WHERE id = 115'));
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM scan_owed_folders'));
    }

    /** A waiting scan that was canceled keeps its folders in its own record, and its rows are forgotten at the next join. */
    public function testACanceledScanKeepsItsFoldersAndTheRowsAreForgotten(): void
    {
        $this->waitingScan(116, ['/media/Movies/One', '/media/Movies/Two']);
        $this->db->exec("UPDATE jobs SET status = 'canceled', finished_at = CURRENT_TIMESTAMP WHERE id = 116");

        self::assertSame(0, self::assertSucceeded($this->owed->addAutomaticFolders(['/media/Series/Three'])));

        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM scan_owed_folders'));
        self::assertSame('["/media/Movies/One","/media/Movies/Two"]', $this->db->querySingle('SELECT target_paths_json FROM jobs WHERE id = 116'));
    }

    /** Every reader of a job sees a waiting scan's folders as its target paths. */
    public function testAJobReadSeesTheFoldersAsTargetPaths(): void
    {
        $this->waitingScan(117, ['/media/Movies/One', '/media/Series/Two']);

        $job = $this->job(117);

        self::assertSame(['/media/Movies/One', '/media/Series/Two'], $job->targetPaths);
        self::assertTrue($job->holdsOwedFolders());
    }

    /** The launch a person makes joins only a person's waiting scan with the same presets. */
    public function testAPersonsLaunchJoinsOnlyAPersonsWaitingScan(): void
    {
        $this->waitingScan(118, ['/media/Movies/One']);
        $this->waitingScan(119, ['/media/Movies/Two'], 'manual', origin: 'manual');

        $joined = self::assertSucceeded($this->owed->addToWaitingScan(new QueuedScanJoin(
            taskKey: TaskKeys::scan('scan'),
            paths: ['/media/Movies/Three'],
            options: ['scan_gates' => 'scan'],
            presetIds: [],
            source: 'manual',
            byPerson: true,
        )));

        self::assertSame(119, $joined->jobId);
        self::assertTrue($joined->grew);
        self::assertSame(['/media/Movies/Two', '/media/Movies/Three'], $this->foldersOf(119));
        self::assertSame(['/media/Movies/One'], $this->foldersOf(118));
    }

    /**
     * Queues a scan the way a launch does: a job with the folders as its target paths, which then
     * move into the folders scans owe.
     *
     * @param list<string> $folders
     * @param array<string, mixed> $options
     */
    private function waitingScan(int $id, array $folders, string $source = 'watch', array $options = ['scan_gates' => 'scan'], ?string $origin = null, bool $handsOver = false, ?ScanFoldersOwedRepository $owed = null): void
    {
        $statement = $this->db->prepare("INSERT INTO jobs (id, task_key, status, target_paths_json, trigger_source, origin, writer_handover, options_json)
            VALUES (:id, :task_key, 'queued', :paths, :source, :origin, :handover, :options)");
        self::assertNotFalse($statement);
        $statement->bindValue(':id', $id, SQLITE3_INTEGER);
        $statement->bindValue(':task_key', TaskKeys::scan('scan'), SQLITE3_TEXT);
        $statement->bindValue(':paths', Json::encodeStored($folders), SQLITE3_TEXT);
        $statement->bindValue(':source', $source, SQLITE3_TEXT);
        $statement->bindValue(':origin', $origin ?? $source, SQLITE3_TEXT);
        $statement->bindValue(':handover', $handsOver ? 1 : 0, SQLITE3_INTEGER);
        $statement->bindValue(':options', Json::encodeStored($options), SQLITE3_TEXT);
        self::assertNotFalse($statement->execute());

        self::assertTrue(self::assertSucceeded(($owed ?? $this->owed)->holdFoldersOf($id, $source)));
    }

    private function onDisk(SameFileOnDisk $sameFile): ScanFoldersOwedRepository
    {
        $logger = self::createStub(LoggerInterface::class);

        return new ScanFoldersOwedRepository($this->main, new SqliteRunnerFactory(), $logger, new TaskRegistry(), new ResultHandler($logger), $sameFile);
    }

    /** @return list<string> */
    private function foldersOf(int $jobId): array
    {
        return $this->job($jobId)->targetPaths;
    }

    /** @return array<string, int> */
    private function requestsOf(int $jobId): array
    {
        return $this->job($jobId)->scanRequests();
    }

    /** @return array<mixed> */
    private function optionsOf(int $jobId): array
    {
        return Json::decodeArrayOrEmpty(Cast::toString($this->db->querySingle('SELECT options_json FROM jobs WHERE id = ' . $jobId)));
    }

    private function job(int $jobId): TaskJob
    {
        $logger = self::createStub(LoggerInterface::class);

        return self::assertSucceeded((new TaskJobRepository(new SystemMonotonicClock(), $this->main, new SqliteRunnerFactory(), $logger, new ResultHandler($logger), new TaskRegistry()))->getById($jobId));
    }

    /** @return list<TaskJob> */
    private function activeJobs(): array
    {
        $jobs = [];
        $rows = $this->db->query('SELECT ' . TaskJobRepository::JOB_COLUMNS . " FROM jobs WHERE status IN ('queued', 'running') ORDER BY id");
        self::assertNotFalse($rows);
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $jobs[] = self::assertSucceeded(TaskJob::fromRow($row));
        }
        $rows->finalize();

        return $jobs;
    }
}
