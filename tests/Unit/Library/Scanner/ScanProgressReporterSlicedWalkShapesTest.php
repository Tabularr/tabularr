<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Core\Logging\LoggerInterface;
use App\Library\Scanner\Progress\MediaInfoReadCosts;
use App\Library\Scanner\Progress\ScanStepCatalog;
use App\Library\Scanner\ScanProgressReporter;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanPhase;
use App\Library\ValueObjects\ScanPlan;
use App\Library\ValueObjects\ScanWorkload;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\RecordingScanProgressListener;

/**
 * A walk the planner split into slices it could not size, in every scan shape that walks:
 * a large library's first scan after a purge met 12 slices of about 1,400 to 63,000 files in turn.
 */
final class ScanProgressReporterSlicedWalkShapesTest extends TestCase
{
    /** Each slice's new audio and video files, in the order a large library's walk met them. */
    private const array SLICES = [
        [0, 31_004], [0, 35_411], [0, 53_096], [0, 14_762], [101, 7_177], [13_138, 10_602],
        [3_233, 40_482], [6_632, 40_112], [1_804, 20_962], [287_773, 29_344], [15_100, 57_671], [201, 22_821],
    ];

    private const array CONNECTIONS = ['radarr', 'sonarr', 'lidarr', 'plex', 'jellyfin', 'emby', 'themoviedb', 'thetvdb'];

    /** @return iterable<string, array{ScanGates}> */
    public static function shapesSpentByWeights(): iterable
    {
        yield 'Scan & Update' => [ScanGates::scanAndUpdate()];
        yield 'Deep Scan & Update' => [ScanGates::deepScanAndUpdate()];
    }

    /**
     * A shape spent by weights counts the walk against the files walked so far, and each slice
     * raises that total. The walk keeps inside its own band, which is 2 points or fewer.
     */
    #[DataProvider('shapesSpentByWeights')]
    public function testASlicedWalkKeepsInsideItsBandOfABarSpentByWeights(ScanGates $gates): void
    {
        [$reporter, $listener, $clock] = $this->reporter($gates);
        $reporter->beginPhase(ScanPhase::reconcile(), 0, 'building file list…');
        $done = 0;
        $walked = 0;
        $last = 0;
        foreach (self::SLICES as [$audio, $video]) {
            $walked += $audio + $video;
            foreach ([0.25, 0.5, 0.75, 1.0] as $share) {
                $clock->advance(60.0);
                $reporter->advance($done + (int) round($share * ($audio + $video)), $walked);
                self::assertGreaterThanOrEqual($last, $listener->last()[1], 'The bar never moves backwards.');
                $last = $listener->last()[1];
            }
            $done = $walked;
        }

        self::assertLessThan($reporter->plan()->endPercentOf(ScanPhase::reconcile()), $last);
    }

    /**
     * A plain scan with no media server or media manager runs media info as its own step, and
     * nothing counts the files before the walk. The walk ends within its share of the scan.
     */
    public function testAPlainScanWithNoMediaServerEndsTheWalkWithinItsShare(): void
    {
        [$reporter, $listener, $clock] = $this->reporter(ScanGates::scan(), []);
        $walkSeconds = $this->walk($reporter, $clock);
        $atWalkEnd = $listener->last()[1];

        // What the rest of the scan takes at the cost model's own costs.
        $audio = array_sum(array_column(self::SLICES, 0));
        $video = array_sum(array_column(self::SLICES, 1));
        $rest = $audio * 0.0188 + $video * 0.0474;
        self::assertLessThanOrEqual((int) ceil(100 * $walkSeconds / ($walkSeconds + $rest)) + 2, $atWalkEnd);
        self::assertGreaterThanOrEqual(25, $atWalkEnd);
    }

    /**
     * A music-only scan's walk is audio, and the media servers counted its tracks. The walk ends
     * within its share of the walk and media info, the least the rest of the scan takes.
     */
    public function testAMusicScanCountedByTheMediaServersEndsTheWalkAtItsShare(): void
    {
        [$reporter, $listener, $clock] = $this->reporter(ScanGates::scan(), ['lidarr', 'plex']);
        $slices = [[60_000, 0], [90_000, 0], [40_000, 0], [110_000, 0]];
        $reporter->expectWalk(300_000, 300_000);
        $walkSeconds = $this->walk($reporter, $clock, $slices, audioSeconds: 0.0173);
        $atWalkEnd = $listener->last()[1];

        $mediaInfo = 300_000 * 0.0188;
        self::assertLessThanOrEqual((int) ceil(100 * $walkSeconds / ($walkSeconds + $mediaInfo)), $atWalkEnd);
        self::assertGreaterThanOrEqual(20, $atWalkEnd);
    }

    /**
     * Walks the slices at the cost model's costs, sizing each as the walk reaches it, and
     * returns the walk's seconds.
     *
     * @param list<array{int, int}> $slices
     */
    private function walk(ScanProgressReporter $reporter, SettableMonotonicClock $clock, array $slices = self::SLICES, float $audioSeconds = 0.0173): float
    {
        $reporter->beginPhase(ScanPhase::reconcile(), 0, 'building file list…');
        $start = $clock->now;
        $done = 0;
        $seconds = 0.0;
        foreach ($slices as $index => [$audio, $video]) {
            $left = count($slices) - $index - 1;
            $reporter->sizeWorkload(new ScanWorkload(
                newAudioFiles: $audio,
                newVideoFiles: $video,
                newMusicTitles: intdiv($audio, 13),
                newOtherTitles: intdiv($video, 8),
            ), $left, $left);
            foreach ([[$audio, true, $audioSeconds], [$video, false, 0.0356]] as [$files, $isAudio, $cost]) {
                for ($file = 1; $file <= $files; $file++) {
                    $reporter->countFile($isAudio);
                    if ($file % 1_000 === 0 || $file === $files) {
                        $clock->advance(($file % 1_000 === 0 ? 1_000 : $file % 1_000) * $cost);
                        $reporter->advance($done + $file, $done + $files);
                    }
                }
                $done += $files;
            }
            $seconds = $clock->now - $start;
        }

        return $seconds;
    }

    /**
     * @param list<string> $connections
     * @return array{ScanProgressReporter, RecordingScanProgressListener, SettableMonotonicClock}
     */
    private function reporter(ScanGates $gates, array $connections = self::CONNECTIONS): array
    {
        $clock = new SettableMonotonicClock();
        $listener = new RecordingScanProgressListener();

        return [
            new ScanProgressReporter(
                ScanPlan::fromGates($gates, $connections),
                $listener,
                $clock,
                self::createStub(LoggerInterface::class),
                new ScanStepCatalog(new MediaInfoReadCosts(8)),
            ),
            $listener,
            $clock,
        ];
    }
}
