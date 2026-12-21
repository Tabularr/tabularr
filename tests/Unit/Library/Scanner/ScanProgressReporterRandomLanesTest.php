<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Core\Logging\LoggerInterface;
use App\Library\Scanner\Progress\MediaInfoReadCosts;
use App\Library\Scanner\Progress\MediaInfoStep;
use App\Library\Scanner\Progress\ScanStepCatalog;
use App\Library\Scanner\ScanProgressReporter;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanPhase;
use App\Library\ValueObjects\ScanPlan;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\RecordingScanProgressListener;
use Tests\Support\Scanner\ScanPhases;

/**
 * Random scans whose media info step runs beside lanes, where three things move the bar's
 * reckoning in the middle of the run: Automatic settles on a number of MediaInfo reads at once,
 * and may settle again on another, wave 2 says how many of its lanes run side by side, and each
 * wave 2 lane counts a pass of its own, from its own process or from the scanning process, in
 * whatever order the services answer. The bar never goes back through any of it.
 */
final class ScanProgressReporterRandomLanesTest extends TestCase
{
    public function testTheBarNeverGoesBackWhileReadsSettleAndWaveTwoLanesRunSideBySide(): void
    {
        for ($seed = 1; $seed <= 300; $seed++) {
            mt_srand($seed);
            $this->scan($seed);
        }
    }

    private function scan(int $seed): void
    {
        $clock = new SettableMonotonicClock();
        $listener = new RecordingScanProgressListener();
        $ceiling = mt_rand(1, 8);
        $reporter = new ScanProgressReporter(
            ScanPlan::fromGates(ScanGates::scan(), ['sonarr', 'radarr', 'lidarr', 'plex', 'jellyfin', 'emby']),
            $listener,
            $clock,
            self::createStub(LoggerInterface::class),
            new ScanStepCatalog(new MediaInfoReadCosts($ceiling)),
        );
        /** @var list<int> $percents */
        $percents = [];
        $steps = [];
        $sample = static function (string $step) use (&$percents, &$steps, $listener): void {
            if ($listener->events !== []) {
                $percents[] = $listener->last()[1];
                $steps[] = $step;
            }
        };

        $lanes = array_values(array_filter(
            [ScanPhases::of('lidarr'), ScanPhases::of('plex'), ScanPhases::of('jellyfin'), ScanPhases::of('emby')],
            static fn(): bool => mt_rand(0, 4) > 0,
        ));
        $mediaInfo = ScanPhase::mediaInfo();
        $reporter->beginConcurrentGroup([$mediaInfo, ...$lanes], $mediaInfo);
        $sample('group');
        $files = mt_rand(1, 30_000);
        $audio = mt_rand(0, 1) === 1 ? mt_rand(0, $files) : 0;
        MediaInfoStep::in($reporter)?->size($audio, $files - $audio);
        foreach ($lanes as $lane) {
            if (mt_rand(0, 3) > 0) {
                $reporter->holdLaneAt($lane, mt_rand(0, 60) / 100, mt_rand(0, 20_000));
            }
        }
        $sample('held');

        // Wave 1: media info reads beside the lanes, and Automatic settles, sometimes twice.
        $done = 0;
        $open = $lanes;
        $laneDone = array_fill(0, count($lanes), 0);
        while ($done < $files) {
            $chunk = min($files - $done, max(1, intdiv($files, mt_rand(5, 40))));
            for ($file = 0; $file < $chunk; $file += 25) {
                $reporter->countFile($done + $file < $audio);
            }
            $done += $chunk;
            $clock->advance($chunk * mt_rand(1, 60) / 1000 + 0.2);
            $reporter->advanceLane($mediaInfo, $done, $files);
            $sample('media info ' . $done);
            if (mt_rand(0, 5) === 0) {
                MediaInfoStep::in($reporter)?->useReads(mt_rand(1, $ceiling));
                $reporter->advanceLane($mediaInfo, $done, $files);
                $sample('settled');
            }
            if (mt_rand(0, 9) === 0) {
                $reporter->waveTwoRunsAtOnce(mt_rand(1, 4));
                $sample('at once, early');
            }
            foreach ($open as $index => $lane) {
                if (mt_rand(0, 2) === 0) {
                    $laneDone[$index] = min(100, $laneDone[$index] + mt_rand(1, 40));
                    $reporter->advanceLane($lane, $laneDone[$index], 100);
                    $sample('lane');
                }
                if ($laneDone[$index] >= 100 || mt_rand(0, 12) === 0) {
                    $reporter->endLane($lane);
                    unset($open[$index]);
                    $sample('lane end');
                }
            }
        }
        foreach ($open as $lane) {
            $reporter->endLane($lane);
            $sample('lane end');
        }
        $reporter->endLane($mediaInfo);
        $sample('media info end');

        // Wave 2: some lanes count a pass from their own process, the rest from this one.
        $own = array_values(array_filter($lanes, static fn(): bool => mt_rand(0, 1) === 1));
        $here = array_values(array_filter($lanes, static fn(ScanPhase $lane): bool => !in_array($lane, $own, true)));
        if (mt_rand(0, 2) > 0) {
            $reporter->waveTwoRunsAtOnce(count($own) + ($here === [] ? 0 : 1));
            $sample('at once');
        }
        $passDone = [];
        foreach ($own as $lane) {
            if (mt_rand(0, 4) > 0) {
                $reporter->openLanePass($lane, 'music', mt_rand(1, 2), mt_rand(0, 1) === 1);
                $sample('pass open');
            }
            $passDone[$lane->value] = 0;
        }
        $hereLeft = $here;
        $working = $own;
        while ($working !== [] || $hereLeft !== []) {
            $clock->advance(mt_rand(1, 400) / 10);
            if ($hereLeft !== [] && mt_rand(0, 1) === 1) {
                $lane = array_shift($hereLeft);
                $reporter->setParentLane($lane, 'titles read during the scan', mt_rand(1, 2), mt_rand(0, 1) === 1);
                $total = mt_rand(0, 500);
                for ($step = 1; $step <= 4 && $total > 0; $step++) {
                    $clock->advance(mt_rand(1, 50) / 10);
                    $reporter->advance(intdiv($total * $step, 4), $total);
                    $sample('here');
                }
                $reporter->endLane($lane);
                $sample('here end');
                continue;
            }
            if ($working === []) {
                continue;
            }
            $index = array_rand($working);
            $lane = $working[$index];
            $passDone[$lane->value] = min(200, $passDone[$lane->value] + mt_rand(0, 90));
            $reporter->advanceLaneFromChild($lane, $passDone[$lane->value], mt_rand(0, 3) === 0 ? 260 : 200);
            $sample('child');
            if ($passDone[$lane->value] >= 200 || mt_rand(0, 9) === 0) {
                $reporter->endLane($lane);
                unset($working[$index]);
                $sample('child end');
            }
        }
        $reporter->endConcurrentGroup();
        $sample('group end');

        self::assertGreaterThan($percents[0], $percents[count($percents) - 1], sprintf('Seed %d: the bar moved at all.', $seed));
        for ($at = 1, $count = count($percents); $at < $count; $at++) {
            self::assertGreaterThanOrEqual(
                $percents[$at - 1],
                $percents[$at],
                sprintf('Seed %d: the bar went from %d to %d at "%s", after "%s".', $seed, $percents[$at - 1], $percents[$at], $steps[$at], $steps[$at - 1]),
            );
        }
    }
}
