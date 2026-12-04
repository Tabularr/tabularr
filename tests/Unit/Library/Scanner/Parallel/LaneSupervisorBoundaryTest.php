<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner\Parallel;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Process\WindowsProcessTree;
use App\Library\Scanner\Parallel\EnrichmentLane;
use App\Library\Scanner\Parallel\LaneScope;
use App\Library\Scanner\Parallel\LaneSupervisor;
use App\Library\ValueObjects\ScanPhase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Scanner\LaneProcessBoundary;
use Tests\Support\Scanner\ScanPhases;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Pins lane failure isolation and progress framing through simulated process boundaries. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class LaneSupervisorBoundaryTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $appDir;
    private string $ipcDir;
    private string $progressFile;
    private SpyLogger $logger;
    /** @var list<array{EnrichmentLane, ScanPhase, string, int, int, string, float}> */
    private array $events = [];

    protected function setUp(): void
    {
        require_once dirname(__DIR__, 4) . '/Support/Scanner/LaneProcessBoundary.php';
        // The tree kill takes its taskkill fallback, which the boundary records, never kernel32.
        (new \ReflectionProperty(WindowsProcessTree::class, 'kernel32'))->setValue(null, false);
        $root = $this->createTemporaryDirectory('lane-boundary');
        $this->appDir = $root . '/app';
        $this->ipcDir = $root . '/ipc';
        mkdir($this->appDir . '/bin', 0777, true);
        mkdir($this->ipcDir);
        file_put_contents($this->appDir . '/bin/scan-enrich.php', "<?php\n");
        $this->progressFile = $this->ipcDir . '/progress.ndjson';
        LaneProcessBoundary::$progressFile = $this->progressFile;
        $this->logger = new SpyLogger();
    }

    public function testADeadLaneKeepsOnlyItsStderrTailAndDoesNotFailTheJoin(): void
    {
        LaneProcessBoundary::$exitCode = 3;
        LaneProcessBoundary::$stderr = str_repeat('x', 2100) . 'connection refused';
        $supervisor = $this->spawn();
        $supervisor->join($this->collect(...));
        $outcome = $supervisor->outcomes()[0];

        self::assertSame(
            [false, 3, substr(LaneProcessBoundary::$stderr, -2000), [], [], 1],
            [$outcome['ok'], $outcome['exitCode'], $outcome['message'], $outcome['counts'],
                $this->events, LaneProcessBoundary::$closes],
        );
    }

    public function testADeadLaneWithoutStderrReportsItsExitCode(): void
    {
        LaneProcessBoundary::$exitCode = 9;
        $supervisor = $this->spawn();
        $supervisor->join($this->collect(...));

        self::assertSame('exited with code 9', $supervisor->outcomes()[0]['message']);
    }

    public function testAHungLaneIsKilledAfterTheStallTimeoutAndNeverRerun(): void
    {
        LaneProcessBoundary::$running = true;
        LaneProcessBoundary::$honorsTerminate = false;
        LaneProcessBoundary::$pollSeconds = SettingsRegistry::SCAN_LANE_STALL_TIMEOUT_SECONDS;
        $supervisor = $this->spawn();
        $ticks = 0;
        $supervisor->join($this->collect(...), static function () use (&$ticks): void {
            $ticks++;
        });
        $supervisor->terminateAll();
        $outcome = $supervisor->outcomes()[0];

        self::assertSame(
            [false, false, 'terminated', 1, 2, 1, ['taskkill', '/F', '/T', '/PID', '12345']],
            [$supervisor->hasRunningChildren(), $outcome['ok'], $outcome['message'],
                LaneProcessBoundary::$terminations, LaneProcessBoundary::$closes, $ticks,
                LaneProcessBoundary::$commands[1]],
        );
    }

    public function testATerminatedLaneNeedsNoEscalationWhenItStopsDuringGrace(): void
    {
        LaneProcessBoundary::$running = true;
        $supervisor = $this->spawn();
        $supervisor->terminateAll();

        self::assertSame([1, 1, false], [count(LaneProcessBoundary::$commands),
            LaneProcessBoundary::$terminations, $supervisor->outcomes()[0]['ok']]);
    }

    public function testTheClosingSummarySurvivesTheExitAndFiltersInvalidIds(): void
    {
        $supervisor = $this->spawn();
        LaneProcessBoundary::$closingProgress = "{\"type\":\"summary\",\"phase\":\"radarr\",\"counts\":{\"matched\":\"7\"},\"merge\":[0,5,-1,\"6\"],\"changed\":{\"titles\":[5,0],\"files\":[50]}}\n";
        $supervisor->join($this->collect(...));
        $outcome = $supervisor->outcomes()[0];

        self::assertSame([true, ['matched' => 7], [5, 6], ['titles' => [5], 'volumes' => [], 'entries' => [], 'files' => [50]], []], [$outcome['ok'],
            $outcome['counts'], $outcome['mergeTitleIds'], $outcome['changedRows']->toArray(), $this->events]);
    }

    public function testGarbageAndPartialLinesDoNotCreateEventsOrBroadenTheScope(): void
    {
        $supervisor = $this->spawn();
        file_put_contents($this->progressFile, "garbage\nnull\n{}\n{\"phase\":\"unknown\"}\n\n{\"type\":\"progress\",\"phase\":\"radarr\",\"done\":2");
        $supervisor->drain($this->collect(...));
        $before = $this->events;
        file_put_contents($this->progressFile, ",\"total\":8,\"note\":\"working\",\"fraction\":0.25}\n", FILE_APPEND);
        $supervisor->drain($this->collect(...));
        $supervisor->drain($this->collect(...));

        self::assertSame(
            [[], [[ScanPhases::lane('radarr'), ScanPhases::of('radarr'), 'progress', 2, 8, 'working', 0.25]]],
            [$before, $this->events],
        );
    }

    public function testTruncationDropsTheOldPartialLineAndReadsTheReplacementOnce(): void
    {
        $supervisor = $this->spawn();
        file_put_contents($this->progressFile, str_repeat('x', 200));
        $supervisor->drain($this->collect(...));
        file_put_contents($this->progressFile, "{\"type\":\"progress\",\"phase\":\"radarr\",\"done\":1}\n");
        $supervisor->drain($this->collect(...));
        $supervisor->drain($this->collect(...));

        self::assertSame([[ScanPhases::lane('radarr'), ScanPhases::of('radarr'), 'progress', 1, 0, '', 0.0]], $this->events);
    }

    public function testAFailedSummaryRemainsFailedAfterASuccessfulExit(): void
    {
        $supervisor = $this->spawn();
        file_put_contents($this->progressFile, "{\"type\":\"summary\",\"phase\":\"radarr\",\"counts\":false,\"merge\":false,\"ok\":false,\"note\":\"fetch refused\"}\n");
        $supervisor->join($this->collect(...));
        $outcome = $supervisor->outcomes()[0];

        self::assertSame([false, 0, 'fetch refused', [], []], [$outcome['ok'], $outcome['exitCode'],
            $outcome['message'], $outcome['counts'], $outcome['mergeTitleIds']]);
    }

    public function testShutdownRemovesOnlyTheRunFiles(): void
    {
        $supervisor = $this->spawn();
        mkdir($this->ipcDir . '/keep');
        $supervisor->shutdown();

        self::assertSame([false, false, true], [is_file($this->progressFile),
            is_file($this->ipcDir . '/lane_radarr_scope.json'), is_dir($this->ipcDir . '/keep')]);
    }

    public function testARefusedSpawnReturnsAFailureWithoutTrackingAChild(): void
    {
        LaneProcessBoundary::$openFails = true;
        $supervisor = $this->supervisor();
        $result = $supervisor->spawn([$this->scope()], $this->ipcDir);

        self::assertSame([true, [], false], [$result->isFailure(), $supervisor->outcomes(),
            $supervisor->hasRunningChildren()]);
    }

    private function spawn(): LaneSupervisor
    {
        $supervisor = $this->supervisor();
        $result = $supervisor->spawn([$this->scope()], $this->ipcDir);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        return $supervisor;
    }

    private function supervisor(): LaneSupervisor
    {
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn($this->appDir);
        $clock = self::createStub(\App\Core\Utils\MonotonicClock::class);
        $clock->method('now')->willReturnCallback(static fn(): float => LaneProcessBoundary::$now);
        return new LaneSupervisor($clock, $config, $this->logger);
    }

    private function scope(): LaneScope
    {
        return new LaneScope(ScanPhases::lane('radarr'), ['/media/Film'], ['/media'], 0, 0, $this->progressFile);
    }

    public function collect(EnrichmentLane $lane, ScanPhase $phase, string $type, int $done, int $total, string $note, float $fraction): void
    {
        $this->events[] = [$lane, $phase, $type, $done, $total, $note, $fraction];
    }
}
