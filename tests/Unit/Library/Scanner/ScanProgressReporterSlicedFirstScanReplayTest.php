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
use App\Library\ValueObjects\ScanWorkload;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\RecordingScanProgressListener;
use Tests\Support\Scanner\ScanPhases;

/**
 * Replays a large library's first scan after a purge through the real reporter, a walk the planner
 * split into 12 slices because the database held a few rows. The fixture holds each slice's
 * files and the files the walk compared and media info read in each minute, from the task row
 * read every 10 minutes. The steps after media info take the first scan's measured times. The
 * scan's own bar read 85% when the walk ended, at a third of its time, and 1 point an hour after.
 */
final class ScanProgressReporterSlicedFirstScanReplayTest extends TestCase
{
    private const string TIMELINE = __DIR__ . '/../../../Fixtures/ScanTimeline/production-sliced-first-scan.csv';

    private const array SERVARR_AND_SERVERS = ['radarr', 'sonarr', 'lidarr', 'plex', 'jellyfin', 'emby'];

    private const array PROVIDERS = ['themoviedb', 'thetvdb'];

    /** Music titles per audio file and other titles per other file, as the scan found them. */
    private const float MUSIC_TITLES_PER_FILE = 22_262 / 287_409;

    private const float OTHER_TITLES_PER_FILE = 46_603 / 363_600;

    private const int OTHER_TITLES = 46_603;

    /** The series among the titles that are not music, which a provider fetches at a series' cost. */
    private const float SERIES_SHARE = 10_873 / 46_605;

    private const int HELD_ALBUMS = 22_166;

    /** The minute the walk ended and the minute media info read its first file, from the scan's start. */
    private const float WALK_END_MINUTE = 314.8;

    private const float MEDIA_INFO_START_MINUTE = 316.0;

    /** The minute of media info in which each lane's first pass ended. */
    private const array FIRST_PASS_MINUTES = ['emby' => 19, 'sonarr' => 26, 'plex' => 26, 'jellyfin' => 26, 'lidarr' => 26, 'radarr' => 50];

    private SettableMonotonicClock $clock;

    private RecordingScanProgressListener $listener;

    private ScanProgressReporter $reporter;

    private float $startedAt;

    /** @var list<array{float, int}> elapsed seconds and the bar at that moment */
    private array $samples = [];

    /** The bar when the walk ended. */
    private int $atWalkEnd = 0;

    /**
     * The media servers counted the files of the unscanned libraries before the walk began, so
     * every slice is sized before the walk reaches it and the bar keeps to the elapsed time.
     */
    public function testTheMediaServersCountSizesTheWalkBeforeItEnds(): void
    {
        [$media, $audio] = self::mediaFiles();
        $total = $this->replay($media, $audio);

        self::assertGreaterThanOrEqual(30, $this->atWalkEnd);
        self::assertLessThanOrEqual(45, $this->atWalkEnd, 'The walk is about a third of the scan.');
        [$lead, $lag] = $this->worst($total);
        self::assertLessThanOrEqual(5.0, $lead, sprintf('The bar ran %.1f points ahead of the elapsed time.', $lead));
        self::assertLessThanOrEqual(5.0, $lag, sprintf('The bar ran %.1f points behind the elapsed time.', $lag));
        self::assertLessThanOrEqual(3_600.0, $this->longestHold(), 'No percent holds for an hour while the scan works.');
        self::assertSame(100, $this->listener->last()[1]);
    }

    /** A count a tenth short of what the walk finds still ends the walk near its share. */
    public function testACountThatFallsShortStillEndsTheWalkNearItsShare(): void
    {
        [$media, $audio] = self::mediaFiles();
        $this->replay((int) round($media * 0.9), (int) round($audio * 0.9));

        self::assertLessThanOrEqual(45, $this->atWalkEnd);
        self::assertLessThanOrEqual(3_600.0, $this->longestHold());
        self::assertSame(100, $this->listener->last()[1]);
    }

    /**
     * With no media server to count, the slices still to walk are sized by the walk's own rate,
     * and the walk never spends more than its share of the predicted time. The rate cannot
     * foresee the music slice, which holds 46% of the files, so the bar waits at the walk's
     * share from that slice's end until media info starts.
     */
    public function testWithNoCountTheWalkSpendsNoMoreThanItsShare(): void
    {
        $this->replay(null, 0);

        self::assertGreaterThanOrEqual(25, $this->atWalkEnd);
        self::assertLessThanOrEqual(45, $this->atWalkEnd, 'Production read 85% here.');
        self::assertLessThanOrEqual(4_500.0, $this->longestHold(), 'No percent holds much past an hour while the scan works.');
        self::assertSame(100, $this->listener->last()[1]);
    }

    /** Replays the whole scan and returns its length in seconds. */
    private function replay(?int $countedFiles, int $countedMusicFiles): float
    {
        $this->clock = new SettableMonotonicClock();
        $this->startedAt = $this->clock->now;
        $this->listener = new RecordingScanProgressListener();
        $this->samples = [];
        $this->reporter = new ScanProgressReporter(
            ScanPlan::fromGates(ScanGates::scan(), [...self::SERVARR_AND_SERVERS, ...self::PROVIDERS]),
            $this->listener,
            $this->clock,
            self::createStub(LoggerInterface::class),
            new ScanStepCatalog(new MediaInfoReadCosts(8)),
        );
        $reporter = $this->reporter;
        self::assertSame(13, $reporter->plan()->phaseCount(), 'Production\'s scan ran 13 steps.');
        $timeline = self::timeline();

        $reporter->beginPhase(ScanPhase::reconcile(), 0, 'building file list…');
        if ($countedFiles !== null) {
            $reporter->expectWalk($countedFiles, $countedMusicFiles);
        }
        $walked = array_sum(array_map(static fn(array $slice): int => array_sum($slice), $timeline['slice']));
        $this->replayWalk($timeline['slice'], $timeline['reconcile'], $countedFiles ?? 0);
        $this->moveTo($this->startedAt + self::WALK_END_MINUTE * 60);
        $reporter->advance($walked, $walked, 'removing files that vanished from disk');
        $this->atWalkEnd = $this->listener->last()[1];
        $reporter->endPhase();
        $this->step(ScanPhase::companions(), 60.0, (int) round($walked * self::OTHER_TITLES_PER_FILE));

        $this->moveTo($this->startedAt + self::MEDIA_INFO_START_MINUTE * 60);
        $this->replayGroup($timeline['mediainfo']);

        $this->step(ScanPhase::unlisted(), 39.0, $walked);
        $seconds = ['themoviedb' => 3_503.7, 'thetvdb' => 3_587.2];
        foreach (ScanPhase::metadataProviders() as $provider) {
            if ($reporter->plan()->includes($provider)) {
                $this->step($provider, $seconds[$provider->value], self::OTHER_TITLES);
            }
        }
        $this->step(ScanPhase::merge(), 78.3, self::OTHER_TITLES);

        return $this->clock->now - $this->startedAt;
    }

    /**
     * Compares the files minute by minute, sizing each slice as the walk reaches it, with the
     * slices after it as the pipeline counts them. The database holds no file in any of them.
     *
     * @param list<array{int, int, int}> $slices
     * @param array<int, array{int, int}> $minutes
     */
    private function replayWalk(array $slices, array $minutes, int $countedFiles): void
    {
        $reporter = $this->reporter;
        $sliceEnd = 0;
        $next = 0;
        $done = 0;
        $walked = 0;
        foreach ($minutes as $minute => [$audio, $other]) {
            foreach ([[$audio, true], [$other, false]] as [$files, $isAudio]) {
                for ($file = 0; $file < $files; $file++) {
                    if ($done === $sliceEnd && $next < count($slices)) {
                        [$sliceAudio, $sliceVideo, $sliceWithout] = $slices[$next];
                        $sliceEnd += $sliceAudio + $sliceVideo + $sliceWithout;
                        $walked = $sliceEnd;
                        $next++;
                        $left = count($slices) - $next;
                        $reporter->sizeWorkload(new ScanWorkload(
                            newAudioFiles: $sliceAudio,
                            newVideoFiles: $sliceVideo,
                            newOtherFiles: $sliceWithout,
                            newMusicTitles: (int) round($sliceAudio * self::MUSIC_TITLES_PER_FILE),
                            newOtherTitles: (int) round(($sliceVideo + $sliceWithout) * self::OTHER_TITLES_PER_FILE),
                            newSeriesTitles: (int) round(($sliceVideo + $sliceWithout) * self::OTHER_TITLES_PER_FILE * self::SERIES_SHARE),
                        ), $left, $left);
                    }
                    $reporter->countFile($isAudio);
                    $done++;
                }
            }
            $reporter->advance($done, max($walked, $done, $next < count($slices) ? $countedFiles : 0));
            $this->moveTo($this->startedAt + min(($minute + 1) * 60, self::WALK_END_MINUTE * 60));
        }
    }

    /** @param array<int, array{int, int}> $mediaInfo */
    private function replayGroup(array $mediaInfo): void
    {
        $reporter = $this->reporter;
        $lanes = array_map(ScanPhases::of(...), self::SERVARR_AND_SERVERS);
        $reporter->beginConcurrentGroup($reporter->plan()->enrichmentPhases(), ScanPhase::mediaInfo(), 'starting');
        foreach ($lanes as $lane) {
            $reporter->holdLaneAt($lane, self::OTHER_TITLES / (self::OTHER_TITLES + self::HELD_ALBUMS), self::HELD_ALBUMS);
        }
        MediaInfoStep::in($reporter)?->sizeServerLanes(self::OTHER_TITLES);
        $audio = array_sum(array_column($mediaInfo, 0));
        $other = array_sum(array_column($mediaInfo, 1));
        MediaInfoStep::in($reporter)?->size($audio, $other);

        $read = 0;
        $groupStart = $this->clock->now;
        foreach ($mediaInfo as $minute => [$audioFiles, $otherFiles]) {
            $read += $this->countFiles($audioFiles, $otherFiles);
            $reporter->advance($read, $audio + $other);
            foreach (array_keys(self::FIRST_PASS_MINUTES, $minute, true) as $type) {
                $reporter->advanceLane(ScanPhases::of($type), 1, 1);
                $reporter->endLane(ScanPhases::of($type));
            }
            $this->moveTo($groupStart + ($minute + 1) * 60);
        }
        $reporter->endLane(ScanPhase::mediaInfo());

        // Wave 2, one lane at a time, at the first scan's times.
        foreach (['radarr' => 2.9, 'sonarr' => 1.6] as $type => $seconds) {
            $reporter->setParentLane(ScanPhases::of($type), 'never matched titles');
            $this->clock->advance($seconds);
            $reporter->endLane(ScanPhases::of($type));
        }
        $lidarr = ScanPhases::of('lidarr');
        $reporter->setParentLane($lidarr, 'held albums and new titles', 2, walksHeldWork: true);
        $this->walk(1_973.4, static fn(float $share) => $reporter->advance((int) round($share * self::HELD_ALBUMS), self::HELD_ALBUMS));
        $reporter->setParentLane($lidarr, 'never matched titles');
        $reporter->endLane($lidarr);
        foreach (['plex' => 280.2, 'jellyfin' => 1_935.8, 'emby' => 2_499.7] as $type => $seconds) {
            $server = ScanPhases::of($type);
            $reporter->setParentLane($server, 'music', 1, walksHeldWork: true);
            $reporter->advance(0, 1, 'Music');
            $this->walk($seconds, static fn(float $share) => $reporter->note('Music', $share));
            $reporter->endLane($server);
        }
        $reporter->endConcurrentGroup();
    }

    /** A sequential step that counts `$units` evenly over `$seconds`. */
    private function step(ScanPhase $phase, float $seconds, int $units): void
    {
        $reporter = $this->reporter;
        $reporter->beginPhase($phase);
        $this->walk($seconds, static fn(float $share) => $reporter->advance((int) round($share * $units), $units));
        $reporter->endPhase();
        $this->samples[] = [$this->clock->now - $this->startedAt, $this->listener->last()[1]];
    }

    /** Moves the clock over `$seconds` a minute at a time, reporting each minute's share. */
    private function walk(float $seconds, \Closure $report): void
    {
        $start = $this->clock->now;
        for ($at = 60.0; $at < $seconds; $at += 60.0) {
            $this->moveTo($start + $at);
            $report($at / $seconds);
        }
        $this->moveTo($start + $seconds);
        $report(1.0);
    }

    private function countFiles(int $audio, int $other): int
    {
        for ($file = 0; $file < $audio; $file++) {
            $this->reporter->countFile(true);
        }
        for ($file = 0; $file < $other; $file++) {
            $this->reporter->countFile(false);
        }

        return $audio + $other;
    }

    private function moveTo(float $now): void
    {
        $this->clock->now = $now;
        $this->samples[] = [$now - $this->startedAt, $this->listener->last()[1]];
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
            $gap = $percent - 100 * $elapsed / $total;
            $lead = max($lead, $gap);
            $lag = max($lag, -$gap);
        }

        return [$lead, $lag];
    }

    /** The longest time in seconds the bar showed one percent. */
    private function longestHold(): float
    {
        $longest = 0.0;
        $since = 0.0;
        $shown = -1;
        foreach ($this->samples as [$elapsed, $percent]) {
            if ($percent !== $shown) {
                $shown = $percent;
                $since = $elapsed;
            }
            $longest = max($longest, $elapsed - $since);
        }

        return $longest;
    }

    /**
     * The media files the media servers count in the walk's slices, and of those the music
     * files: the slices' audio and video files.
     *
     * @return array{int, int}
     */
    private static function mediaFiles(): array
    {
        $slices = self::timeline()['slice'];

        return [array_sum(array_map(static fn(array $slice): int => $slice[0] + $slice[1], $slices)), array_sum(array_column($slices, 0))];
    }

    /** @return array{slice: list<array{int, int, int}>, reconcile: array<int, array{int, int}>, mediainfo: array<int, array{int, int}>} */
    private static function timeline(): array
    {
        $timeline = ['slice' => [], 'reconcile' => [], 'mediainfo' => []];
        $lines = file(self::TIMELINE, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        self::assertIsArray($lines);
        foreach ($lines as $line) {
            if (str_starts_with($line, '#')) {
                continue;
            }
            $fields = explode(',', $line);
            $step = $fields[0];
            if ($step === 'slice') {
                $timeline['slice'][] = [(int) $fields[2], (int) $fields[3], (int) $fields[4]];
            } elseif ($step === 'reconcile') {
                $timeline['reconcile'][(int) $fields[1]] = [(int) $fields[2], (int) $fields[3]];
            } else {
                self::assertSame('mediainfo', $step);
                $timeline['mediainfo'][(int) $fields[1]] = [(int) $fields[2], (int) $fields[3]];
            }
        }

        return $timeline;
    }
}
