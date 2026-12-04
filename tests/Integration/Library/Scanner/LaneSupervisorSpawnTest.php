<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Scanner;

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Library\Scanner\Parallel\EnrichmentLane;
use App\Library\Scanner\Parallel\LaneScope;
use App\Library\Scanner\Parallel\LaneSupervisor;
use App\Library\ValueObjects\ScanPhase;
use PHPUnit\Framework\TestCase;
use Tests\Support\Scanner\ScanPhases;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Spawns a REAL lane child and proves the parent hears it
 * (docs/LIBRARY_SCAN_CONTRACT.md "Running phases in parallel").
 *
 * Everything this covers is invisible to a unit test because it lives in the gap
 * between two processes: whether `bin/scan-enrich.php` boots at all under whatever is
 * hosting PHP, whether the environment carries `TABULARR_DATA_DIR` across the fork, whether the
 * scope file survives the round trip, and whether the NDJSON the child appends is what
 * the parent's offset-tracking drain expects to read. Every one of those has exactly
 * one failure mode in production, a lane that silently does nothing, and mocks
 * reproduce none of them.
 *
 * The scope is deliberately empty, so the child touches no remote service and writes
 * no rows: this is a test of the channel, not of the sync.
 */
final class LaneSupervisorSpawnTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $temporaryDirectory = '';

    private string $dataRoot = '';

    protected function setUp(): void
    {
        $base = $this->createTemporaryDirectory('lane-spawn') . '/lane-spawn';
        // Two directories on purpose. The lane temp directory holds only IPC FILES, and
        // shutdown() removes exactly that. Pointing the data root at it would have the
        // child scaffold subdirectories inside and make the cleanup assertion a lie
        // about production, where the two are nowhere near each other.
        $this->temporaryDirectory = $base . '/lanes';
        $this->dataRoot = $base . '/data';
        foreach ([$this->temporaryDirectory, $this->dataRoot] as $directory) {
            if (!mkdir($directory, 0777, true) && !is_dir($directory)) {
                self::fail('Could not create the test directory: ' . $directory);
            }
        }

        // The child inherits this process's environment, so without an explicit data
        // root it scaffolds one inside the checkout, and that decoy is not harmless: a
        // preview server started here without TABULARR_DATA_DIR would open the empty database in
        // it and render every list as merely blank. The putenv alone is not enough,
        // because resolve() memoizes for the process lifetime and an earlier test has
        // usually resolved already.
        putenv(AppDataRoot::ENV_VAR . '=' . $this->dataRoot);
        AppDataRoot::resetForTests();
    }

    protected function tearDown(): void
    {
        putenv(AppDataRoot::ENV_VAR);
        AppDataRoot::resetForTests();

    }

    public function testARealChildRunsAndItsProgressReachesTheParent(): void
    {
        $appDir = dirname(__DIR__, 4);
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn($appDir);

        $supervisor = new LaneSupervisor(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));

        $scope = new LaneScope(
            ScanPhases::lane('sonarr'),
            [],
            [],
            0,
            // 0 disables the parent-liveness check: PHPUnit's own PID would be alive
            // anyway, but naming it would make the test depend on its own runner.
            0,
            $this->temporaryDirectory . '/lane_sonarr_progress.ndjson',
        );

        $spawn = $supervisor->spawn([$scope], $this->temporaryDirectory);
        self::assertTrue($spawn->isSuccess(), 'Spawn failed: ' . $spawn->getMessage());
        self::assertSame(1, $spawn->getValue());

        /** @var list<array{phase: ScanPhase, type: string, note: string}> $events */
        $events = [];
        $supervisor->join(
            static function (
                EnrichmentLane $lane,
                ScanPhase      $phase,
                string         $type,
                int            $done,
                int            $total,
                string         $note,
            ) use (&$events): void {
                unset($lane, $done, $total);
                $events[] = ['phase' => $phase, 'type' => $type, 'note' => $note];
            },
        );

        $outcomes = $supervisor->outcomes();
        self::assertCount(1, $outcomes);
        self::assertTrue($outcomes[0]['ok'], 'Lane exited non-zero: ' . $outcomes[0]['message']);
        self::assertSame(0, $outcomes[0]['exitCode']);

        // The child reports its phase finished even with nothing to do. That "end" is
        // what lets the parent credit the lane's whole slice of the progress bar.
        $endEvents = array_values(array_filter($events, static fn(array $e): bool => $e['type'] === 'end'));
        self::assertNotSame([], $endEvents, 'The parent received no lane events at all.');
        self::assertSame(ScanPhases::of('sonarr'), $endEvents[0]['phase']);

        // The summary is consumed by the supervisor rather than forwarded, so it shows
        // up as an outcome, not an event.
        self::assertSame(['titles' => 0], $outcomes[0]['counts']);

        $supervisor->shutdown();
        self::assertDirectoryDoesNotExist($this->temporaryDirectory);
    }
}
