<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Scanner\NullRowUpdatePublisher;
use App\Library\Scanner\ScannedFilePipeline;
use App\Library\Scanner\ScanState;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\QueuedWatchScanHandover;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\HeldPathAnswerProbe;
use Tests\Support\MigrationStates;
use Tests\Support\Scanner\BuildsScanChangeAbsorbers;
use Tests\Support\Tasks\StoredRuns;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A watch scan's folder leaves its job only once the running scan has walked it.
 *
 * The absorb ended a queued watch scan before it walked the folders. A folder it then could not
 * open, and a cancel or a crash before the walk, lost the change, while the log said it waited
 * for the next scan. Here the queue, the handover and the absorb are the real ones.
 */
final class WatchFoldersSurviveTheAbsorbTest extends TestCase
{
    use BuildsScanChangeAbsorbers;
    use CreatesTemporaryDirectories;

    private string $tempDir = '';
    private string $root = '';
    private string $folder = '';
    private ?MainDatabase $mainDatabase = null;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('watch-absorb');
        $base = $this->createTemporaryDirectory('watch-absorb-library');
        $this->root = PathNormalizer::normalize(realpath($base) ?: $base);
        mkdir($this->root . '/Show X');
        $this->folder = PathNormalizer::normalize($this->root . '/Show X');
        $this->migrate();
        StoredRuns::open($this->mainDatabase()->getDb());
        $this->mainDatabase()->getDb()->exec(
            'INSERT INTO stored_runs (id, task_key, status, target_paths_json, trigger_source, options_json, updated_at) VALUES (40, '
            . "'" . TaskKeys::scan('scan') . "', 'queued', '" . json_encode([$this->folder]) . "', 'watch', '{\"scan_gates\":\"scan\"}', '2026-11-15 03:00:00')",
        );
        self::assertTrue($this->owedFolders()->holdFoldersOf(40, 'watch')->isSuccess());
    }

    protected function tearDown(): void
    {
        $this->mainDatabase?->close();
        $this->mainDatabase = null;
    }

    public function testAFolderOnAShareThatDoesNotAnswerStaysInItsWatchScan(): void
    {
        $pipeline = $this->createMock(ScannedFilePipeline::class);
        $pipeline->expects(self::never())->method('reconcile');

        $this->absorb($pipeline, new HeldPathAnswerProbe([$this->folder => PHP_INT_MAX]));

        $this->assertTheWatchScanStillHoldsTheFolder();
    }

    public function testAFolderTheWalkCouldNotOpenStaysInItsWatchScan(): void
    {
        $pipeline = $this->createMock(ScannedFilePipeline::class);
        $pipeline->expects(self::once())->method('reconcile')->willReturnCallback(function (): array {
            $delta = new ScanState([]);
            $delta->recordUnreadableDirectories([$this->folder]);

            return [$delta, [], []];
        });

        $this->absorb($pipeline);

        $this->assertTheWatchScanStillHoldsTheFolder();
    }

    /** A scan that dies during the walk, as a cancel ends it, leaves the watch scan to run. */
    public function testAScanThatDiesDuringTheWalkLeavesTheWatchScanQueued(): void
    {
        $pipeline = $this->createMock(ScannedFilePipeline::class);
        $pipeline->expects(self::once())->method('reconcile')->willThrowException(new \RuntimeException('worker terminated'));

        // Nothing in the absorb runs after the walk dies, so the queue is what a killed worker leaves.
        $death = Result::success();
        try {
            $this->absorb($pipeline);
        } catch (\RuntimeException $exception) {
            $death = Result::dependencyFailure($exception->getMessage());
        }

        self::assertTrue($death->isFailure());
        self::assertSame('worker terminated', $death->getMessage());
        $this->assertTheWatchScanStillHoldsTheFolder();
    }

    public function testAWalkedFolderEndsItsWatchScan(): void
    {
        $pipeline = $this->createMock(ScannedFilePipeline::class);
        $pipeline->expects(self::once())->method('reconcile')->willReturn([new ScanState([]), [], []]);

        $this->absorb($pipeline);

        $db = $this->mainDatabase()->getDb();
        self::assertSame('completed', $db->querySingle('SELECT status FROM jobs WHERE id = 40'));
        self::assertSame('Scanned by the library scan that was already running, #7.', $db->querySingle('SELECT latest_log_line FROM jobs WHERE id = 40'));
    }

    private function assertTheWatchScanStillHoldsTheFolder(): void
    {
        $db = $this->mainDatabase()->getDb();
        self::assertSame('queued', $db->querySingle('SELECT status FROM jobs WHERE id = 40'));
        self::assertSame([$this->folder], json_decode(\App\Core\Utils\Cast::toString($db->querySingle('SELECT ' . \App\Tasks\Jobs\TaskJobRepository::TARGET_PATHS_COLUMN . ' FROM jobs WHERE id = 40')), true));
    }

    private function owedFolders(): \App\Tasks\Jobs\ScanFoldersOwedRepository
    {
        $logger = self::createStub(LoggerInterface::class);

        return new \App\Tasks\Jobs\ScanFoldersOwedRepository($this->mainDatabase(), new SqliteRunnerFactory(), $logger, new TaskRegistry(), new ResultHandler($logger), new \App\Core\Files\SameFileOnDisk(null));
    }

    private function absorb(ScannedFilePipeline $pipeline, ?HeldPathAnswerProbe $probe = null): void
    {
        $logger = self::createStub(LoggerInterface::class);
        $mercure = self::createStub(MercurePublisher::class);
        $mercure->method('publishJobQueued')->willReturn(Result::success());
        $handover = new QueuedWatchScanHandover($this->owedFolders(), $mercure, $logger, new ResultHandler($logger));

        $this->scanChangeAbsorber($handover, $pipeline, $this->root, null, $probe)
            ->absorb(new ScanState([]), [], new NullRowUpdatePublisher(), 7);
    }

    private function mainDatabase(): MainDatabase
    {
        if ($this->mainDatabase === null) {
            $config = self::createStub(Config::class);
            $config->method('getDbDir')->willReturn($this->tempDir);
            $this->mainDatabase = new MainDatabase(new SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
        }

        return $this->mainDatabase;
    }

    private function migrate(): void
    {
        $runtimeDb = self::createStub(RuntimeDatabase::class);
        $runtimeDb->method('ensureAttached')->willReturn(Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase'));
        $cacheDb = self::createStub(CacheSchema::class);
        $cacheDb->method('ensure')->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));

        (new SchemaMigrator(
            new SystemMonotonicClock(),
            $this->mainDatabase(),
            self::createStub(LoggerInterface::class),
            $runtimeDb,
            $cacheDb,
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        ))->migrate();
    }
}
