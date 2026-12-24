<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Diagnostics;

use App\Core\Diagnostics\AllocatorTrimGap;
use App\Core\Diagnostics\AllocatorTrimmer;
use App\Core\Diagnostics\MemoryMetric;
use App\Core\Diagnostics\MemoryReclaimer;
use App\Core\Diagnostics\ProcessMemoryReader;
use App\Core\Diagnostics\SqliteMemoryReleaser;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The reclaimer's whole job is to measure across the release, so the tests drive it
 * with fakes that MOVE the fixture reading when the right step runs. Physics matter
 * here and were measured on a production server: `PRAGMA shrink_memory` frees pages
 * into the C allocator and the process does NOT shrink. Only the allocator trim
 * returns them to the OS. The fake releaser therefore moves nothing and the fake
 * trimmer moves the reading; a reclaimer that skipped the trim, or trimmed before
 * releasing, fails these tests.
 */
final class MemoryReclaimerTest extends TestCase
{
    use CreatesTemporaryDirectories;
    public function testTheLaterMetricDescribesAReadingThatFallsBackFromPssToRss(): void
    {
        $this->writePss(100);
        $trimmer = $this->createMock(AllocatorTrimmer::class);
        $trimmer->expects(self::once())->method('trim')->willReturnCallback(function (): bool {
            unlink($this->procRoot . '/self/smaps_rollup');
            file_put_contents($this->procRoot . '/self/status', "VmRSS: 90 kB\n");

            return true;
        });

        $result = $this->reclaimer($this->releaser(), $trimmer)->reclaim();

        self::assertSame(100 * 1024, $result->beforeBytes);
        self::assertSame(90 * 1024, $result->afterBytes);
        self::assertSame(MemoryMetric::Rss, $result->metric);
    }

    private string $procRoot = '';

    /** @var list<string> Ordered step names recorded by the fakes, so call order is assertable. */
    public array $steps = [];

    protected function setUp(): void
    {
        $this->procRoot = $this->createTemporaryDirectory('reclaim-fixture') . '/reclaim-fixture';
        mkdir($this->procRoot . '/self', 0777, true);
        $this->steps = [];
    }

    protected function tearDown(): void
    {
        @rmdir($this->procRoot . '/self');
    }

    public function writePss(int $kilobytes): void
    {
        file_put_contents($this->procRoot . '/self/smaps_rollup', implode("\n", [
            '55a1e0c00000-7ffd1f7f2000 ---p 00000000 00:00 0                          [rollup]',
            'Rss:              999999 kB',
            'Pss:              ' . $kilobytes . ' kB',
        ]) . "\n");
    }

    /** A releaser that frees into the allocator: succeeds, moves NOTHING. */
    private function releaser(bool $succeeds = true): SqliteMemoryReleaser
    {
        return new class ($this, $succeeds) implements SqliteMemoryReleaser {
            public function __construct(
                private readonly MemoryReclaimerTest $test,
                private readonly bool $succeeds,
            ) {}

            public function releaseCachedMemory(): bool
            {
                $this->test->steps[] = 'release';

                return $this->succeeds;
            }
        };
    }

    /** A trimmer whose trim MOVES the reading to $afterKb. The OS getting pages back. */
    private function trimmer(?int $afterKb, ?bool $answer): AllocatorTrimmer
    {
        return new class ($this, $afterKb, $answer) implements AllocatorTrimmer {
            public function __construct(
                private readonly MemoryReclaimerTest $test,
                private readonly ?int $afterKb,
                private readonly ?bool $answer,
            ) {}

            public function trim(): ?bool
            {
                $this->test->steps[] = 'trim';
                if ($this->afterKb !== null) {
                    $this->test->writePss($this->afterKb);
                }

                return $this->answer;
            }

            public function gap(): ?AllocatorTrimGap
            {
                return $this->answer === null ? AllocatorTrimGap::NoFfi : null;
            }
        };
    }

    /** The result names why no trim ran, and names nothing when one did. */
    public function testTheResultCarriesTheTrimmersGapOnlyWhenNoTrimRan(): void
    {
        $this->writePss(1_000_000);

        $untrimmed = $this->reclaimer($this->releaser(), $this->trimmer(null, null))->reclaim();
        $trimmed = $this->reclaimer($this->releaser(), $this->trimmer(900_000, true))->reclaim();

        self::assertSame(AllocatorTrimGap::NoFfi, $untrimmed->trimGap);
        self::assertNull($trimmed->trimGap);
    }

    private function reclaimer(SqliteMemoryReleaser $releaser, AllocatorTrimmer $trimmer): MemoryReclaimer
    {
        return new MemoryReclaimer($releaser, new ProcessMemoryReader($this->procRoot), $trimmer);
    }

    public function testReportsTheDropTheTrimProduces(): void
    {
        $this->writePss(1_400_000);
        $result = $this->reclaimer($this->releaser(), $this->trimmer(900_000, true))->reclaim();

        self::assertSame(1_400_000 * 1024, $result->beforeBytes);
        self::assertSame(900_000 * 1024, $result->afterBytes);
        self::assertSame(500_000 * 1024, $result->freedBytes());
        self::assertSame(MemoryMetric::Pss, $result->metric);
        self::assertTrue($result->sqliteReleased);
        self::assertTrue($result->allocatorTrimmed);
        self::assertTrue($result->wasMeasured());
    }

    /**
     * The trim hands the ALLOCATOR's free space to the OS, so everything that frees
     * into the allocator (SQLite, the cycle collector) must have run first. A trim
     * before the release would return only whatever happened to be free already and
     * report an honest-looking near-zero.
     */
    public function testTrimsAfterReleasingNeverBefore(): void
    {
        $this->writePss(1_000_000);
        $this->reclaimer($this->releaser(), $this->trimmer(900_000, true))->reclaim();

        self::assertSame(['release', 'trim'], $this->steps);
    }

    /**
     * PHP's allocator keeps whole 2 MB blocks it no longer uses for the next allocation, so a
     * release gives those back too before the trim, which is what a scan lane that waits between
     * its rounds needs. Measured on PHP 8.5, 64 MB of freed strings left 48 MB held until
     * `gc_mem_caches()` ran and 4 MB after it. It runs in a process of its own, because a block
     * that an earlier test left a live value in is not empty, so it stays held whatever the
     * release does, and the reading then depends on which tests ran before it.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testHandsBackTheBlocksPhpKeptForLater(): void
    {
        $this->writePss(1_000_000);
        $strings = [];
        for ($i = 0; $i < 600_000; $i++) {
            $strings[] = str_repeat('x', 40) . $i;
        }
        unset($strings);
        $heldBefore = memory_get_usage(true);
        $heldAtTrim = 0;
        $trimmer = $this->createMock(AllocatorTrimmer::class);
        $trimmer->expects(self::once())->method('trim')->willReturnCallback(static function () use (&$heldAtTrim): bool {
            $heldAtTrim = memory_get_usage(true);

            return true;
        });

        $this->reclaimer($this->releaser(), $trimmer)->reclaim();

        self::assertLessThan($heldBefore - 16 * 1024 * 1024, $heldAtTrim, 'PHP still held the freed blocks when the allocator was trimmed.');
    }

    /**
     * A process that GREW between the two readings (another thread served a request
     * mid-release) must not report a negative saving as an unsigned byte count.
     */
    public function testGrowthDuringTheReleaseReportsZeroFreedRatherThanNegative(): void
    {
        $this->writePss(900_000);
        $result = $this->reclaimer($this->releaser(), $this->trimmer(950_000, true))->reclaim();

        self::assertSame(0, $result->freedBytes());
    }

    public function testUnreadableProcMeansUnmeasuredRatherThanZeroFreed(): void
    {
        $this->writePss(1_000_000);
        unlink($this->procRoot . '/self/smaps_rollup');

        $result = $this->reclaimer($this->releaser(), $this->trimmer(null, true))->reclaim();

        self::assertFalse($result->wasMeasured());
        self::assertNull($result->beforeBytes);
        self::assertSame(0, $result->freedBytes());
        self::assertStringContainsString('could not be read', $result->note());
    }

    /**
     * The distinction the whole action exists to draw, updated for what production
     * taught us: a big drop means real memory went back to the OS; a token drop
     * WITH a working trim means there was genuinely little cached (the rest is the
     * interpreter/OPcache/Go side); a token drop with NO trim available means the
     * pages are stuck in the allocator and FFI is the missing piece. Mixing these
     * up sends the user tuning the wrong layer.
     */
    public function testNoteSeparatesRealDropEmptyCacheAndMissingTrim(): void
    {
        $this->writePss(1_000_000);
        $freed = $this->reclaimer($this->releaser(), $this->trimmer(400_000, true))->reclaim();
        self::assertStringContainsString('OS has it back', $freed->note());

        $this->writePss(1_000_000);
        $emptyCache = $this->reclaimer($this->releaser(), $this->trimmer(999_000, false))->reclaim();
        self::assertStringContainsString('little cached to give back', $emptyCache->note());
        self::assertStringContainsString('Go side', $emptyCache->note());

        $this->writePss(1_000_000);
        $noTrim = $this->reclaimer($this->releaser(), $this->trimmer(null, null))->reclaim();
        self::assertStringContainsString('no FFI extension', $noTrim->note());
        self::assertStringNotContainsString('ffi.enable', $noTrim->note());
    }

    /** A refused PRAGMA must not be reported as "nothing was cached". */
    public function testARefusedPragmaIsReportedAsSuchNotAsAnEmptyCache(): void
    {
        $this->writePss(1_000_000);
        $result = $this->reclaimer($this->releaser(succeeds: false), $this->trimmer(null, true))->reclaim();

        self::assertFalse($result->sqliteReleased);
        self::assertStringContainsString('refused', $result->note());
    }

    public function testReleasesAndTrimsExactlyOncePerCall(): void
    {
        $this->writePss(1_000_000);
        $reclaimer = $this->reclaimer($this->releaser(), $this->trimmer(900_000, true));

        $reclaimer->reclaim();
        $reclaimer->reclaim();

        self::assertSame(['release', 'trim', 'release', 'trim'], $this->steps);
    }
}
