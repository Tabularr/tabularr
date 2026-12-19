<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Statistics;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Library\Statistics\LibraryStatisticsCache;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/**
 * Covers every staleness and persistence rule of {@see LibraryStatisticsCache}
 * against a real `libraries` table, driving the one input the class reasons about:
 * the age of `computed_at` relative to the caller's TTL.
 *
 * The cache is built for real (real SQLite, real runner). Its job is DB round-trips
 * and time arithmetic, so a mock would test nothing. `computed_at` is seeded at a
 * known offset from now (`datetime('now','-Ns')`) rather than a fixed date, so the
 * age the class computes is deterministic without freezing a clock.
 */
final class LibraryStatisticsCacheTest extends TestCase
{
    use AssertsResults;
    private SqliteConnection $db;
    private LibraryStatisticsCache $cache;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);

        $ddl = new SchemaDdlOperations($mainDatabase, self::createStub(LoggerInterface::class));
        (new CurrentSchema($mainDatabase, $ddl))->create();
        $this->exec("ATTACH DATABASE ':memory:' AS runtime");
        $this->exec('CREATE TABLE runtime.cache_library_statistics (library_id INTEGER PRIMARY KEY, payload_json TEXT NOT NULL)');

        $this->exec("INSERT INTO libraries (id, name) VALUES (1, 'Lib')");

        $this->cache = new LibraryStatisticsCache(
            $mainDatabase,
            self::createStub(LoggerInterface::class),
            new SqliteRunnerFactory(),
        );
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    // load: TTL / staleness

    /** A blob computed just now is within any sane TTL and is returned intact. */
    public function testLoadReturnsFreshBlobWithinTtl(): void
    {
        $this->seedStats(1, '{"_payload_version":13,"title_count":5,"computed_at":"' . $this->at('-10 seconds') . '"}');

        $data = $this->cache->load(1, 3600);

        self::assertIsArray($data);
        self::assertSame(5, $data['title_count']);
    }

    /** A blob older than the TTL is stale and load() reports a miss (null). */
    public function testLoadReturnsNullWhenOlderThanTtl(): void
    {
        $this->seedStats(1, '{"_payload_version":13,"title_count":5,"computed_at":"' . $this->at('-200 seconds') . '"}');

        self::assertNull($this->cache->load(1, 120));
    }

    /**
     * The TTL floor: a caller asking for a sub-minute TTL is clamped up to 60s, so
     * a 45s-old blob is still fresh. Without the clamp, ttl=30 would call it stale.
     */
    public function testLoadClampsTtlToMinimumFloor(): void
    {
        $this->seedStats(1, '{"_payload_version":13,"title_count":5,"computed_at":"' . $this->at('-45 seconds') . '"}');

        self::assertIsArray($this->cache->load(1, 30));
    }

    /**
     * The payload-version gate: a blob written under an older payload shape (here,
     * one carrying no `_payload_version`) is rejected outright and recomputed, even
     * when it is fresh. This mirrors what {@see LibraryStatisticsCache::save()}
     * stamps. Bumping PAYLOAD_VERSION must invalidate every pre-bump blob.
     */
    public function testLoadRejectsBlobWithMismatchedPayloadVersion(): void
    {
        $this->seedStats(1, '{"title_count":5,"computed_at":"' . $this->at('-1 seconds') . '"}');
        self::assertNull($this->cache->load(1, 3600));

        $this->seedStats(1, '{"_payload_version":9,"title_count":5,"computed_at":"' . $this->at('-1 seconds') . '"}');
        self::assertNull($this->cache->load(1, 3600));

        // A payload of 12 dated a rewritten file by its rewrite.
        $this->seedStats(1, '{"_payload_version":12,"title_count":5,"computed_at":"' . $this->at('-1 seconds') . '"}');
        self::assertNull($this->cache->load(1, 3600));
        self::assertNull($this->cache->loadRaw(1));
    }

    /**
     * A stale mark turns every fresh payload into a miss for load(), so the panel's own
     * refresh recalculates it, while loadRaw() keeps serving the numbers in the meantime.
     * The mark queues no job.
     */
    public function testMarkAllStaleMakesEveryFreshPayloadAMissAndKeepsItsNumbers(): void
    {
        $this->exec("INSERT INTO libraries (id, name) VALUES (2, 'Other')");
        $this->seedStats(1, '{"_payload_version":13,"title_count":5,"computed_at":"' . $this->at('-1 seconds') . '"}');
        $this->seedStats(2, '{"_payload_version":13,"title_count":8,"computed_at":"' . $this->at('-1 seconds') . '"}');

        self::assertSucceeded($this->cache->markAllStale());

        self::assertNull($this->cache->load(1, 3600));
        self::assertNull($this->cache->load(2, 3600));
        self::assertSame(5, $this->cache->loadRaw(1)['title_count'] ?? null);
        self::assertSame(8, $this->cache->loadRaw(2)['title_count'] ?? null);
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM jobs'), 'marking stale starts no run');
    }

    /** A stale mark of some libraries leaves the payloads of the others fresh. */
    public function testMarkStaleMarksOnlyTheNamedLibraries(): void
    {
        $this->exec("INSERT INTO libraries (id, name) VALUES (2, 'Other'), (3, 'Third')");
        foreach ([1 => 5, 2 => 8, 3 => 13] as $id => $titles) {
            $this->seedStats($id, '{"_payload_version":13,"title_count":' . $titles . ',"computed_at":"' . $this->at('-1 seconds') . '"}');
        }

        self::assertSucceeded($this->cache->markStale([1, 3]));

        self::assertNull($this->cache->load(1, 3600));
        self::assertSame(8, $this->cache->load(2, 3600)['title_count'] ?? null);
        self::assertNull($this->cache->load(3, 3600));
        self::assertSame(13, $this->cache->loadRaw(3)['title_count'] ?? null);
        self::assertSucceeded($this->cache->markStale([]));
    }

    /** The next computation's save writes a payload without the mark, so it is fresh again. */
    public function testASaveAfterTheMarkIsFreshAgain(): void
    {
        $this->seedStats(1, '{"_payload_version":13,"title_count":5,"computed_at":"' . $this->at('-1 seconds') . '"}');
        self::assertSucceeded($this->cache->markAllStale());

        self::assertSucceeded($this->cache->save(1, ['title_count' => 6, 'computed_at' => $this->at('-1 seconds'), '_marked_stale' => 1]));

        self::assertSame(6, $this->cache->load(1, 3600)['title_count'] ?? null);
    }

    /** No row for that id is a miss. */
    public function testLoadReturnsNullWhenLibraryMissing(): void
    {
        self::assertNull($this->cache->load(99, 3600));
    }

    /** A deleted library is invisible to the cache even if it carries a blob. */
    public function testLoadIgnoresDeletedLibrary(): void
    {
        $this->exec("INSERT INTO libraries (id, name, deleted_at) VALUES (2, 'Gone', CURRENT_TIMESTAMP)");
        $this->seedStats(2, '{"_payload_version":13,"title_count":5,"computed_at":"' . $this->at('-1 seconds') . '"}');

        self::assertNull($this->cache->load(2, 3600));
    }

    /** An absent statistics row is a miss. */
    public function testLoadReturnsNullWhenStatisticsEmpty(): void
    {
        self::assertNull($this->cache->load(1, 3600));
    }

    /** Malformed JSON is a miss rather than a crash. */
    public function testLoadReturnsNullOnInvalidJson(): void
    {
        $this->seedStats(1, 'not json');

        self::assertNull($this->cache->load(1, 3600));
    }

    /** A blob without a computed_at timestamp cannot be aged, so it is a miss. */
    public function testLoadReturnsNullWhenComputedAtMissing(): void
    {
        $this->seedStats(1, '{"_payload_version":13,"title_count":5}');

        self::assertNull($this->cache->load(1, 3600));
    }

    // loadRaw: TTL-agnostic

    /** loadRaw returns a blob no matter how old, so the panel renders instantly. */
    public function testLoadRawReturnsStaleBlobRegardlessOfAge(): void
    {
        $this->seedStats(1, '{"_payload_version":13,"title_count":9,"computed_at":"2000-01-01 00:00:00"}');

        $data = $this->cache->loadRaw(1);

        self::assertIsArray($data);
        self::assertSame(9, $data['title_count']);
    }

    /**
     * A payload saved before the backdrop's candidates were chosen by the artwork authority holds a
     * backdrop list that left out every title only a metadata provider has a wide image for, so an
     * install with only TMDB and TheTVDB kept an empty backdrop until its statistics were computed
     * again. Neither read serves it, so the band asks for new statistics at once.
     */
    public function testAPayloadFromBeforeTheBackdropCandidatesChangedIsNotServed(): void
    {
        $this->seedStats(1, '{"_payload_version":10,"title_count":9,"backdrop_titles":[],"computed_at":"' . $this->at('-1 seconds') . '"}');

        self::assertNull($this->cache->loadRaw(1));
        self::assertNull($this->cache->load(1, 3600));
    }

    /** loadRaw still requires a computed_at. A blob without one is treated as absent. */
    public function testLoadRawReturnsNullWhenComputedAtMissing(): void
    {
        $this->seedStats(1, '{"_payload_version":13,"title_count":9}');

        self::assertNull($this->cache->loadRaw(1));
    }

    /** loadRaw on an empty column is null. */
    public function testLoadRawReturnsNullWhenEmpty(): void
    {
        self::assertNull($this->cache->loadRaw(1));
    }

    // save / invalidate round-trips

    /** save() persists a blob that a subsequent fresh load() reads back. */
    public function testSaveThenLoadRoundTrips(): void
    {
        self::assertSucceeded($this->cache->save(1, ['title_count' => 3, 'computed_at' => $this->at('-1 seconds')]));

        $data = $this->cache->load(1, 3600);
        self::assertIsArray($data);
        self::assertSame(3, $data['title_count']);
    }

    /** invalidate() nulls the blob, so the next load() is a miss. */
    public function testInvalidateClearsTheBlob(): void
    {
        self::assertSucceeded($this->cache->save(1, ['title_count' => 3, 'computed_at' => $this->at('-1 seconds')]));
        self::assertIsArray($this->cache->load(1, 3600));

        $this->cache->invalidate(1);

        self::assertNull($this->cache->load(1, 3600));
        self::assertNull($this->cache->loadRaw(1));
    }

    // Helpers

    /** @return string SQLite datetime N seconds from now, as stored in computed_at. */
    private function at(string $modifier): string
    {
        $value = $this->db->querySingle("SELECT datetime('now', '$modifier')");
        self::assertIsString($value);

        return $value;
    }

    private function seedStats(int $libraryId, string $json): void
    {
        $stmt = $this->db->prepare('INSERT OR REPLACE INTO runtime.cache_library_statistics (library_id, payload_json) VALUES (:id, :s)');
        self::assertNotFalse($stmt);
        $stmt->bindValue(':s', $json, SQLITE3_TEXT);
        $stmt->bindValue(':id', $libraryId, SQLITE3_INTEGER);
        self::assertNotFalse($stmt->execute());
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), 'seed failed: ' . $sql . ' — ' . $this->db->lastErrorMsg());
    }

    public function testStatisticsOfATitleThatIsNotUtf8AreStored(): void
    {
        self::assertTrue($this->cache->save(1, ['title_path' => "/media/Am\xE9lie", 'computed_at' => $this->at('-10 seconds')])->isSuccess());

        self::assertSame("/media/Am\xE9lie", $this->cache->load(1, 3600)['title_path'] ?? null);
    }
}
