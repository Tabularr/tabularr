<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Files;

use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Library\Files\MediaWriteTransaction;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Drives {@see MediaWriteTransaction} against a real, file-backed SQLite3 (wired through a real
 * {@see SqliteRunnerFactory}), so the assertions rest on the engine's transaction behavior.
 *
 * The class is a thin boundary over {@see \App\Core\Database\SqliteTransactionRunner}, but it owns
 * one seam that is entirely its own and that callers depend on: `run()` maps the runner's `false`
 * failure sentinel to null. A caller that checks `=== null` would silently mis-handle a raw
 * `false`, so that mapping, plus the begin/commit/rollback round-trip, is what this pins.
 *
 * A file-backed DB with a *second* reader connection is deliberate: a committed write becomes
 * visible on the reader while an uncommitted one does not, so COMMIT is genuinely observable
 * (on a single `:memory:` connection an in-transaction write is already visible, which would let
 * a broken/absent COMMIT pass unnoticed).
 */
final class MediaWriteTransactionTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dbPath;

    private SqliteConnection $db;

    private SqliteConnection $reader;

    private MediaWriteTransaction $tx;

    protected function setUp(): void
    {
        $this->dbPath = $this->createTemporaryDirectory('mwt') . '/mwt.sqlite';

        $this->db = new SqliteConnection($this->dbPath);
        $this->db->busyTimeout(2000);
        $this->db->exec('CREATE TABLE t (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');

        $this->reader = new SqliteConnection($this->dbPath);
        $this->reader->busyTimeout(2000);

        $this->tx = $this->transactionWith(self::createStub(LoggerInterface::class));
    }

    protected function tearDown(): void
    {
        $this->db->close();
        $this->reader->close();
    }

    private function transactionWith(LoggerInterface $logger): MediaWriteTransaction
    {
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $mainDatabase->method('getDatabasePath')->willReturn($this->dbPath);

        return new MediaWriteTransaction($mainDatabase, $logger, new SqliteRunnerFactory());
    }

    /** Row count as seen by the writer connection (includes its own in-transaction writes). */
    private function writerRowCount(): int
    {
        return (int) $this->db->querySingle('SELECT COUNT(*) FROM t');
    }

    /** Row count as seen by an independent reader. Only committed rows are visible. */
    private function committedRowCount(): int
    {
        return (int) $this->reader->querySingle('SELECT COUNT(*) FROM t');
    }

    // run(): commit + value passthrough

    public function testRunCommitsAndReturnsTheOperationValue(): void
    {
        $result = $this->tx->run(function () {
            $this->db->exec("INSERT INTO t (name) VALUES ('a')");
            // Before COMMIT the write is private to the writer's transaction.
            self::assertSame(0, $this->committedRowCount(), 'uncommitted write must not be visible yet');
            return 'ok';
        });

        self::assertSame('ok', $result);
        // Visible on the independent reader. The transaction really committed.
        self::assertSame(1, $this->committedRowCount());
    }

    public function testRunReturnsATruthyPayloadUnchanged(): void
    {
        $payload = ['inserted' => 3];
        $result = $this->tx->run(fn() => $payload);

        self::assertSame($payload, $result);
    }

    // run(): the false-to-null mapping (this class's own seam)

    public function testRunMapsTheFailureSentinelToNull(): void
    {
        // The runner returns `false` when the callback aborts; MediaWriteTransaction must
        // translate that to null for its callers (who check `=== null`), and log the failure.
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::atLeastOnce())->method('error');
        $tx = $this->transactionWith($logger);

        $result = $tx->run(fn() => false);

        self::assertNull($result, 'a false abort surfaces to callers as null, never as raw false');
    }

    public function testRunRollsBackPartialWritesOnAbort(): void
    {
        $result = $this->tx->run(function () {
            $this->db->exec("INSERT INTO t (name) VALUES ('partial')");
            self::assertSame(1, $this->writerRowCount(), 'the write is visible inside the open transaction');
            return false; // abort
        });

        self::assertNull($result);
        self::assertSame(0, $this->committedRowCount(), 'the aborted transaction left no rows behind');
        self::assertSame(0, $this->writerRowCount(), 'ROLLBACK discarded the in-transaction write');
    }

    // run(): a failure Result is an abort, not a payload

    /**
     * Callbacks in this codebase are written in the Result idiom: they signal
     * failure by returning a failure {@see Result}. A truthy object the runner's
     * `false` sentinel never sees. Treating it as a commit meant every early
     * `return $failure;` inside a callback committed the partial writes that
     * preceded it. It must roll back, and the caller must still receive the
     * callback's own failure (with its real message), not a generic null.
     */
    public function testRunRollsBackAndReturnsTheCallbacksFailureResult(): void
    {
        $result = $this->tx->run(function () {
            $this->db->exec("INSERT INTO t (name) VALUES ('partial')");
            return Result::invalidArgumentFailure('the row is unacceptable');
        });

        self::assertInstanceOf(Result::class, $result);
        self::assertTrue($result->isFailure());
        self::assertSame('the row is unacceptable', $result->getMessage());
        self::assertSame(0, $this->committedRowCount(), 'the failed transaction left no rows behind');
    }

    public function testRunCommitsWhenTheCallbackReturnsASuccessResult(): void
    {
        $result = $this->tx->run(function () {
            $this->db->exec("INSERT INTO t (name) VALUES ('kept')");
            return Result::success('done');
        });

        self::assertInstanceOf(Result::class, $result);
        self::assertTrue($result->isSuccess());
        self::assertSame(1, $this->committedRowCount());
    }

    // This funnel invalidates no cache, and must not start

    /**
     *  THE FENCE (write side). Every commit here is one committed row; during a scan
     * that is once per file. This class used to bump the field-population cache namespace
     * at exactly that rate. A `cache_versions` upsert *plus* a read-back per file, which
     * drove the counter past 2.1M on a 700k-file library while contending for the same
     * writer lock the scan needed. A coalescing `bumpDeferred()` was tried and collapsed
     * back to roughly one write per worker-loop iteration, because `beginRequest()`
     * flushes unconditionally and every iteration calls it.
     *
     * The assertion is on the constructor, not on behavior, because there is no behavior
     * left to observe: what must stay true is that this class cannot reach a cache at all.
     * Anything wanting to invalidate on a write has to justify itself at a coarser
     * boundary. See {@see \App\Core\Cache\CacheNamespace::ttlSeconds()}.
     */
    public function testTheWriteFunnelHoldsNoCacheHandle(): void
    {
        $constructor = (new \ReflectionClass(MediaWriteTransaction::class))->getConstructor();
        self::assertNotNull($constructor);

        $types = array_map(
            static function (\ReflectionParameter $parameter): string {
                $type = $parameter->getType();
                return $type instanceof \ReflectionNamedType ? $type->getName() : '';
            },
            $constructor->getParameters(),
        );

        self::assertNotContains(
            VersionedCache::class,
            $types,
            'a per-row write boundary must not hold a cache handle — see the class docblock',
        );
    }
}
