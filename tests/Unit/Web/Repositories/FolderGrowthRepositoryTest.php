<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Repositories;

use App\Config\Automatic\AutomaticSettings;
use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\DateFormatterFactory;
use App\Web\Repositories\FolderGrowthBasis;
use App\Web\Repositories\FolderGrowthRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Web\FolderGrowthClock;

/**
 * The folder growth chart of {@see FolderGrowthRepository}: the path scope, the
 * point-in-time buckets, the timestamp handling and the calendar periods.
 *
 * The repository reads `time()`, and each test answers it with {@see self::NOW} through
 * `FolderGrowthClock`. A test on the wall clock can date its rows on one day and the chart on
 * the next, when a run crosses midnight UTC. The clock binds only in a fresh process, because
 * PHP caches a call's function once the call has run.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class FolderGrowthRepositoryTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** Wednesday 2026-11-11 12:00 UTC, midday mid-week so an offset of hours stays in its period. */
    private const int NOW = 1794398400;

    private string $tempDir;
    private SqliteConnection $db;

    protected function setUp(): void
    {
        require_once dirname(__DIR__, 3) . '/Support/Web/FolderGrowthClock.php';
        FolderGrowthClock::$now = self::NOW;
        $this->tempDir = $this->createTemporaryDirectory('mtr-foldergrowth');

        $this->db = $this->createMainDatabase()->getDb();
        $this->db->exec('CREATE TABLE media_files (
            id INTEGER PRIMARY KEY AUTOINCREMENT, media_item_id INTEGER, file_path TEXT, filename TEXT,
            file_extension TEXT, file_size INTEGER DEFAULT 0, file_mtime INTEGER DEFAULT 0,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP, deleted_at TEXT, deleted_reason TEXT
        )');
        $this->db->exec('CREATE TABLE media_items (id INTEGER PRIMARY KEY, media_title_id INTEGER NOT NULL)');
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->close();
        }
    }

    public function testAnEmptyFolderReturnsNoHistoryWithTheRequestedInterval(): void
    {
        $result = $this->makeRepo()->fetchFolderGrowth('/lib/Empty/', 'day', FolderGrowthBasis::DateFound);
        self::assertTrue($result->isSuccess());
        self::assertSame([
            'path' => '/lib/Empty',
            'granularity' => 'day',
            'basis' => 'found',
            'baseline' => null,
            'buckets' => [],
        ], $result->getValue());
        self::assertSame('No folder history rows found.', $result->getMessage());
    }

    public function testAClockRollbackRebuildsTheCurrentSnapshotOnTheSameRepository(): void
    {
        FolderGrowthClock::$now = 1800000000;
        $this->db->exec("INSERT INTO media_files (file_path, filename, file_size, created_at, deleted_at) VALUES
            ('/lib/Clock/live.mkv', 'live.mkv', 123, '2027-01-15 08:00:00', NULL),
            ('/lib/Clock/deleted.mkv', 'deleted.mkv', 999, '2027-01-15 08:00:00', '2027-02-15 08:00:00')");
        $repo = $this->makeRepo();
        foreach ([1800000000, 1700000000] as $now) {
            FolderGrowthClock::$now = $now;
            $result = $repo->fetchFolderGrowth('/lib/Clock', 'year', FolderGrowthBasis::DateFound);
            self::assertTrue($result->isSuccess());
            $last = $this->lastBucket($result->getValue()['buckets']);
            self::assertSame([1, 123, $now], [$last['file_count'], $last['total_size_bytes'], $last['end_at_ts']]);
            if ($now === 1700000000) {
                // 2023-11-14 UTC falls in the calendar year that opens on 2023-01-01.
                self::assertSame(1672531200, $last['start_at_ts']);
            }
        }
    }

    private function makeRepo(string $timezone = 'UTC'): FolderGrowthRepository
    {
        $libraryDb = self::createStub(MainDatabase::class);
        $libraryDb->method('getDb')->willReturn($this->db);

        return new FolderGrowthRepository(
            new \App\Core\Utils\SystemMonotonicClock(),
            $libraryDb,
            self::createStub(LoggerInterface::class),
            new SqliteRunnerFactory(),
            self::dateFormatterFactory($timezone),
        );
    }

    private static function dateFormatterFactory(string $timezone): DateFormatterFactory
    {
        $config = self::createStub(Config::class);
        $config->method('settingString')->willReturnCallback(
            static fn(string $key): string => $key === 'general.timezone' ? $timezone : 'iso',
        );

        return new DateFormatterFactory($config, new AutomaticSettings());
    }

    private function createMainDatabase(): MainDatabase
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->tempDir);

        return new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
    }

    // fetchFolderGrowth. ESCAPE clause regression

    public function testFetchFolderGrowthDoesNotFailOnEscapeClause(): void
    {
        // Underscore in the folder name forces the LIKE ESCAPE path to matter.
        // Regression: the query was a nowdoc with ESCAPE '\\' (two chars), which
        // SQLite rejects with "ESCAPE expression must be a single character".
        $folder = '/lib/My_Show (2009)';
        $this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, created_at)
                          VALUES (100, '{$folder}/S2009E01.mkv', 'S2009E01.mkv', 'mkv', 1000, '2026-01-01 00:00:00')");
        $this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, created_at)
                          VALUES (101, '{$folder}/S2009E02.mkv', 'S2009E02.mkv', 'mkv', 2000, '2026-01-02 00:00:00')");
        // A decoy under a similarly-named folder where '_' would match as a
        // wildcard if it were not escaped.
        $this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, created_at)
                          VALUES (102, '/lib/MyXShow (2009)/other.mkv', 'other.mkv', 'mkv', 9999, '2026-01-01 00:00:00')");

        $repo = $this->makeRepo();
        $result = $repo->fetchFolderGrowth($folder, 'month', FolderGrowthBasis::DateFound);

        $this->assertTrue($result->isSuccess(), 'fetchFolderGrowth must not fail on the ESCAPE clause.');
        $payload = $result->getValue();
        $this->assertNotEmpty($payload['buckets']);

        // The decoy (MyXShow) must not be counted. The underscore was escaped.
        $maxSize = 0;
        foreach ($payload['buckets'] as $bucket) {
            $maxSize = max($maxSize, (int) $bucket['total_size_bytes']);
        }
        $this->assertSame(3000, $maxSize, 'Only the two in-folder files (1000 + 2000) should be counted.');
    }

    // fetchFolderGrowth. Future/skewed created_at regression

    public function testFetchFolderGrowthCountsLiveFilesWithFutureCreatedAt(): void
    {
        // Wall-clock-skew regression. A live file can carry a created_at a few
        // hours ahead of this request's clock (near-simultaneous scan + view).
        // Such a row used to map past the final bucket and be silently dropped,
        // so a folder full of live files reported "0 files / 0 B". The row must
        // still be counted (pinned to now).
        $folder = '/lib/Future Show (2026)';
        $future = gmdate('Y-m-d H:i:s', self::NOW + 7200); // 2h ahead of "now"
        $this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, created_at)
                          VALUES (200, '{$folder}/S01E01.mkv', 'S01E01.mkv', 'mkv', 4096, '{$future}')");

        $repo = $this->makeRepo();
        $result = $repo->fetchFolderGrowth($folder, 'week', FolderGrowthBasis::DateFound);

        $this->assertTrue($result->isSuccess());
        $payload = $result->getValue();
        $this->assertNotEmpty($payload['buckets']);

        $maxFiles = 0;
        $maxSize = 0;
        foreach ($payload['buckets'] as $bucket) {
            $maxFiles = max($maxFiles, (int) $bucket['file_count']);
            $maxSize = max($maxSize, (int) $bucket['total_size_bytes']);
        }
        $this->assertSame(1, $maxFiles, 'A live file with a future created_at must still be counted.');
        $this->assertSame(4096, $maxSize, 'The future-dated file size must be included.');
    }

    // fetchFolderGrowth. Point-in-time (snapshot-at-bucket-end) semantics

    public function testFetchFolderGrowthDoesNotCountAVersionReplacedWithinAPeriod(): void
    {
        // The Jaadugar case: two live files plus a version that was created and
        // replaced (soft-deleted) seconds later, all in the current week. Under
        // lifetime-overlap counting the churned version inflated the bucket to 3
        // files. Point-in-time semantics (live at the bucket's end) must report
        // only the 2 that survive. And never leak the replaced file's size.
        $folder = '/lib/Churn Show (2026)';
        $now = self::NOW;
        $liveA = gmdate('Y-m-d H:i:s', $now - 3600);
        $liveB = gmdate('Y-m-d H:i:s', $now - 3600);
        $churnCreated = gmdate('Y-m-d H:i:s', $now - 7200);
        $churnDeleted = gmdate('Y-m-d H:i:s', $now - 7000);

        $this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, created_at) VALUES
            (300, '{$folder}/A.mkv', 'A.mkv', 'mkv', 1000, '{$liveA}'),
            (301, '{$folder}/B.mkv', 'B.mkv', 'mkv', 2000, '{$liveB}')");
        $this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, created_at, deleted_at, deleted_reason)
            VALUES (302, '{$folder}/A.mkv', 'A.mkv', 'mkv', 999999, '{$churnCreated}', '{$churnDeleted}', 'replaced')");

        $result = $this->makeRepo()->fetchFolderGrowth($folder, 'week', FolderGrowthBasis::DateFound);
        $this->assertTrue($result->isSuccess());
        $buckets = $result->getValue()['buckets'];
        $this->assertNotEmpty($buckets);

        $last = $this->lastBucket($buckets);
        $this->assertSame(2, (int) $last['file_count'], 'Only the two surviving files count at the period end.');
        $this->assertSame(3000, (int) $last['total_size_bytes'], 'The replaced version must not inflate the size.');

        $maxFiles = 0;
        foreach ($buckets as $bucket) {
            $maxFiles = max($maxFiles, (int) $bucket['file_count']);
        }
        $this->assertSame(2, $maxFiles, 'No bucket may ever show the churned 3rd file.');
    }

    public function testFetchFolderGrowthShowsReplacementNotBothAcrossBuckets(): void
    {
        // File A lives days -5..-2, then is replaced by B (created day -2, live).
        // At no snapshot are both present: early days show A, later days show B.
        $folder = '/lib/Swap Show (2026)';
        $now = self::NOW;
        $aCreated = gmdate('Y-m-d H:i:s', $now - 5 * 86400);
        $aDeleted = gmdate('Y-m-d H:i:s', $now - 2 * 86400);
        $bCreated = gmdate('Y-m-d H:i:s', $now - 2 * 86400);

        $this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, created_at, deleted_at, deleted_reason)
            VALUES (310, '{$folder}/A.mkv', 'A.mkv', 'mkv', 1000, '{$aCreated}', '{$aDeleted}', 'replaced')");
        $this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, created_at)
            VALUES (311, '{$folder}/B.mkv', 'B.mkv', 'mkv', 2000, '{$bCreated}')");

        $result = $this->makeRepo()->fetchFolderGrowth($folder, 'day', FolderGrowthBasis::DateFound);
        $this->assertTrue($result->isSuccess());
        $buckets = $result->getValue()['buckets'];

        foreach ($buckets as $bucket) {
            $this->assertLessThanOrEqual(1, (int) $bucket['file_count'], 'A and B must never be counted together.');
            $this->assertNotSame(3000, (int) $bucket['total_size_bytes'], 'Sizes of A and B must never sum.');
        }
        $last = $this->lastBucket($buckets);
        $this->assertSame(1, (int) $last['file_count']);
        $this->assertSame(2000, (int) $last['total_size_bytes'], 'The final bucket is the current live file, B.');
    }

    public function testFetchFolderGrowthFinalBucketEqualsLiveStateForEveryGranularity(): void
    {
        // Invariant: the last bucket is always the folder's current on-disk state
        // (its end is now), regardless of the requested granularity.
        $folder = '/lib/Invariant Show (2026)';
        $now = self::NOW;
        $live1 = gmdate('Y-m-d H:i:s', $now - 10 * 86400);
        $live2 = gmdate('Y-m-d H:i:s', $now - 3 * 86400);
        $gone = gmdate('Y-m-d H:i:s', $now - 40 * 86400);
        $goneDeleted = gmdate('Y-m-d H:i:s', $now - 20 * 86400);

        $this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, created_at) VALUES
            (320, '{$folder}/L1.mkv', 'L1.mkv', 'mkv', 1500, '{$live1}'),
            (321, '{$folder}/L2.mkv', 'L2.mkv', 'mkv', 2500, '{$live2}')");
        $this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, created_at, deleted_at, deleted_reason)
            VALUES (322, '{$folder}/Old.mkv', 'Old.mkv', 'mkv', 9000, '{$gone}', '{$goneDeleted}', 'removed')");

        foreach (['day', 'week', 'month', 'year'] as $granularity) {
            $result = $this->makeRepo()->fetchFolderGrowth($folder, $granularity, FolderGrowthBasis::DateFound);
            $this->assertTrue($result->isSuccess(), $granularity);
            $buckets = $result->getValue()['buckets'];
            $last = $this->lastBucket($buckets);
            $this->assertSame(2, (int) $last['file_count'], "final bucket live count ({$granularity})");
            $this->assertSame(4000, (int) $last['total_size_bytes'], "final bucket live size ({$granularity})");
        }
    }

    public function testFetchFolderGrowthTreatsFutureDeletedAtAsAlreadyGone(): void
    {
        // A row carrying deleted_at *is* deleted; a value ahead of now is skew,
        // not "still live". It must be clamped to now and excluded from the
        // current bucket, leaving only the genuinely live file.
        $folder = '/lib/Skew Delete (2026)';
        $now = self::NOW;
        $live = gmdate('Y-m-d H:i:s', $now - 3600);
        $goneCreated = gmdate('Y-m-d H:i:s', $now - 7200);
        $goneDeletedFuture = gmdate('Y-m-d H:i:s', $now + 7200); // 2h ahead

        $this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, created_at)
            VALUES (330, '{$folder}/Live.mkv', 'Live.mkv', 'mkv', 1234, '{$live}')");
        $this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, created_at, deleted_at, deleted_reason)
            VALUES (331, '{$folder}/Gone.mkv', 'Gone.mkv', 'mkv', 555555, '{$goneCreated}', '{$goneDeletedFuture}', 'replaced')");

        $result = $this->makeRepo()->fetchFolderGrowth($folder, 'week', FolderGrowthBasis::DateFound);
        $this->assertTrue($result->isSuccess());
        $buckets = $result->getValue()['buckets'];
        $last = $this->lastBucket($buckets);
        $this->assertSame(1, (int) $last['file_count'], 'The future-deleted file is gone as of now.');
        $this->assertSame(1234, (int) $last['total_size_bytes'], 'Its size must not appear in the current bucket.');
    }

    // fetchFolderGrowth. Streaming accumulator regressions

    public function testFetchFolderGrowthTreatsEpochDeletedAtAsDeletedNotLive(): void
    {
        // The rows are accumulated as three parallel int lists, so "still live"
        // needs an in-band marker. It must NOT be 0: `deleted_at` of the epoch
        // parses to exactly 0, and a 0 sentinel would silently promote a deleted
        // file back to live and count it in every bucket. Such a row is deleted
        // long before any in-range snapshot, so it must be invisible instead.
        $folder = '/lib/Epoch Delete (2026)';
        $now = self::NOW;
        $live = gmdate('Y-m-d H:i:s', $now - 3600);

        $this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, created_at)
            VALUES (340, '{$folder}/Live.mkv', 'Live.mkv', 'mkv', 1234, '{$live}')");
        $this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, created_at, deleted_at, deleted_reason)
            VALUES (341, '{$folder}/Epoch.mkv', 'Epoch.mkv', 'mkv', 999999, '1970-01-01 00:00:00', '1970-01-01 00:00:00', 'replaced')");

        $result = $this->makeRepo()->fetchFolderGrowth($folder, 'week', FolderGrowthBasis::DateFound);
        $this->assertTrue($result->isSuccess());
        $buckets = $result->getValue()['buckets'];

        // Buckets before the live file was created are legitimately empty; what
        // matters is that the epoch row is never counted in any of them.
        foreach ($buckets as $bucket) {
            $this->assertLessThanOrEqual(1, (int) $bucket['file_count'], 'An epoch-deleted row must never count as live.');
            $this->assertLessThanOrEqual(1234, (int) $bucket['total_size_bytes'], 'Its size must never appear.');
        }

        $last = $this->lastBucket($buckets);
        $this->assertSame(1, (int) $last['file_count'], 'Only the live file survives to the current snapshot.');
        $this->assertSame(1234, (int) $last['total_size_bytes'], 'The epoch-deleted size must not be added.');
    }

    public function testFetchFolderGrowthSkipsRowsWithUnparseableCreatedAt(): void
    {
        // An unparseable created_at yields no timestamp, so the row cannot be
        // placed in a bucket and is skipped. And, because the parse is memoized
        // per call, a miss must never be cached as though it were a real value.
        // Repeated here so a broken memo would count the row on the 2nd+ hit.
        $folder = '/lib/Garbage Stamp (2026)';
        $live = gmdate('Y-m-d H:i:s', self::NOW - 3600);

        $this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, created_at)
            VALUES (350, '{$folder}/Live.mkv', 'Live.mkv', 'mkv', 1000, '{$live}')");
        $this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, created_at) VALUES
            (351, '{$folder}/Bad1.mkv', 'Bad1.mkv', 'mkv', 500000, 'not-a-date'),
            (352, '{$folder}/Bad2.mkv', 'Bad2.mkv', 'mkv', 500000, 'not-a-date'),
            (353, '{$folder}/Bad3.mkv', 'Bad3.mkv', 'mkv', 500000, 'not-a-date')");

        $result = $this->makeRepo()->fetchFolderGrowth($folder, 'week', FolderGrowthBasis::DateFound);
        $this->assertTrue($result->isSuccess());

        $last = $this->lastBucket($result->getValue()['buckets']);
        $this->assertSame(1, (int) $last['file_count'], 'Only the one parseable row counts.');
        $this->assertSame(1000, (int) $last['total_size_bytes'], 'Unparseable rows contribute no size.');
    }

    public function testFetchFolderGrowthMemoizedTimestampsMatchDistinctOnes(): void
    {
        // The parse memo keys on the raw column string, so heavily repeated
        // stamps (a scan writes one second across thousands of files) take the
        // cached path while unique ones do not. Both must produce the same
        // totals. A memo that returned a neighboring row's timestamp would
        // still look plausible per-bucket, so assert the shared stamp against a
        // distinct-stamp twin of the same shape.
        $now = self::NOW;
        $shared = gmdate('Y-m-d H:i:s', $now - 3600);

        $sharedFolder = '/lib/Shared Stamp (2026)';
        $distinctFolder = '/lib/Distinct Stamp (2026)';
        for ($i = 0; $i < 25; $i++) {
            $id = 400 + $i;
            $this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, created_at)
                VALUES ({$id}, '{$sharedFolder}/F{$i}.mkv', 'F{$i}.mkv', 'mkv', 100, '{$shared}')");

            // Same hour, but every row a different second to all cache misses.
            $unique = gmdate('Y-m-d H:i:s', $now - 3600 + $i);
            $otherId = 500 + $i;
            $this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, created_at)
                VALUES ({$otherId}, '{$distinctFolder}/F{$i}.mkv', 'F{$i}.mkv', 'mkv', 100, '{$unique}')");
        }

        $sharedResult = $this->makeRepo()->fetchFolderGrowth($sharedFolder, 'week', FolderGrowthBasis::DateFound);
        $distinctResult = $this->makeRepo()->fetchFolderGrowth($distinctFolder, 'week', FolderGrowthBasis::DateFound);
        $this->assertTrue($sharedResult->isSuccess());
        $this->assertTrue($distinctResult->isSuccess());

        $sharedLast = $this->lastBucket($sharedResult->getValue()['buckets']);
        $distinctLast = $this->lastBucket($distinctResult->getValue()['buckets']);

        $this->assertSame(25, (int) $sharedLast['file_count'], 'Every repeated-stamp row must be counted once.');
        $this->assertSame(2500, (int) $sharedLast['total_size_bytes'], 'Repeated stamps must not drop or double sizes.');
        $this->assertSame(
            (int) $distinctLast['file_count'],
            (int) $sharedLast['file_count'],
            'Cached and uncached timestamp paths must agree on the count.',
        );
        $this->assertSame(
            (int) $distinctLast['total_size_bytes'],
            (int) $sharedLast['total_size_bytes'],
            'Cached and uncached timestamp paths must agree on the size.',
        );
    }

    // fetchFolderGrowth. Calendar periods

    /**
     * Each granularity charts calendar periods: days from local midnight, weeks from
     * Monday, months from the 1st and years from January 1. The day, week and month charts
     * cover a fixed count of periods ending with the current one, and the year chart starts
     * at the oldest row's year. Every period ends one second before the next starts.
     */
    #[DataProvider('folderGrowthGranularities')]
    public function testFetchFolderGrowthChartsCalendarPeriodsForEachGranularity(string $granularity, ?int $expectedPeriods): void
    {
        $folder = '/lib/Granularity Show (2026)';
        $now = self::NOW;
        $oldestOffset = 3 * 365 * 86400;
        $old = gmdate('Y-m-d H:i:s', $now - $oldestOffset);
        $recent = gmdate('Y-m-d H:i:s', $now - 86400);

        $this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, created_at) VALUES
            (340, '{$folder}/Old.mkv', 'Old.mkv', 'mkv', 1000, '{$old}'),
            (341, '{$folder}/New.mkv', 'New.mkv', 'mkv', 2000, '{$recent}')");

        $result = $this->makeRepo()->fetchFolderGrowth($folder, $granularity, FolderGrowthBasis::DateFound);
        $this->assertTrue($result->isSuccess(), $granularity);
        $value = $result->getValue();

        $this->assertSame($folder, $value['path']);
        $this->assertSame($granularity, $value['granularity']);

        $buckets = $value['buckets'];
        if ($expectedPeriods === null) {
            $this->assertSame(gmmktime(0, 0, 0, 1, 1, (int) gmdate('Y', $now - $oldestOffset)), $buckets[0]['start_at_ts'], 'The year chart starts at the oldest row.');
            $this->assertNull($value['baseline'], 'Nothing predates the year chart.');
        } else {
            $this->assertCount($expectedPeriods, $buckets, "period count ({$granularity})");
            $this->assertSame(['file_count' => 1, 'total_size_bytes' => 1000], $value['baseline'], 'The old file predates the chart.');
        }

        $bucketTotal = count($buckets);
        foreach ($buckets as $index => $bucket) {
            $start = $bucket['start_at_ts'];
            $this->assertSame($index, $bucket['index']);
            $this->assertSame('00:00:00', gmdate('H:i:s', $start), "bucket {$index} starts at midnight ({$granularity})");
            match ($granularity) {
                'week' => $this->assertSame('1', gmdate('N', $start), "bucket {$index} starts on a Monday"),
                'month' => $this->assertSame('01', gmdate('d', $start), "bucket {$index} starts on the 1st"),
                'year' => $this->assertSame('01-01', gmdate('m-d', $start), "bucket {$index} starts on January 1"),
                default => null,
            };
            if ($index < $bucketTotal - 1) {
                $this->assertSame($buckets[$index + 1]['start_at_ts'] - 1, $bucket['end_at_ts'], "bucket {$index} end ({$granularity})");
            }
        }

        $last = $this->lastBucket($buckets);
        $this->assertGreaterThanOrEqual($now, $last['end_at_ts']);
        $this->assertSame(2, $last['file_count'], "final bucket count ({$granularity})");
        $this->assertSame(3000, $last['total_size_bytes'], "final bucket size ({$granularity})");
    }

    /** @return array<string, array{string, int|null}> */
    public static function folderGrowthGranularities(): array
    {
        return [
            'day'   => ['day', 30],
            'week'  => ['week', 12],
            'month' => ['month', 12],
            'year'  => ['year', null],
        ];
    }

    public function testFetchFolderGrowthCutsPeriodsAtTheConfiguredZonesMidnight(): void
    {
        // 2025-01-01 03:00 UTC is still December 31, 2024 in Los Angeles, so the file
        // belongs to 2024 there and to 2025 in UTC.
        $folder = '/lib/Zone Show (2024)';
        $this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, created_at) VALUES
            (360, '{$folder}/Old.mkv', 'Old.mkv', 'mkv', 100, '2024-06-15 12:00:00'),
            (361, '{$folder}/Edge.mkv', 'Edge.mkv', 'mkv', 50, '2025-01-01 03:00:00')");

        // Midnight Pacific on January 1, 2024 and 2025 is 08:00 UTC.
        $local = $this->addedBytesByStart($this->makeRepo('America/Los_Angeles')->fetchFolderGrowth($folder, 'year', FolderGrowthBasis::DateFound)->getValue()['buckets']);
        $this->assertSame(150, $local[1704096000] ?? null, 'Both files arrive in 2024, Pacific time.');
        $this->assertSame(0, $local[1735718400] ?? null, 'Nothing arrives in 2025, Pacific time.');

        $utc = $this->addedBytesByStart($this->makeRepo()->fetchFolderGrowth($folder, 'year', FolderGrowthBasis::DateFound)->getValue()['buckets']);
        $this->assertSame(100, $utc[gmmktime(0, 0, 0, 1, 1, 2024)] ?? null);
        $this->assertSame(50, $utc[gmmktime(0, 0, 0, 1, 1, 2025)] ?? null, 'The edge file arrives in 2025 in UTC.');
    }

    public function testFetchFolderGrowthSplitsEachPeriodIntoAddedAndRemoved(): void
    {
        // An upgrade swaps a 1000-byte version for a 3000-byte one, and a new episode
        // arrives on the same day. The size grows by 2500 while 3500 bytes arrived.
        $folder = '/lib/Flow Show (2026)';
        $today = intdiv(self::NOW, 86400) * 86400;
        $old = gmdate('Y-m-d H:i:s', $today - 40 * 86400);
        $swapDay = $today - 2 * 86400;
        $at = static fn(int $seconds): string => gmdate('Y-m-d H:i:s', $swapDay + $seconds);
        $goneAt = gmdate('Y-m-d H:i:s', $today - 35 * 86400);

        $this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, created_at, deleted_at, deleted_reason) VALUES
            (370, '{$folder}/E01.mkv', 'E01.mkv', 'mkv', 1000, '{$old}', '{$at(3600)}', 'missing'),
            (371, '{$folder}/E01-upgrade.mkv', 'E01-upgrade.mkv', 'mkv', 3000, '{$at(3500)}', NULL, NULL),
            (372, '{$folder}/E02.mkv', 'E02.mkv', 'mkv', 500, '{$at(7200)}', NULL, NULL),
            (373, '{$folder}/Gone.mkv', 'Gone.mkv', 'mkv', 9000, '{$old}', '{$goneAt}', 'missing'),
            (374, '{$folder}/Churn.mkv', 'Churn.mkv', 'mkv', 7000, '{$at(60)}', '{$at(120)}', 'processed')");

        $value = $this->makeRepo()->fetchFolderGrowth($folder, 'day', FolderGrowthBasis::DateFound)->getValue();
        $this->assertSame(['file_count' => 1, 'total_size_bytes' => 1000], $value['baseline'], 'Gone.mkv left before the chart starts.');

        $swap = null;
        foreach ($value['buckets'] as $bucket) {
            if ($bucket['start_at_ts'] === $swapDay) {
                $swap = $bucket;
            }
        }
        $this->assertNotNull($swap);
        $this->assertSame(
            [2, 3500, 2, 3500, 1, 1000],
            [$swap['file_count'], $swap['total_size_bytes'], $swap['added_files'], $swap['added_bytes'], $swap['removed_files'], $swap['removed_bytes']],
            'The churned version shows in neither column.',
        );

        $previous = $value['baseline']['total_size_bytes'];
        foreach ($value['buckets'] as $bucket) {
            $this->assertSame($previous + $bucket['added_bytes'] - $bucket['removed_bytes'], $bucket['total_size_bytes'], 'Added minus removed is the net change.');
            $previous = $bucket['total_size_bytes'];
        }
    }

    public function testFetchFolderGrowthCountsARemovalInTheFirstPeriodAgainstTheBaseline(): void
    {
        $folder = '/lib/First Period (2026)';
        $today = intdiv(self::NOW, 86400) * 86400;
        $currentWeek = $today - ((int) gmdate('N', $today) - 1) * 86400;
        $firstWeek = $currentWeek - 11 * 7 * 86400;
        $old = gmdate('Y-m-d H:i:s', $firstWeek - 30 * 86400);
        $deleted = gmdate('Y-m-d H:i:s', $firstWeek + 86400);

        $this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, created_at, deleted_at, deleted_reason) VALUES
            (380, '{$folder}/Kept.mkv', 'Kept.mkv', 'mkv', 100, '{$old}', NULL, NULL),
            (381, '{$folder}/Dropped.mkv', 'Dropped.mkv', 'mkv', 400, '{$old}', '{$deleted}', 'missing')");

        $value = $this->makeRepo()->fetchFolderGrowth($folder, 'week', FolderGrowthBasis::DateFound)->getValue();
        $this->assertSame(['file_count' => 2, 'total_size_bytes' => 500], $value['baseline']);
        $first = $value['buckets'][0];
        $this->assertSame($firstWeek, $first['start_at_ts']);
        $this->assertSame(
            [1, 100, 0, 1, 400],
            [$first['file_count'], $first['total_size_bytes'], $first['added_files'], $first['removed_files'], $first['removed_bytes']],
        );
    }

    /** A title counts while any of its files is live, and a file with no title counts for none. */
    public function testFetchFolderGrowthCountsTheTitlesLiveAtEachPeriodsEnd(): void
    {
        $this->db->exec('INSERT INTO media_items (id, media_title_id) VALUES (1, 7), (2, 7), (3, 8)');
        $this->db->exec("INSERT INTO media_files (media_item_id, file_path, filename, file_size, created_at, deleted_at) VALUES
            (1, '/lib/T/a.mkv', 'a.mkv', 1, '2026-08-02 00:00:00', '2026-10-02 00:00:00'),
            (2, '/lib/T/b.mkv', 'b.mkv', 1, '2026-09-02 00:00:00', NULL),
            (3, '/lib/T/c.mkv', 'c.mkv', 1, '2026-09-03 00:00:00', '2026-11-02 00:00:00'),
            (NULL, '/lib/T/d.mkv', 'd.mkv', 1, '2026-09-03 00:00:00', NULL)");

        foreach ([FolderGrowthBasis::DateFound, FolderGrowthBasis::FileDate] as $basis) {
            $result = $this->makeRepo()->fetchFolderGrowth('/lib/T', 'month', $basis);
            self::assertTrue($result->isSuccess());
            self::assertSame([1, 2, 2, 1], array_column($result->getValue()['buckets'], 'title_count'), $basis->value);
        }
    }

    public function testFetchFolderGrowthFallsBackToWeeklyForAnUnknownGranularity(): void
    {
        $folder = '/lib/Unknown Granularity (2026)';
        $created = gmdate('Y-m-d H:i:s', self::NOW - 86400);
        $this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, created_at)
            VALUES (345, '{$folder}/A.mkv', 'A.mkv', 'mkv', 1000, '{$created}')");

        $result = $this->makeRepo()->fetchFolderGrowth($folder, 'fortnight', FolderGrowthBasis::DateFound);
        $this->assertTrue($result->isSuccess());
        $this->assertSame('week', $result->getValue()['granularity']);
        foreach ($result->getValue()['buckets'] as $bucket) {
            $this->assertSame('1', gmdate('N', $bucket['start_at_ts']), 'A week period opens on a Monday.');
        }
    }

    public function testTheFileDateBasisDatesAFileByItsModificationTime(): void
    {
        // Found today: one written 20 days ago, one edited after an earlier scan found it,
        // and one with no modification time.
        $folder = '/lib/File Dates (2026)';
        $today = intdiv(self::NOW, 86400) * 86400;
        $foundToday = gmdate('Y-m-d H:i:s', $today);
        $foundEarlier = gmdate('Y-m-d H:i:s', $today - 6 * 86400);
        $written = $today - 20 * 86400 + 3600;
        $editedLater = $today - 3 * 86400;

        $this->db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES
            (400, 40, '{$folder}/Old.mkv', 'Old.mkv', 'mkv', 100, {$written}, '{$foundToday}'),
            (401, 41, '{$folder}/Edited.mkv', 'Edited.mkv', 'mkv', 200, {$editedLater}, '{$foundEarlier}'),
            (402, 42, '{$folder}/Undated.mkv', 'Undated.mkv', 'mkv', 400, 0, '{$foundToday}')");

        $value = $this->makeRepo()->fetchFolderGrowth($folder, 'day', FolderGrowthBasis::FileDate)->getValue();
        $this->assertSame('file', $value['basis']);
        $added = $this->addedBytesByStart($value['buckets']);
        $this->assertSame(100, $added[$today - 20 * 86400]);
        $this->assertSame(200, $added[$today - 6 * 86400], 'A file never arrives after the scan that found it.');
        $this->assertSame(400, $added[$today]);

        $found = $this->addedBytesByStart($this->makeRepo()->fetchFolderGrowth($folder, 'day', FolderGrowthBasis::DateFound)->getValue()['buckets']);
        $this->assertSame([$today - 6 * 86400 => 200, $today => 500], array_filter($found));
    }

    public function testTheFileDateBasisRetiresAReplacedVersionWhenItsReplacementArrives(): void
    {
        // An occasional run: the episode was upgraded 10 days ago and today's scan records
        // both sides. The item's cover left today with no image to replace it, so it keeps
        // the scan date rather than pairing with the episode.
        $folder = '/lib/Upgrade Show (2026)';
        $today = intdiv(self::NOW, 86400) * 86400;
        $longAgo = $today - 25 * 86400;
        $firstScan = gmdate('Y-m-d H:i:s', $longAgo);
        $scan = gmdate('Y-m-d H:i:s', $today);
        $upgraded = $today - 10 * 86400 + 600;

        $this->db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at, deleted_reason) VALUES
            (410, 50, '{$folder}/E01 720p.mkv', 'E01 720p.mkv', 'mkv', 1000, {$longAgo}, '{$firstScan}', '{$scan}', 'missing'),
            (411, 50, '{$folder}/E01 1080p.mp4', 'E01 1080p.mp4', 'mp4', 3000, {$upgraded}, '{$scan}', NULL, NULL),
            (412, 50, '{$folder}/cover.jpg', 'cover.jpg', 'jpg', 50, {$longAgo}, '{$firstScan}', '{$scan}', 'missing')");

        $fileDate = $this->makeRepo()->fetchFolderGrowth($folder, 'day', FolderGrowthBasis::FileDate)->getValue();
        $byStart = array_column($fileDate['buckets'], null, 'start_at_ts');
        $swap = $byStart[$today - 10 * 86400];
        $this->assertSame(
            [2, 3050, 1, 3000, 1, 1000],
            [$swap['file_count'], $swap['total_size_bytes'], $swap['added_files'], $swap['added_bytes'], $swap['removed_files'], $swap['removed_bytes']],
            'The old version leaves the day its replacement arrived, an mp4 replacing an mkv included.',
        );
        $this->assertSame([0, 0, 1, 50], [$byStart[$today]['added_files'], $byStart[$today]['added_bytes'], $byStart[$today]['removed_files'], $byStart[$today]['removed_bytes']]);
        foreach ($fileDate['buckets'] as $bucket) {
            $this->assertLessThanOrEqual(2, $bucket['file_count'], 'Both versions never count at once.');
        }

        $dateFound = $this->makeRepo()->fetchFolderGrowth($folder, 'day', FolderGrowthBasis::DateFound)->getValue();
        $this->assertSame([1, 3000, 2, 1050], [
            $this->lastBucket($dateFound['buckets'])['added_files'],
            $this->lastBucket($dateFound['buckets'])['added_bytes'],
            $this->lastBucket($dateFound['buckets'])['removed_files'],
            $this->lastBucket($dateFound['buckets'])['removed_bytes'],
        ], 'Date found puts both sides on the scan date.');
        $this->assertSame(
            array_intersect_key($this->lastBucket($dateFound['buckets']), ['file_count' => 0, 'total_size_bytes' => 0]),
            array_intersect_key($this->lastBucket($fileDate['buckets']), ['file_count' => 0, 'total_size_bytes' => 0]),
            'Both bases agree on the current period.',
        );
    }

    public function testTheFileDateBasisKeepsTheScanDateForAMoveAndADistantReappearance(): void
    {
        // A move keeps its file date, so it is no newer than the version it replaced. A copy
        // restored from a backup is found days after the removal, outside the window.
        $folder = '/lib/Moves (2026)';
        $today = intdiv(self::NOW, 86400) * 86400;
        $longAgo = $today - 28 * 86400;
        $firstScan = gmdate('Y-m-d H:i:s', $longAgo);
        $movedAt = gmdate('Y-m-d H:i:s', $today - 4 * 86400);
        $removedAt = gmdate('Y-m-d H:i:s', $today - 12 * 86400);
        $restoredAt = gmdate('Y-m-d H:i:s', $today - 2 * 86400);
        $backupDate = $today - 20 * 86400;

        $this->db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at, deleted_reason) VALUES
            (420, 60, '{$folder}/A.mkv', 'A.mkv', 'mkv', 100, {$longAgo}, '{$firstScan}', '{$movedAt}', 'moved'),
            (421, 60, '{$folder}/Season 1/A.mkv', 'A.mkv', 'mkv', 100, {$longAgo}, '{$movedAt}', NULL, NULL),
            (422, 61, '{$folder}/B.mkv', 'B.mkv', 'mkv', 500, {$longAgo}, '{$firstScan}', '{$removedAt}', 'missing'),
            (423, 61, '{$folder}/B restored.mkv', 'B restored.mkv', 'mkv', 500, {$backupDate}, '{$restoredAt}', NULL, NULL)");

        $value = $this->makeRepo()->fetchFolderGrowth($folder, 'day', FolderGrowthBasis::FileDate)->getValue();
        $removed = array_filter(array_column($value['buckets'], 'removed_bytes', 'start_at_ts'));
        $this->assertSame([$today - 12 * 86400 => 500, $today - 4 * 86400 => 100], $removed);
    }

    /**
     * @param list<array{start_at_ts: int, added_bytes: int}> $buckets
     * @return array<int, int>
     */
    private function addedBytesByStart(array $buckets): array
    {
        return array_column($buckets, 'added_bytes', 'start_at_ts');
    }

    /**
     * The final bucket. The current on-disk snapshot. Captured through
     * iteration to stay PHPStan-clean (no offset access on a possibly-empty list).
     *
     * @param list<array{index: int, start_at_ts: int, end_at_ts: int, file_count: int, total_size_bytes: int, added_files: int, added_bytes: int, removed_files: int, removed_bytes: int}> $buckets
     * @return array{index: int, start_at_ts: int, end_at_ts: int, file_count: int, total_size_bytes: int, added_files: int, added_bytes: int, removed_files: int, removed_bytes: int}
     */
    private function lastBucket(array $buckets): array
    {
        $last = null;
        foreach ($buckets as $last) {
        }
        self::assertNotNull($last, 'expected at least one bucket');

        return $last;
    }
}
