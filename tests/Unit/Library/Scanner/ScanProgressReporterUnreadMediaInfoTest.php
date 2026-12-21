<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Config\SettingsRegistry;
use App\Core\Logging\LoggerInterface;
use App\Library\Scanner\Progress\MediaInfoReadCosts;
use App\Library\Scanner\Progress\MediaInfoStep;
use App\Library\Scanner\Progress\ScanStepCatalog;
use App\Library\Scanner\Progress\WalkStep;
use App\Library\Scanner\ScanProgressReporter;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanPhase;
use App\Library\ValueObjects\ScanPlan;
use App\Library\ValueObjects\ScanWorkload;
use App\MediaInfo\DetailedMediaInfoMode;
use App\MediaInfo\MediaInfoParseSpeed;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\RecordingScanProgressListener;

/**
 * Replays two Library Scans whose MediaInfo step takes far longer than the walk's count of new
 * files says, through the real reporter, and checks the bar against the elapsed time.
 *
 * The first is a scan of 20,000 files that an earlier scan indexed and left without MediaInfo,
 * so its walk finds nothing new and its MediaInfo step reads all 20,000. A lab run of it showed
 * 97% at 339 of 20,000 files and stayed there, because the walk had spent the bar before the
 * MediaInfo step knew its files. The second reads 4,000 new files with MediaInfo Workers on
 * Automatic, which may use 8 reads at once and settles on 2, so each file takes four times what
 * the bar reckoned with 8.
 */
final class ScanProgressReporterUnreadMediaInfoTest extends TestCase
{
    private SettableMonotonicClock $clock;

    private RecordingScanProgressListener $listener;

    /** @var list<array{float, int}> elapsed seconds and the bar at that moment */
    private array $samples = [];

    public function testAScanThatOnlyReadsTheMediaInfoAnEarlierScanLeftUnreadKeepsTheBarBesideTheTime(): void
    {
        $files = 20_000;
        $costs = new MediaInfoReadCosts(8);
        $reporter = $this->reporter($costs);
        $startedAt = $this->clock->now;

        $reporter->beginPhase(ScanPhase::reconcile(), 0, 'building file list');
        // What the scan counts before its walk's first slice returns: the files in its scope
        // that have no MediaInfo.
        MediaInfoStep::in($reporter)?->expectUnread(0, $files);
        $reporter->sizeWorkload(new ScanWorkload(knownOtherFiles: $files));
        $walkSeconds = $files * WalkStep::KNOWN_FILE_COST_MICROSECONDS / 1_000_000;
        $this->walk($walkSeconds, $startedAt, static function (float $share) use ($reporter, $files): void {
            $reporter->advance((int) round($share * $files), $files);
        });
        $reporter->endPhase();

        $this->readMediaInfo($reporter, $files, $costs->fileSeconds(false), $startedAt, 339, null);

        $total = $this->clock->now - $startedAt;
        [$lead] = $this->worst($total);
        self::assertLessThanOrEqual(5.0, $lead, sprintf('The bar ran %.1f points ahead of the elapsed time.', $lead));
        self::assertSame(100, $this->listener->last()[1]);
    }

    public function testTheBarSizesMediaInfoByTheReadsAutomaticSettledOn(): void
    {
        $files = 4_000;
        $costs = new MediaInfoReadCosts(8);
        $reporter = $this->reporter($costs);
        $startedAt = $this->clock->now;

        $reporter->beginPhase(ScanPhase::reconcile(), 0, 'building file list');
        $reporter->sizeWorkload(new ScanWorkload(newVideoFiles: $files, newOtherTitles: 400));
        $this->walk(1.0, $startedAt, static function (float $share) use ($reporter, $files): void {
            $reporter->advance((int) round($share * $files), $files);
        });
        $reporter->endPhase();

        // Automatic settles on 2 reads at once after 200 files, so each file takes four times
        // what 8 reads at once would take.
        $this->readMediaInfo($reporter, $files, new MediaInfoReadCosts(2)->fileSeconds(false), $startedAt, 200, 2);

        $total = $this->clock->now - $startedAt;
        [$lead] = $this->worst($total);
        self::assertLessThanOrEqual(5.0, $lead, sprintf('The bar ran %.1f points ahead of the elapsed time.', $lead));
    }

    /**
     * While Detailed MediaInfo is Automatic the scan's costs read at the fast level, and a scan
     * that finds up to 100 new files reads each of them in detail, which takes 9 times as long.
     * The MediaInfo step says so when it sizes its files, so its bar moves as the bar of a scan
     * set to read every file in detail does, rather than reckoning with the fast cost and running
     * ahead, 38.9 points ahead of the time in this scan of 60 files.
     */
    public function testAScanThatReadsItsFewNewFilesInDetailPricesThemSo(): void
    {
        $automatic = $this->barOfAScanOf60NewFiles(new MediaInfoReadCosts(2, MediaInfoParseSpeed::Fast, detailedUpTo: DetailedMediaInfoMode::AUTOMATIC_DETAILED_FILES), true);
        $inDetail = $this->barOfAScanOf60NewFiles(new MediaInfoReadCosts(2, MediaInfoParseSpeed::detailed()), false);

        self::assertSame($inDetail, $automatic);
    }

    /**
     * The bar's samples of a scan of 60 new films whose MediaInfo is read in detail, with
     * `$costs` and what its MediaInfo step says about reading in detail.
     *
     * @return list<array{float, int}>
     */
    private function barOfAScanOf60NewFiles(MediaInfoReadCosts $costs, bool $saysInDetail): array
    {
        $files = 60;
        $reporter = $this->reporter($costs);
        $startedAt = $this->clock->now;
        $reporter->beginPhase(ScanPhase::reconcile(), 0, 'building file list');
        $reporter->sizeWorkload(new ScanWorkload(newVideoFiles: $files, newOtherTitles: $files));
        $this->walk(0.5, $startedAt, static function (float $share) use ($reporter, $files): void {
            $reporter->advance((int) round($share * $files), $files);
        });
        $reporter->endPhase();

        $this->readMediaInfo($reporter, $files, new MediaInfoReadCosts(2)->fileSeconds(false), $startedAt, 0, null, $saysInDetail);

        return array_map(static fn(array $sample): array => [round($sample[0], 3), $sample[1]], $this->samples);
    }

    private function reporter(MediaInfoReadCosts $costs): ScanProgressReporter
    {
        $this->clock = new SettableMonotonicClock();
        $this->listener = new RecordingScanProgressListener();
        $this->samples = [];

        return new ScanProgressReporter(
            ScanPlan::fromGates(ScanGates::scan(), []),
            $this->listener,
            $this->clock,
            self::createStub(LoggerInterface::class),
            new ScanStepCatalog($costs),
        );
    }

    /**
     * The MediaInfo step reads `$files` files at `$secondsEach` each, then each later step of the
     * plan takes a second. At `$settleAt` files the reads at once settle on `$settled`, when given.
     * `$inDetail` is what the step says about reading its files in detail.
     */
    private function readMediaInfo(ScanProgressReporter $reporter, int $files, float $secondsEach, float $startedAt, int $settleAt, ?int $settled, bool $inDetail = false): void
    {
        foreach ($reporter->plan()->phases as $phase) {
            if ($phase === ScanPhase::reconcile()) {
                continue;
            }
            $reporter->beginPhase($phase);
            if ($phase !== ScanPhase::mediaInfo()) {
                $this->moveTo($this->clock->now + 1.0, $startedAt);
                $reporter->advance(1, 1);
                $reporter->endPhase();
                continue;
            }
            MediaInfoStep::in($reporter)?->size(0, $files, $inDetail);
            $reporter->advance(0, $files);
            for ($read = 1; $read <= $files; $read++) {
                $this->clock->now += $secondsEach;
                $reporter->countFile(false);
                if ($settled !== null && $read === $settleAt) {
                    MediaInfoStep::in($reporter)?->useReads($settled);
                }
                $reporter->advance($read, $files);
                if ($read % 20 === 0 || $read === $settleAt) {
                    $this->moveTo($this->clock->now, $startedAt);
                }
            }
            $reporter->endPhase();
        }
    }

    /** Moves the clock over `$seconds` in twenty intervals, reporting each interval's share. */
    private function walk(float $seconds, float $startedAt, \Closure $report): void
    {
        $start = $this->clock->now;
        for ($step = 1; $step <= 20; $step++) {
            $this->moveTo($start + $seconds * $step / 20, $startedAt);
            $report($step / 20);
        }
    }

    private function moveTo(float $now, float $startedAt): void
    {
        $this->clock->now = max($this->clock->now, $now);
        $this->samples[] = [$this->clock->now - $startedAt, $this->listener->last()[1]];
    }

    /**
     * The furthest the bar ran ahead of and behind the elapsed time, in points.
     *
     * @return array{float, float}
     */
    private function worst(float $total): array
    {
        $lead = 0.0;
        $lag = 0.0;
        foreach ($this->samples as [$elapsed, $percent]) {
            $time = 100 * $elapsed / $total;
            $lead = max($lead, $percent - $time);
            $lag = max($lag, $time - $percent);
        }

        return [$lead, $lag];
    }
}
