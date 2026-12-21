<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Core\Logging\LoggerInterface;
use App\Library\Scanner\Progress\MediaInfoReadCosts;
use App\Library\Scanner\Progress\MetadataProviderStep;
use App\Library\Scanner\Progress\ScanStepCatalog;
use App\Library\Scanner\ScanProgressReporter;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanPhase;
use App\Library\ValueObjects\ScanPlan;
use App\Library\ValueObjects\ScanWorkload;
use App\MetadataProvider\Models\MetadataProviderPassKind;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\RecordingScanProgressListener;

/**
 * Random scans of every shape that walks, with slices the pre-count over- or under-counted,
 * phase totals that grow or step back, and providers counted due from none to all. The bar
 * never goes back, stays at 99 or below until the last step ends, and ends at 100.
 */
final class ScanProgressReporterRandomScansTest extends TestCase
{
    public function testTheBarNeverGoesBackAndReaches100OnlyAtTheEnd(): void
    {
        for ($seed = 1; $seed <= 40; $seed++) {
            mt_srand($seed);
            $this->scan($seed);
        }
    }

    private function scan(int $seed): void
    {
        $shape = mt_rand(0, 2);
        $providers = ['themoviedb' => MetadataProviderPassKind::Changed, 'thetvdb' => MetadataProviderPassKind::Changed];
        $gates = match ($shape) {
            0 => new ScanGates(reconcileFiles: true, populateMediaInfo: true, populateServarr: true, populatePlex: true, metadataProviderPasses: $providers),
            1 => ScanGates::scanAndUpdate(),
            default => ScanGates::deepScanAndUpdate(),
        };
        $connections = ['sonarr', 'radarr', 'plex', 'jellyfin', 'themoviedb', 'thetvdb'];
        $clock = new SettableMonotonicClock();
        $listener = new RecordingScanProgressListener();
        $reporter = new ScanProgressReporter(ScanPlan::fromGates($gates, $connections), $listener, $clock, self::createStub(LoggerInterface::class), new ScanStepCatalog(new MediaInfoReadCosts(4)));
        $plan = $reporter->plan();
        $events = [];
        $emit = static function () use (&$events, $listener, $clock): void {
            if ($listener->events !== []) {
                $events[] = [$clock->now, $listener->last()[1], $listener->last()[0]->value];
            }
        };
        foreach ($plan->phases as $phase) {
            if ($phase === ScanPhase::reconcile()) {
                $reporter->beginPhase($phase, 0, 'walk');
                $slices = mt_rand(1, 12);
                $expected = mt_rand(0, 3) === 0 ? 0 : mt_rand(0, 200_000);
                $reporter->expectWalk($expected, (int) ($expected * mt_rand(0, 100) / 100));
                $done = 0;
                $walked = 0;
                for ($s = 0; $s < $slices; $s++) {
                    $audio = mt_rand(0, 3) === 0 ? mt_rand(0, 40_000) : 0;
                    $video = mt_rand(0, 4) === 0 ? 0 : mt_rand(0, 40_000);
                    $left = $slices - $s - 1;
                    $reporter->sizeWorkload(new ScanWorkload(newAudioFiles: $audio, newVideoFiles: $video, newMusicTitles: intdiv($audio, 13), newOtherTitles: intdiv($video, 8)), $left, mt_rand(0, $left));
                    $walked += $audio + $video;
                    $n = $audio + $video;
                    for ($k = 1; $k <= 20; $k++) {
                        $chunk = intdiv($n, 20);
                        for ($f = 0; $f < $chunk; $f += 50) {
                            $reporter->countFile($f < $audio * $chunk / max(1, $n));
                        }
                        $clock->advance($chunk * 0.03 + 0.5);
                        $reporter->advance($done + (int) round($k * $n / 20), max($walked, $expected));
                        $emit();
                    }
                    $done += $n;
                }
                $reporter->endPhase();
                $emit();
                continue;
            }
            if ($phase->metadataProviderType() !== null) {
                $titles = mt_rand(0, 50_000);
                $due = mt_rand(0, 1) ? mt_rand(0, $titles) : $titles;
                MetadataProviderStep::in($reporter, $phase)?->expectFetches($titles, $due, mt_rand(0, $due));
            }
            $reporter->beginPhase($phase, 0, 'x');
            $emit();
            $total = mt_rand(0, 5) === 0 ? 0 : mt_rand(1, 20_000);
            $steps = 20;
            $grow = mt_rand(0, 3) === 0;
            $back = mt_rand(0, 4) === 0;
            $perUnit = mt_rand(1, 200) / 1000;
            for ($k = 1; $k <= $steps; $k++) {
                $clock->advance(max(0.5, $total / $steps * $perUnit));
                $t = $grow ? $total * (1 + $k / $steps) : $total;
                $d = (int) ($k * $t / $steps);
                if ($back && $k === intdiv($steps, 2)) {
                    $d = intdiv($d, 3);
                }
                if ($total > 0) {
                    $reporter->advance($d, (int) $t);
                } else {
                    $reporter->note('n');
                }
                $emit();
            }
            $reporter->endPhase();
            $emit();
        }
        $last = -1;
        foreach ($events as $index => [, $percent, $phase]) {
            self::assertGreaterThanOrEqual($last, $percent, "seed $seed: backward at $phase");
            $isFinal = $index === count($events) - 1;
            if (!$isFinal) {
                self::assertLessThanOrEqual(99, $percent, "seed $seed: 100 before the end at $phase");
            }
            $last = $percent;
        }
        self::assertSame(100, $last, "seed $seed: did not end at 100");
    }
}
