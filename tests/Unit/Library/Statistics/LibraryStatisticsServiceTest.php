<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Statistics;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\LanguageUtils;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Statistics\LibraryStatisticsCache;
use App\Library\Statistics\LibraryStatisticsCalculator;
use App\Library\Statistics\LibraryStatisticsService;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\ProvidesDefaultExtensionGroups;

/**
 * Covers the orchestration decisions of {@see LibraryStatisticsService}: which of
 * cache-hit / recompute / serve-stale / aggregate it takes, and that it warms and
 * reports progress the way its system-task callers depend on.
 *
 * Division of doubles:
 *
 *  - The cache is a mock. It is the one lever that decides which branch runs
 *    (fresh hit, stale fallback, or nothing cached), and mocking it lets each test
 *    pin one cache state and also assert the negative: that a recompute branch
 *    never touched `save()`, or that a cache hit never recomputed. The payload
 *    contract test ({@see \Tests\Unit\Library\Statistics\LibraryStatisticsPayloadTest})
 *    already exercises the real cache end-to-end. Duplicating that here would only
 *    re-test the happy path and leave these branches uncovered.
 *  - The calculator is real over an in-memory schema. It is `final`, so PHPUnit
 *    cannot double it, and it does not need doubling. Its output is decided by the
 *    rows seeded here, so `computeStats()` and `getAllLibraryIds()` return genuine
 *    payloads rather than a mock's agreed answer. A cache-hit test seeds an empty
 *    database so a stray recompute would produce all-zeros, which is visibly not
 *    the cached sentinel. The differential proves the short-circuit.
 */
#[AllowMockObjectsWithoutExpectations]
final class LibraryStatisticsServiceTest extends TestCase
{
    use ProvidesDefaultExtensionGroups;

    private SqliteConnection $db;
    private LibraryStatisticsCache&MockObject $cache;
    private LoggerInterface&Stub $logger;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);

        $ddl = new SchemaDdlOperations($mainDatabase, self::createStub(LoggerInterface::class));
        (new CurrentSchema($mainDatabase, $ddl))->create();

        $this->logger = self::createStub(LoggerInterface::class);
        $this->cache = $this->createMock(LibraryStatisticsCache::class);
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    // getStats: single library

    /**
     * A fresh cache hit is served verbatim and never recomputed. The database is
     * empty, so any recompute would return all-zeros. The cached sentinel proves
     * the short-circuit fired.
     */
    public function testStopsBetweenLibrariesWithoutSavingAnIncompleteAggregate(): void
    {
        $this->seedOneLibraryWithOneTitle(1);
        $this->seedOneLibraryWithOneTitle(2);
        $this->cache->expects(self::once())->method('save')->with(1, self::isArray())->willReturn(Result::success());
        $this->cache->expects(self::never())->method('load');
        $stop = false;
        $result = $this->service()->computeAndSave(
            null,
            static function () use (&$stop): void {
                $stop = true;
            },
            static function () use (&$stop): bool {
                return $stop;
            },
        );
        self::assertSame([], $result);
    }

    public function testFreshCacheHitIsServedWithoutRecomputing(): void
    {
        $cached = ['title_count' => 42, 'computed_at' => '2026-07-17 00:00:00'];
        $this->cache->expects(self::once())->method('load')->with(1, 900)->willReturn($cached);
        $this->cache->expects(self::never())->method('save');

        $result = $this->service()->getStats(1, allowStale: false, ttlSeconds: 900);

        self::assertTrue($result->isSuccess());
        self::assertSame($cached, $result->getValue());
    }

    /**
     * On a cache miss the service recomputes live and writes the fresh payload back
     * under that library id.
     */
    public function testCacheMissRecomputesAndSaves(): void
    {
        $this->seedOneLibraryWithOneTitle(1);
        $this->cache->method('load')->willReturn(null);
        $this->cache->expects(self::once())->method('save')->with(1, self::isArray())->willReturn(Result::success());

        $result = $this->service()->getStats(1, false, 3600);

        self::assertTrue($result->isSuccess());
        $stats = $result->getValue();
        self::assertIsArray($stats);
        self::assertArrayHasKey('title_count', $stats);
        self::assertSame(1, $stats['title_count']);
    }

    /**
     * allowStale with a stale-but-present cache serves the raw blob immediately and
     * flags it `_is_stale` so the caller can trigger a background refresh, without
     * ever recomputing.
     */
    public function testAllowStaleServesRawCacheFlaggedStale(): void
    {
        $raw = ['title_count' => 7, 'computed_at' => '2020-01-01 00:00:00'];
        $this->cache->method('load')->willReturn(null);           // past TTL
        $this->cache->expects(self::once())->method('loadRaw')->with(1)->willReturn($raw);
        $this->cache->expects(self::never())->method('save');

        $result = $this->service()->getStats(1, allowStale: true, ttlSeconds: 3600);

        self::assertTrue($result->isSuccess());
        self::assertSame(['title_count' => 7, 'computed_at' => '2020-01-01 00:00:00', '_is_stale' => true], $result->getValue());
    }

    /**
     * allowStale with nothing cached at all returns the bare stale placeholder so
     * the panel still renders instantly. No recompute, no save.
     */
    public function testAllowStaleWithNoCacheReturnsStalePlaceholder(): void
    {
        $this->cache->method('load')->willReturn(null);
        $this->cache->method('loadRaw')->willReturn(null);
        $this->cache->expects(self::never())->method('save');

        $result = $this->service()->getStats(1, allowStale: true, ttlSeconds: 3600);

        self::assertTrue($result->isSuccess());
        self::assertSame(['_is_stale' => true], $result->getValue());
    }

    // getStats: all libraries (null)

    /**
     * With no libraries at all, "all libraries" recomputes live rather than
     * aggregating from (nonexistent) caches.
     */
    public function testAllLibrariesWithNoLibrariesComputesLive(): void
    {
        // Empty DB, so getAllLibraryIds() === []
        $result = $this->service()->getStats(null, false, 3600);

        self::assertTrue($result->isSuccess());
        $stats = $result->getValue();
        self::assertIsArray($stats);
        self::assertArrayHasKey('title_count', $stats);
        self::assertSame(0, $stats['title_count']);
    }

    /**
     * With no libraries and allowStale, the live compute is skipped, and the result
     * must not be flagged stale.
     *
     * Staleness is a promise that recomputing would help. With no library rows there
     * is nowhere to write a payload (the blob lives in `libraries.statistics`), so a
     * stats run cannot ever clear the flag. Returning `_is_stale` made the panel's
     * stale branch launch a task whose completion re-renders the panel: a self-feeding
     * loop that spawned a worker every ~170ms for as long as /media was open, each
     * one reporting "0 titles, 0 files".
     */
    public function testAllLibrariesWithNoLibrariesAllowStaleIsEmptyAndNotStale(): void
    {
        $result = $this->service()->getStats(null, allowStale: true, ttlSeconds: 3600);

        self::assertTrue($result->isSuccess());
        self::assertSame([], $result->getValue());
    }

    /**
     * "All libraries" over real libraries whose per-library caches are all empty:
     * every recursive getStats(id, allowStale) yields a stale placeholder, so the
     * aggregate is flagged `_is_stale` and carries no numbers.
     */
    public function testAllLibrariesAggregateFlagsStaleWhenEveryCacheIsCold(): void
    {
        $this->seedOneLibraryWithOneTitle(1);
        $this->seedOneLibraryWithOneTitle(2);
        $this->cache->method('load')->willReturn(null);
        $this->cache->method('loadRaw')->willReturn(null);

        $result = $this->service()->getStats(null, allowStale: true, ttlSeconds: 3600);

        self::assertTrue($result->isSuccess());
        $stats = $result->getValue();
        self::assertIsArray($stats);
        self::assertArrayHasKey('_is_stale', $stats);
        self::assertTrue($stats['_is_stale']);
        // allowStale aggregate with no data must not fabricate counts.
        self::assertArrayNotHasKey('title_count', $stats);
    }

    /**
     * A value outside every library's displayed top ten must still participate in
     * the aggregate. Its combined count can make it the global leader.
     */
    public function testAggregateUsesStoredEntriesBeyondEachLibraryTopTen(): void
    {
        $libraryOne = [];
        $libraryTwo = [];
        for ($rank = 1; $rank <= 10; $rank++) {
            $libraryOne[] = ['label' => 'A' . $rank, 'value' => 'A' . $rank, 'count' => 101 - $rank];
            $libraryTwo[] = ['label' => 'B' . $rank, 'value' => 'B' . $rank, 'count' => 101 - $rank];
        }
        $libraryOne[] = ['label' => 'X', 'value' => 'X', 'count' => 90];
        $libraryTwo[] = ['label' => 'X', 'value' => 'X', 'count' => 90];

        $stats = $this->aggregateTitleKinds($libraryOne, $libraryTwo);

        $titleStats = $stats['title_stats'] ?? null;
        self::assertIsArray($titleStats);
        $kinds = $titleStats['kinds'] ?? null;
        self::assertIsArray($kinds);
        $first = $kinds[0] ?? null;
        self::assertIsArray($first);

        self::assertSame('X', $first['value'] ?? null);
        self::assertSame(180, $first['count'] ?? null);
        self::assertCount(21, $kinds);
    }

    /**
     * The keyed merge preserves the documented semantics: counts accumulate,
     * non-count fields come from the first occurrence, and the result is a list.
     */
    public function testAggregateKeyedMergeMatchesFirstSeenListSemantics(): void
    {
        $stats = $this->aggregateTitleKinds(
            [
                ['label' => 'First label', 'value' => 'shared', 'count' => 4, 'source' => 'first'],
                ['label' => 'Only one', 'value' => 'one', 'count' => 2],
            ],
            [
                ['label' => 'Later label', 'value' => 'shared', 'count' => 7, 'source' => 'later'],
                ['label' => 'Only two', 'value' => 'two', 'count' => 3],
            ],
        );

        $titleStats = $stats['title_stats'] ?? null;
        self::assertIsArray($titleStats);
        $kinds = $titleStats['kinds'] ?? null;
        self::assertIsArray($kinds);

        self::assertSame(
            [
                ['label' => 'First label', 'value' => 'shared', 'count' => 11, 'source' => 'first'],
                ['label' => 'Only two', 'value' => 'two', 'count' => 3],
                ['label' => 'Only one', 'value' => 'one', 'count' => 2],
            ],
            $kinds,
        );
        self::assertSame([0, 1, 2], array_keys($kinds));
    }

    // computeAndSave

    /**
     * Single-library warm computes once and persists under that id, returning the
     * computed payload.
     */
    public function testComputeAndSaveSingleLibraryPersistsAndReturns(): void
    {
        $this->seedOneLibraryWithOneTitle(1);
        $this->cache->expects(self::once())->method('save')->with(1, self::isArray())->willReturn(Result::success());

        $stats = $this->service()->computeAndSave(1);

        self::assertArrayHasKey('title_count', $stats);
        self::assertSame(1, $stats['title_count']);
    }

    /**
     * Warming all libraries saves each one and reports progress after every library
     * as (completed, total), the contract the system task turns into a percentage.
     */
    public function testComputeAndSaveAllLibrariesWarmsEachAndReportsProgress(): void
    {
        $this->seedOneLibraryWithOneTitle(1);
        $this->seedOneLibraryWithOneTitle(2);
        $this->seedOneLibraryWithOneTitle(3);
        $this->cache->expects(self::exactly(3))->method('save')->willReturn(Result::success());

        $progress = [];
        $onProgress = static function (int $completed, int $total) use (&$progress): void {
            $progress[] = [$completed, $total];
        };

        $this->service()->computeAndSave(null, $onProgress);

        self::assertSame([[1, 3], [2, 3], [3, 3]], $progress);
    }

    /**
     * Each library's progress says whether its statistics were saved, so the task's step for a
     * library whose save failed ends with errors rather than with the check mark.
     */
    public function testComputeAndSaveSaysWhetherEachLibrarysStatisticsWereSaved(): void
    {
        $this->seedOneLibraryWithOneTitle(1);
        $this->seedOneLibraryWithOneTitle(2);
        $this->cache->method('save')->willReturnCallback(
            static fn(int $libraryId): Result => $libraryId === 2 ? Result::databaseFailure('database is locked') : Result::success(),
        );

        $saved = [];
        $this->service()->computeAndSave(null, static function (int $completed, int $total, int $libraryId, bool $wasSaved) use (&$saved): void {
            $saved[$libraryId] = $wasSaved;
        });

        self::assertSame([1 => true, 2 => false], $saved);
    }

    /**
     * A library whose statistics could not be read is not saved, so the Media page keeps the
     * figures it had, and its progress says so, because a read that failed answers no rows, and
     * saving what it left would show the library's video tracks as none. Here the read of the
     * video tracks fails, because their table is gone, while every other read answers.
     */
    public function testComputeAndSaveKeepsTheFiguresOfALibraryWhoseStatisticsCouldNotBeRead(): void
    {
        $this->seedOneLibraryWithOneTitle(1);
        self::assertTrue($this->db->exec('DROP TABLE mediainfo_video_tracks'));
        $this->cache->expects($this->never())->method('save');

        $saved = [];
        $this->service()->computeAndSave(null, static function (int $completed, int $total, int $libraryId, bool $wasSaved) use (&$saved): void {
            $saved[$libraryId] = $wasSaved;
        });
        $single = [];
        $this->service()->computeAndSave(1, static function (int $completed, int $total, int $libraryId, bool $wasSaved) use (&$single): void {
            $single[$libraryId] = $wasSaved;
        });

        self::assertSame([1 => false], $saved);
        self::assertSame([1 => false], $single, 'a run for the one library says so too');
    }

    /**
     * Warming all libraries returns the aggregate of what it just computed, not the
     * first library's payload. The caller is the system task, and the numbers it reads
     * off this become the run's closing line on the dashboard. "all libraries: N
     * titles" carrying one library's count is a wrong number in the most visible place.
     *
     * Three libraries times one title each is 3, which no single library's payload can equal.
     */
    public function testComputeAndSaveAllLibrariesReturnsTheAggregateNotTheFirstLibrary(): void
    {
        $this->seedOneLibraryWithOneTitle(1);
        $this->seedOneLibraryWithOneTitle(2);
        $this->seedOneLibraryWithOneTitle(3);

        // Stand in for the real cache: hand back what was just saved.
        $saved = [];
        $this->cache->method('save')->willReturnCallback(
            static function (int $libraryId, array $stats) use (&$saved): Result {
                $saved[$libraryId] = $stats;
                return Result::success();
            },
        );
        $this->cache->method('load')->willReturn(null);   // TTL 0, never a fresh hit
        // A real closure, not an arrow fn: `fn` captures by value, so it would read an
        // empty $saved no matter what the loop above wrote.
        $this->cache->method('loadRaw')->willReturnCallback(
            static function (int $libraryId) use (&$saved): ?array {
                return $saved[$libraryId] ?? null;
            },
        );

        $stats = $this->service()->computeAndSave(null);

        self::assertSame(3, $stats['title_count']);
        self::assertArrayNotHasKey('_is_stale', $stats, 'a payload this call just computed is not stale');
    }

    /**
     * Warming all libraries when there are none is a no-op: nothing saved, and the
     * progress callback is never invoked.
     */
    public function testComputeAndSaveAllLibrariesWithNoneSavesNothing(): void
    {
        $this->cache->expects(self::never())->method('save');

        $called = false;
        $onProgress = static function () use (&$called): void {
            $called = true;
        };

        $result = $this->service()->computeAndSave(null, $onProgress);

        self::assertSame([], $result);
        self::assertFalse($called);
    }

    // Helpers

    private function service(): LibraryStatisticsService
    {
        return new LibraryStatisticsService($this->logger, $this->calculator(), $this->cache, new \App\Core\Utils\ResultHandler($this->logger));
    }

    private function calculator(): LibraryStatisticsCalculator
    {
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        return new LibraryStatisticsCalculator(
            $mainDatabase,
            new LanguageUtils(),
            $this->logger,
            new SqliteRunnerFactory(),
            $this->extensionGroups(),
            self::createStub(ScanExclusionPolicyFactory::class),
        );
    }

    /**
     * @param list<array<string, mixed>> $libraryOne
     * @param list<array<string, mixed>> $libraryTwo
     * @return array<string, mixed>
     */
    private function aggregateTitleKinds(array $libraryOne, array $libraryTwo): array
    {
        $this->seedOneLibraryWithOneTitle(1);
        $this->seedOneLibraryWithOneTitle(2);
        $payloads = [
            1 => $this->statsPayload($libraryOne),
            2 => $this->statsPayload($libraryTwo),
        ];
        $this->cache->method('load')->willReturnCallback(
            static fn(int $libraryId): array => $payloads[$libraryId],
        );

        $result = $this->service()->getStats(null, false, 3600);
        self::assertTrue($result->isSuccess());

        /** @var array<string, mixed> $stats */
        $stats = $result->getValue();
        return $stats;
    }

    /**
     * @param list<array<string, mixed>> $kinds
     * @return array<string, mixed>
     */
    private function statsPayload(array $kinds): array
    {
        return [
            'computed_at' => '2026-08-02T00:00:00+00:00',
            'title_count' => 0,
            'file_count' => 0,
            'folder_count' => 0,
            'total_size_bytes' => 0,
            'largest_file_size_bytes' => 0,
            'recently_added_30d' => 0,
            'recently_added_title_count_30d' => 0,
            'missing_mediainfo_count' => 0,
            'missing_media_manager_title_count' => 0,
            'titles_with_subs' => 0,
            'size_distribution' => [],
            'title_stats' => [
                'kinds' => $kinds,
                'statuses' => [],
                'certifications' => [],
                'original_languages' => [],
                'release_years' => [],
                'studios' => [],
                'genres' => [],
            ],
            'category_stats' => [],
            'track_stats' => [
                'video' => ['total' => 0],
                'audio' => ['total' => 0, 'unique_languages' => 0, 'unique_codecs' => 0],
                'text' => ['total' => 0, 'unique_languages' => 0, 'unique_codecs' => 0],
            ],
            'recently_added_titles' => [],
        ];
    }

    /**
     * Minimal live-data footprint: one library, one title/item/file so the real
     * calculator returns title_count === 1 rather than zeros.
     */
    private function seedOneLibraryWithOneTitle(int $libraryId): void
    {
        $this->exec(sprintf("INSERT INTO libraries (id, name, deleted_at) VALUES (%d, 'Lib %d', NULL)", $libraryId, $libraryId));
        $this->exec(sprintf(
            "INSERT INTO media_titles (id, title, title_path, created_at, updated_at) VALUES (%d, 'T %d', '/m/lib%d/t', '2026-07-01 00:00:00', '2026-07-01 00:00:00')",
            $libraryId,
            $libraryId,
            $libraryId,
        ));
        $this->exec(sprintf(
            "INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (%d, %d, '2026-07-01 00:00:00', '2026-07-01 00:00:00')",
            $libraryId,
            $libraryId,
        ));
        $this->exec(sprintf(
            "INSERT INTO media_files (id, media_item_id, library_id, file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at)
             VALUES (%d, %d, %d, '/m/lib%d/t/a.mkv', 'a.mkv', 'mkv', 1000, 0, datetime('now', '-1 days'), NULL)",
            $libraryId,
            $libraryId,
            $libraryId,
            $libraryId,
        ));
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), 'seed failed: ' . $sql . ' — ' . $this->db->lastErrorMsg());
    }
}
