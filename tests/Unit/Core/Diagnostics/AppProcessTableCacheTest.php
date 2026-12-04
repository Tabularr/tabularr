<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Diagnostics;

use App\Core\Diagnostics\AppProcessTableCache;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The file that carries {@see \App\Core\Diagnostics\AppMemoryProbe}'s window across
 * processes that do not carry it themselves.
 *
 * Two properties matter here and nothing else does: a hit must be an *exact* hit. Same
 * `bin/`, same pid, inside the window. Because the stored table's contents depend on
 * all three; and every other outcome must be a miss rather than a failure, because the
 * caller's recovery from a miss is the fresh probe it would have run anyway.
 */
final class AppProcessTableCacheTest extends TestCase
{
    use AssertsResults;
    use \Tests\Support\DataRoot\PinsADataRootForDiagnostics;
    use CreatesTemporaryDirectories;

    public function testEachIdentityFieldIndependentlyInvalidatesTheStoredTable(): void
    {
        $cache = $this->cache();
        self::assertTrue($cache->write(self::BIN_DIR, self::PID, $this->table(), 1000)->isSuccess());

        self::assertNull($cache->read('/srv/other/bin', self::PID, self::TTL, 1005, $jsonProblem));
        self::assertNull($cache->read(self::BIN_DIR, self::PID + 1, self::TTL, 1005, $jsonProblem));
    }

    public function testAnExpiredTableDoesNotBecomeFreshAfterTheClockMovesBackwards(): void
    {
        $cache = $this->cache();
        self::assertTrue($cache->write(self::BIN_DIR, self::PID, $this->table(), 1000)->isSuccess());

        self::assertNull($cache->read(self::BIN_DIR, self::PID, self::TTL, 999, $jsonProblem));
        self::assertNull($cache->read(self::BIN_DIR, self::PID, self::TTL, 1015, $jsonProblem));
    }

    private string $directory = '';

    private const string BIN_DIR = '/srv/app/bin';

    private const int TTL = 15;

    private const int PID = 4242;

    protected function setUp(): void
    {
        $this->directory = $this->createTemporaryDirectory('process-table-cache') . '/process-table-cache';
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->directory)) {
            return;
        }

        foreach (scandir($this->directory) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                unlink($this->directory . '/' . $entry);
            }
        }
    }

    private function cache(): AppProcessTableCache
    {
        return new AppProcessTableCache($this->directory . '/' . AppProcessTableCache::FILE_NAME);
    }

    /** @return array<int, array{cmdline: string, bytes: int}> */
    private function table(): array
    {
        return [
            1224 => ['cmdline' => 'php.exe /srv/app/bin/background-runner.php', 'bytes' => 36 * 1024 * 1024],
            4242 => ['cmdline' => 'frankenphp.exe run', 'bytes' => 300 * 1024 * 1024],
        ];
    }

    public function testAStoredTableReadsBackWhole(): void
    {
        $cache = $this->cache();

        self::assertTrue($cache->write(self::BIN_DIR, self::PID, $this->table(), 1000)->isSuccess());
        self::assertSame($this->table(), $cache->read(self::BIN_DIR, self::PID, self::TTL, 1005, $jsonProblem));
    }

    /** The directory is created on demand. A fresh install has no runtime/ yet. */
    public function testTheDirectoryIsCreatedOnDemand(): void
    {
        self::assertDirectoryDoesNotExist($this->directory);

        self::assertTrue($this->cache()->write(self::BIN_DIR, self::PID, $this->table(), 1000)->isSuccess());

        self::assertFileExists($this->directory . '/' . AppProcessTableCache::FILE_NAME);
    }

    /**
     *  Not caution about staleness. Fidelity. The table keeps the ASKING process's own
     * row so the widget can report its real working set instead of the PHP arena, so an
     * entry taken for another pid is a snapshot with this process's row missing.
     */
    public function testAnEntryTakenForAnotherProcessIsAMiss(): void
    {
        $cache = $this->cache();
        self::assertSucceeded($cache->write(self::BIN_DIR, 9999, $this->table(), 1000));

        self::assertNull($cache->read(self::BIN_DIR, self::PID, self::TTL, 1005, $jsonProblem));
    }

    /** A different install's bin/ is a different app, whatever the pids say. */
    public function testAnEntryTakenForAnotherBinDirectoryIsAMiss(): void
    {
        $cache = $this->cache();
        self::assertSucceeded($cache->write('/opt/other/bin', self::PID, $this->table(), 1000));

        self::assertNull($cache->read(self::BIN_DIR, self::PID, self::TTL, 1005, $jsonProblem));
    }

    public function testAnEntryOlderThanTheWindowIsAMiss(): void
    {
        $cache = $this->cache();
        self::assertSucceeded($cache->write(self::BIN_DIR, self::PID, $this->table(), 1000));

        self::assertNotNull($cache->read(self::BIN_DIR, self::PID, self::TTL, 1000 + self::TTL - 1, $jsonProblem));
        self::assertNull($cache->read(self::BIN_DIR, self::PID, self::TTL, 1000 + self::TTL, $jsonProblem));
    }

    /**
     * A clock that moved backwards leaves an entry stamped in the future. Expired, not
     * fresh: the alternative is an entry that stands until the clock catches up with
     * whatever it was set to.
     */
    public function testAnEntryStampedInTheFutureIsAMiss(): void
    {
        $cache = $this->cache();
        self::assertSucceeded($cache->write(self::BIN_DIR, self::PID, $this->table(), 5000));

        self::assertNull($cache->read(self::BIN_DIR, self::PID, self::TTL, 1000, $jsonProblem));
    }

    /**
     * An empty table and no table are different answers. Empty means the probe ran and
     * could not enumerate. A reading the caller renders as a degraded snapshot, and the
     * most expensive one to keep re-asking for, because a failed probe still pays the
     * whole spawn.
     */
    public function testAnEmptyTableIsStoredAsAReadingRatherThanAsNothing(): void
    {
        $cache = $this->cache();
        self::assertSucceeded($cache->write(self::BIN_DIR, self::PID, [], 1000));

        self::assertSame([], $cache->read(self::BIN_DIR, self::PID, self::TTL, 1005, $jsonProblem));
    }

    public function testNoFileReadsAsNothingCached(): void
    {
        self::assertNull($this->cache()->read(self::BIN_DIR, self::PID, self::TTL, 1000, $jsonProblem));
    }

    /**
     * Every damaged shape degrades to a fresh probe, never to an error: this file is a
     * rate limiter, and the worst thing losing it can do is cost the call it was saving.
     */
    public function testEveryDamagedShapeReadsAsNothingCached(): void
    {
        mkdir($this->directory, 0775, true);
        $path = $this->directory . '/' . AppProcessTableCache::FILE_NAME;

        foreach (['', 'not json at all', '{"taken_at":1000', '[]', '{"taken_at":1000}', 'null'] as $damaged) {
            file_put_contents($path, $damaged);
            self::assertNull(
                $this->cache()->read(self::BIN_DIR, self::PID, self::TTL, 1005, $jsonProblem),
                sprintf('a file containing %s must read as nothing cached', var_export($damaged, true)),
            );
        }
    }

    /** Rows that survived the write but not the file are dropped, not guessed at. */
    public function testRowsWithoutAUsablePidAreDropped(): void
    {
        mkdir($this->directory, 0775, true);
        file_put_contents($this->directory . '/' . AppProcessTableCache::FILE_NAME, (string) json_encode([
            'taken_at'  => 1000,
            'bin_dir'   => self::BIN_DIR,
            'self_pid'  => self::PID,
            'processes' => [
                ['pid' => 0, 'cmdline' => 'php.exe', 'bytes' => 1],
                'not a row',
                ['pid' => 1224, 'cmdline' => 'php.exe /srv/app/bin/background-runner.php', 'bytes' => 7],
            ],
        ]));

        self::assertSame(
            [1224 => ['cmdline' => 'php.exe /srv/app/bin/background-runner.php', 'bytes' => 7]],
            $this->cache()->read(self::BIN_DIR, self::PID, self::TTL, 1005, $jsonProblem),
        );
    }

    /** The swap is a rename, so nothing is left behind for the next write to trip over. */
    public function testTheWriteLeavesNoTemporaryFileBehind(): void
    {
        $cache = $this->cache();
        self::assertSucceeded($cache->write(self::BIN_DIR, self::PID, $this->table(), 1000));
        self::assertSucceeded($cache->write(self::BIN_DIR, self::PID, $this->table(), 1001));

        self::assertSame(
            [AppProcessTableCache::FILE_NAME],
            array_values(array_diff(scandir($this->directory) ?: [], ['.', '..'])),
        );
    }

    /**
     *  Two writes must never pick the same temp name. The pid does not separate the
     * writers that collide here. FrankenPHP's workers are threads of one process, so
     * they share one. And the loser of a same-name race writes its bytes into the file
     * the winner already renamed into place.
     */
    public function testEveryTemporaryNameIsDistinct(): void
    {
        $target = $this->directory . '/' . AppProcessTableCache::FILE_NAME;

        $names = [];
        for ($i = 0; $i < 50; $i++) {
            $names[] = AppProcessTableCache::temporaryPathFor($target, self::PID);
        }

        self::assertCount(50, array_unique($names), 'two writers in one process must not collide');
    }

    /** A name the sweep cannot see is litter nothing collects, so the two must agree. */
    public function testATemporaryNameFallsInsideTheSweptPattern(): void
    {
        $target = $this->directory . '/' . AppProcessTableCache::FILE_NAME;
        mkdir($this->directory, 0775, true);

        $temporary = AppProcessTableCache::temporaryPathFor($target, self::PID);
        file_put_contents($temporary, '{"partial":');
        touch($temporary, time() - 7200);

        self::assertSucceeded($this->cache()->write(self::BIN_DIR, self::PID, $this->table(), time()));

        self::assertFileDoesNotExist($temporary);
    }

    /**
     * A write that was killed before its rename leaves a name that will never be chosen
     * again, and the runtime directory has no general sweeper to inherit collection from:
     * `RuntimeLogCapper` names its three logs one by one and documents why a glob over the
     * directory would be wrong. The old pid-only shape is swept too, so an install that
     * upgrades across this change does not keep one forever.
     */
    public function testAnAbandonedTemporaryIsSweptOnTheNextWrite(): void
    {
        mkdir($this->directory, 0775, true);
        $target = $this->directory . '/' . AppProcessTableCache::FILE_NAME;

        $abandoned = [$target . '.4242.deadbeef.tmp', $target . '.4242.tmp'];
        foreach ($abandoned as $path) {
            file_put_contents($path, '{"partial":');
            touch($path, time() - 7200);
        }

        self::assertSucceeded($this->cache()->write(self::BIN_DIR, self::PID, $this->table(), time()));

        foreach ($abandoned as $path) {
            self::assertFileDoesNotExist($path);
        }
        self::assertFileExists($target);
    }

    /**
     * Only the abandoned ones. A temp file that is merely young may be the one another
     * thread is between its write and its rename of, and deleting it would manufacture
     * the failure this sweep exists to clean up after.
     */
    public function testAFreshTemporaryIsLeftAloneBecauseItMayBeAnotherWriterInFlight(): void
    {
        mkdir($this->directory, 0775, true);
        $inFlight = $this->directory . '/' . AppProcessTableCache::FILE_NAME . '.4242.feedface.tmp';
        file_put_contents($inFlight, '{"partial":');

        self::assertSucceeded($this->cache()->write(self::BIN_DIR, self::PID, $this->table(), time()));

        self::assertFileExists($inFlight);
    }

    public function testACommandThatNamesAFileThatIsNotUtf8IsKept(): void
    {
        $table = [7 => ['cmdline' => "mkvmerge /media/Film \xE9.mkv", 'bytes' => 5]];
        $cache = $this->cache();

        self::assertTrue($cache->write(self::BIN_DIR, self::PID, $table, 1000)->isSuccess());
        self::assertSame($table, $cache->read(self::BIN_DIR, self::PID, self::TTL, 1005, $jsonProblem));
    }
}
