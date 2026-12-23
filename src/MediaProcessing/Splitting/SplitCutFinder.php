<?php

declare(strict_types=1);

namespace App\MediaProcessing\Splitting;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\WorkStops;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;

/**
 * Finds where a multi-episode file is cut, one cut fewer than the episode count, without writing
 * anything, so Split Multi-Episode File and the lab's scorer run the same search.
 *
 * Each cut is expected at its share of the runtime, moved later by the expected opening, and
 * searched for in a window either side of that. The black screen whose middle is nearest the
 * expected cut is taken. Where the window holds none, the chapter mark nearest it is. Where it
 * holds neither, a second FFmpeg run over the window looks for a nearly black screen and then for
 * a scene change, each during a silence, and the one nearest the expected cut is taken and is
 * unsure. In a file with no sound a nearly black screen counts without a silence.
 * Where that finds nothing too, the cut is missing, and it stands at the exact share of the
 * runtime, where the caller cuts only when the run splits evenly. The second run is skipped when
 * the episodes' stored runtimes say the file holds fewer episodes than its name gives, because
 * there a weaker sign is most often a scene inside one episode. Each run reads one window alone,
 * which is faster on a long file.
 *
 * A search or a read that failed for a cause of its own goes on with what the others find, and the
 * plan's notes say so. One that a time limit or a Stop ended is no search that found nothing, so the
 * plan is a failure with that as its cause, and the caller cuts nothing.
 *
 * Every time of the plan counts from the start of the video, as the cut the split makes and the
 * times of the Adjust Cuts dialog do. FFmpeg's filters count from the start of the file, which is
 * earlier where the sound starts first, and a chapter mark is in the file's own timestamps, so the
 * video's start is taken off each as it is read.
 *
 * Picking the black interval whose middle is nearest each expected break is ported from
 * ffmpeg-black-split, https://github.com/slhck/ffmpeg-black-split, MIT licensed,
 * Copyright (c) 2022-2024 Werner Robitza. Its notice is in THIRD-PARTY-NOTICES.txt.
 */
final class SplitCutFinder
{
    /**
     * A black screen farther than this share of the search window from where the cut was
     * expected is still used, and the file's row says how far it is.
     */
    public const float UNSURE_CUT_WINDOW_SHARE = 0.5;

    /** How far on each side of a cut its keyframes are read, in seconds. */
    public const float KEYFRAME_REACH_SECONDS = 15.0;

    /**
     * How long before a keyframe a search is sought, in seconds, as an exact cut's re-encode is.
     * FFmpeg finds a place in an MPEG transport stream by the decoding times of its packets, which
     * come before the time a keyframe is shown at.
     */
    private const float SEEK_BEFORE_KEYFRAME = 1.0;

    public function __construct(
        private readonly BlackScreenDetector $blackScreenDetector,
        private readonly FaintCutDetector $faintCutDetector,
        private readonly FfprobeClient $ffprobe,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * The cuts of the file, with what doubts each one and what the Adjust Cuts dialog draws.
     *
     * A chapter mark, a nearly black screen, a scene change during a silence, a black screen far
     * before or after the cut that was expected, and the exact share of the runtime are doubts,
     * which the file's row names while the parts follow Finished Output. A cut at the exact share of the
     * runtime is missing too, and Split Evenly When No Break Is Found decides whether it is made.
     *
     * @return Result<SplitCutPlan> A failure only when a time limit or a Stop ended one of the searches or reads.
     */
    public function find(string $filePath, float $durationSeconds, int $episodeCount, SplitCutSearch $search, SplitOptions $options): Result
    {
        // The window either side of each expected cut, as a share of the runtime.
        $window = $durationSeconds * $search->windowRatio;

        // The intro moves the expected cut no farther than half the window, so a black screen at
        // the exact share of the runtime, as between two episodes with no intro, is always
        // searched and never taken for one far from the cut. Without the cap a file shorter than
        // five minutes had its whole window after the share and its black screen there was never
        // seen.
        $padding = min($search->introPaddingSeconds, $window * self::UNSURE_CUT_WINDOW_SHARE);

        $expectedCuts = [];
        $fractions = [];
        for ($k = 1; $k < $episodeCount; $k++) {
            $baseTarget = $search->expectedAt($k, $episodeCount, $durationSeconds);
            $fractions[] = max(0.0, min($durationSeconds, $baseTarget));

            // The padding lets blackdetect find a candidate after the actual target, such as a
            // black screen that follows the next episode's opening credits.
            $expectedCuts[] = max(0.0, min($durationSeconds, $baseTarget + $padding));
        }

        $selected = [];
        $doubts = [];
        $missing = [];
        $unsure = [];

        $starts = $this->starts($filePath);
        if ($starts->isFailure()) {
            return $starts;
        }
        ['start' => $videoStart, 'fileStart' => $fileStart] = $starts->getValue();
        $late = round($videoStart - $fileStart, 6);

        // Read once, because the timeline the Adjust Cuts dialog opens on draws every chapter mark.
        $chapters = $this->chapterStarts($filePath, $videoStart);
        if ($chapters->isFailure()) {
            return $chapters;
        }
        $chapterStarts = $chapters->getValue();
        $windows = [];
        $blacks = [];
        $faint = [];
        $scenes = [];
        $runtimesBeyond = $search->runtimesBeyond($durationSeconds, $episodeCount);
        $blackFailed = false;
        $faintFailure = null;
        $blacksOverSound = [];

        foreach ($expectedCuts as $index => $target) {
            $rangeStart = max(0.0, $target - $window);
            $rangeEnd = min($durationSeconds, $target + $window);
            $windows[] = [$rangeStart, $rangeEnd];

            // Run blackdetect over this small range alone, which is fast, and it returns times from
            // the start of the file. The range starts no earlier than the video, because in an MPEG
            // transport stream FFmpeg counts from the start of the video when it is sought to less
            // than that. A failed sub-run falls back to no candidates.
            $sought = $this->readFrom($filePath, $rangeStart, $late);
            if ($sought->isFailure()) {
                return $sought;
            }
            $readFrom = $sought->getValue();
            $detected = $this->blackScreenDetector
                ->detectBlackScreens($filePath, $options, $rangeStart + $late, $rangeEnd + $late, $search->downscaleFactor, $readFrom)
                ->log($this->resultHandler, __METHOD__);
            if (self::stopped($detected)) {
                return self::unfinished($detected);
            }
            $blackFailed = $blackFailed || $detected->isFailure();
            $candidates = array_map(
                static fn(array $black): array => [round($black['start'] - $late, 6), round($black['end'] - $late, 6)],
                $detected->isFailure() ? [] : $detected->getValue(),
            );
            array_push($blacks, ...$candidates);

            // Find the candidate closest to the target.
            $best = null;
            $bestDist = INF;
            foreach (self::middles($candidates) as $middle) {
                $dist = abs($middle - $target);
                if ($dist < $bestDist) {
                    $bestDist = $dist;
                    $best = $middle;
                }
            }

            if ($best !== null) {
                $selected[$index] = $best;
                if ($bestDist > $window * self::UNSURE_CUT_WINDOW_SHARE) {
                    $doubts[$index] = 'a black screen ' . self::fromExpected($best, $target);
                    $unsure[$index] = sprintf('the cut at %s lies %s', DurationFormatter::cut($best), self::fromExpected($best, $target));
                }
                continue;
            }

            // No black screen, so a chapter mark in the same window is the next best sign of
            // where an episode starts. A chapter list can also mark scenes every few minutes,
            // so the file's row says the cut was taken from one.
            $chapter = self::nearestInside($chapterStarts, $target, $rangeStart, $rangeEnd);
            if ($chapter !== null) {
                $selected[$index] = $chapter;
                $this->logger->verbose(sprintf(
                    'No black-screen candidate found near %.3f s, so the cut is at the chapter mark at %.3f s.',
                    $target,
                    $chapter,
                ));
                $doubts[$index] = 'a chapter mark';
                $distance = abs($chapter - $target);
                if ($distance > $window * self::UNSURE_CUT_WINDOW_SHARE) {
                    $doubts[$index] .= ' ' . self::fromExpected($chapter, $target);
                    $unsure[$index] = sprintf('the cut at %s lies %s', DurationFormatter::cut($chapter), self::fromExpected($chapter, $target));
                }
                continue;
            }

            // Neither was found, so the window is read again for a nearly black screen and a
            // scene change, each during a silence, unless the runtimes say the file holds fewer
            // episodes or an earlier window's read failed, as it does for each window of a file
            // when FFmpeg lacks a filter. A cut at one of them is made and is unsure, because
            // either can also lie inside an episode.
            if ($runtimesBeyond === null && $faintFailure === null) {
                $read = $this->faintCutDetector
                    ->detect($filePath, $rangeStart + $late, $rangeEnd + $late, $search->downscaleFactor, $options->debug, $readFrom)
                    ->log($this->resultHandler, __METHOD__);
                if (self::stopped($read)) {
                    return self::unfinished($read);
                }
                if ($read->isFailure()) {
                    $faintFailure = $read;
                } else {
                    $found = $read->getValue()->earlierBy($late);
                    array_push($faint, ...$found->blacks);
                    array_push($scenes, ...$found->sceneChanges);
                    $faintBlack = self::nearestInside(self::middles($found->silentBlacks), $target, $rangeStart, $rangeEnd);
                    $weaker = $faintBlack ?? self::nearestInside($found->sceneChanges, $target, $rangeStart, $rangeEnd);
                    // A nearly black screen heard over sound is no break, but the row of a file
                    // left whole names the nearest one, because a person sees it on the timeline.
                    $overSound = self::nearestInside(self::middles($found->blacks), $target, $rangeStart, $rangeEnd);
                    if ($weaker === null && $overSound !== null) {
                        $blacksOverSound[$index] = $overSound;
                    }
                    if ($weaker !== null) {
                        $at = DurationFormatter::position($weaker);
                        $selected[$index] = $weaker;
                        $doubts[$index] = $faintBlack !== null ? 'a nearly black screen' : 'a scene change during a silence';
                        $unsure[$index] = sprintf($faintBlack !== null ? 'the cut at %s can be in a dark scene' : 'the cut at %s can be inside an episode', $at);
                        continue;
                    }
                }
            }

            // Nothing was found, so the cut stands at the exact share of the runtime. Whether it
            // is made there is the decision of Split Evenly When No Break Is Found, which the
            // caller reads.
            $selected[$index] = $fractions[$index];
            $missing[$index] = $fractions[$index];
            $doubts[$index] = ($episodeCount === 2 ? 'half' : 'an even share') . ' of the file\'s length';
            $unsure[$index] = sprintf('the cut at %s is at %s', DurationFormatter::cut($fractions[$index]), $doubts[$index]);
            $this->logger->verbose(sprintf(
                'No break found near %.3f s, so the cut would be at the exact share of the runtime, %.3f s.',
                $target,
                $fractions[$index],
            ));
        }

        // Two windows that overlap can find the first cut after the second, so what is said of a
        // cut moves with it to its place in the order.
        asort($selected);
        $order = array_flip(array_keys($selected));

        return Result::successWithObject(new SplitCutPlan(
            array_values(array_map(
                static fn(float $v): float => max(0.0, min($durationSeconds, $v)),
                $selected,
            )),
            self::inOrder($doubts, $order),
            self::inOrder($missing, $order),
            self::inOrder($unsure, $order),
            $expectedCuts,
            $windows,
            $blacks,
            $chapterStarts,
            $faint,
            $scenes,
            self::notes($search, $durationSeconds, $episodeCount, $missing !== [], $blackFailed, $faintFailure),
            blacksOverSound: self::inOrder($blacksOverSound, $order),
        ), 'Looked for the cuts of a file.', LogLevel::Debug);
    }

    /**
     * Whether a time limit or a Stop ended this search or read, so nobody finished looking.
     *
     * @param Result<mixed> $read
     */
    private static function stopped(Result $read): bool
    {
        return $read->isFailure() && WorkStops::in($read) !== null;
    }

    /**
     * @param Result<mixed> $read
     * @return Result<never>
     */
    private static function unfinished(Result $read): Result
    {
        return Result::commandFailure('A search or a read the cuts need was ended before it was done')->withCause($read);
    }

    /**
     * Where a search of the window that starts at `$windowStart`, counted from the start of the video,
     * is sought to, counted from the start of the file: a second before the keyframe its first picture
     * is decoded from, or 0 to read the file from its start.
     *
     * A seek to the window itself lands on the keyframe after it in an MPEG transport stream, which has
     * no index of its keyframes, and can land there in a fragmented MP4, so a break between the two was
     * not seen, as a lab guest measured (the private
     * verify/exact-cuts-in-ts-files-and-cuts-counted-from-the-video-2026-12-22). Every file is sought
     * this way, because its container's name does not tell where a seek lands. The keyframe is looked
     * for further back each time none is found, because keyframes can stand minutes apart. A file whose
     * keyframes cannot be read, which the log says, is sought to the window.
     *
     * @return Result<float>
     */
    private function readFrom(string $filePath, float $windowStart, float $late): Result
    {
        $to = $windowStart;
        for ($reach = self::KEYFRAME_REACH_SECONDS; $to > 0.0; $reach *= 4) {
            $from = max(0.0, $windowStart - $reach);
            $read = $this->ffprobe->keyframeTimes($filePath, $from, $to)->log($this->resultHandler, __METHOD__);
            if (self::stopped($read)) {
                return self::unfinished($read);
            }
            if ($read->isFailure()) {
                return Result::successWithFloat($windowStart + $late, '', LogLevel::Debug);
            }
            $before = array_last($read->getValue()['times']);
            if ($before !== null) {
                return Result::successWithFloat(max(0.0, round($before + $late - self::SEEK_BEFORE_KEYFRAME, 6)), '', LogLevel::Debug);
            }
            $to = $from;
        }

        return Result::successWithFloat(0.0, '', LogLevel::Debug);
    }

    /**
     * The middle of each stretch.
     *
     * @param list<array{float, float}> $stretches
     * @return list<float>
     */
    private static function middles(array $stretches): array
    {
        return array_map(static fn(array $stretch): float => ($stretch[0] + $stretch[1]) / 2.0, $stretches);
    }

    /**
     * What the row says of the search as a whole: that a search failed, that the file may hold
     * fewer episodes than its name gives, and, when a cut is missing, why the weaker signs were
     * not looked for.
     *
     * @param Result<FaintCuts>|null $faintFailure
     * @return list<string>
     */
    private static function notes(SplitCutSearch $search, float $durationSeconds, int $episodeCount, bool $cutMissing, bool $blackFailed, ?Result $faintFailure): array
    {
        $notes = [];
        if ($blackFailed) {
            $notes[] = 'The search for black screens failed, so a black screen between the episodes may have been missed. The log of this run says why.';
        }
        if ($faintFailure !== null) {
            $notes[] = $faintFailure->getFailureReason() === FaintSearchFailure::NoSceneFilter
                ? 'Tabularr looked only for black screens and chapter marks, because the FFmpeg it runs cannot find scene changes. FFmpeg 4.3 and later can, and ' . NameMark::of(SettingsPath::Tools->value) . ' sets which FFmpeg Tabularr runs.'
                : 'Tabularr looked only for black screens and chapter marks, because the search for nearly black screens and scene changes failed. The log of this run says why.';
        }
        $runtimesBeyond = $search->runtimesBeyond($durationSeconds, $episodeCount);
        $held = $search->episodesHeld($durationSeconds, $episodeCount);
        if ($runtimesBeyond !== null && $held !== null) {
            $notes[] = sprintf(
                'The file may hold only %s, because it runs %s, while the %s in its name run %s together.',
                CountFormatter::withNoun($held, 'episode', 'episodes'),
                DurationFormatter::position($durationSeconds),
                CountFormatter::withNoun($episodeCount, 'episode', 'episodes'),
                DurationFormatter::position($runtimesBeyond),
            );
            if ($cutMissing) {
                $notes[] = 'For that reason, Tabularr looked only for black screens and chapter marks.';
            }
        } elseif ($runtimesBeyond !== null && $cutMissing) {
            $notes[] = sprintf(
                'Tabularr looked only for black screens and chapter marks, because the file may hold fewer episodes than its name gives: it runs %s, while the %s in its name run %s together.',
                DurationFormatter::position($durationSeconds),
                CountFormatter::withNoun($episodeCount, 'episode', 'episodes'),
                DurationFormatter::position($runtimesBeyond),
            );
        }

        return $notes;
    }

    /**
     * How far a black screen or a chapter mark is from the cut that was expected, and that time,
     * such as "0:39 before the expected 5:29", which is why its cut needs a look. The time is named
     * because it is the even share moved by the intro, which the row gives nowhere else.
     */
    private static function fromExpected(float $cut, float $target): string
    {
        return sprintf(
            '%s %s the expected %s',
            DurationFormatter::position(abs($cut - $target)),
            $cut < $target ? 'before' : 'after',
            DurationFormatter::position($target),
        );
    }

    /**
     * The values keyed by the position each cut has once the cuts are in order.
     *
     * @template T
     * @param array<int, T> $values Keyed by the cut's position as it was looked for.
     * @param array<int, int> $order Each cut's position in order, keyed the same way.
     * @return array<int, T>
     */
    private static function inOrder(array $values, array $order): array
    {
        $ordered = [];
        foreach ($values as $index => $value) {
            $ordered[$order[$index] ?? $index] = $value;
        }
        ksort($ordered);

        return $ordered;
    }

    /**
     * The plan with what each cut is sent to FFmpeg: the time of the keyframe nearest the cut,
     * before or after it, so the part after it starts there.
     *
     * The split copies the streams, so a part starts on the first keyframe at or after the time it
     * is sent. Sending the cut itself starts the part on the next keyframe, which can lie seconds
     * into the next episode, and the keyframe nearest the cut keeps each part closest to its own
     * episode. Each time is sent a thousandth of a second before its keyframe, so a keyframe time
     * rounded up by a fraction of a millisecond is never passed over. A cut whose keyframes cannot
     * be read is sent as the whole second before it, and the plan's notes say so, and so is a cut
     * with no keyframe within {@see KEYFRAME_REACH_SECONDS}, whose part starts on the first
     * keyframe after it whichever time is sent.
     *
     * @return Result<SplitCutPlan> A failure only when a time limit or a Stop ended a read of the keyframes.
     */
    public function keyframeCuts(string $filePath, SplitCutPlan $plan): Result
    {
        $sent = [];
        $far = [];
        $unread = false;
        foreach ($plan->cuts as $position => $cut) {
            $read = $this->ffprobe
                ->keyframeTimes($filePath, $cut - self::KEYFRAME_REACH_SECONDS, $cut + self::KEYFRAME_REACH_SECONDS)
                ->log($this->resultHandler, __METHOD__);
            if (self::stopped($read)) {
                return self::unfinished($read);
            }
            if ($read->isFailure()) {
                $unread = true;
                $sent[] = floor($cut);
                continue;
            }
            $nearest = null;
            foreach ($read->getValue()['times'] as $keyframe) {
                if ($nearest === null || abs($keyframe - $cut) < abs($nearest - $cut)) {
                    $nearest = $keyframe;
                }
            }
            if ($nearest === null) {
                // No keyframe within reach, so the part starts on the first one after the cut
                // whichever time is sent, and its row says so.
                $sent[] = floor($cut);
                $far[] = $position;
                continue;
            }
            $sent[] = max(0.0, round($nearest - 0.001, 3));
        }
        $notes = $plan->notes;
        if ($unread) {
            $notes[] = 'The keyframes near a cut could not be read, so its part starts on the first keyframe after the whole second before the cut.';
        }

        return Result::successWithObject(new SplitCutPlan(
            $plan->cuts,
            $plan->doubts,
            $plan->missing,
            $plan->unsure,
            $plan->expected,
            $plan->windows,
            $plan->blacks,
            $plan->chapters,
            $plan->faint,
            $plan->scenes,
            $notes,
            $sent,
            $far,
            $plan->blacksOverSound,
        ), 'Read the keyframes at the cuts of a file.', LogLevel::Debug);
    }

    /**
     * Where the video and the whole file start, in the file's own timestamps. A file whose starts cannot
     * be read, which the log says, is treated as one that starts at zero with its video.
     *
     * @return Result<array{start: float, fileStart: float}>
     */
    private function starts(string $filePath): Result
    {
        $read = $this->ffprobe->videoTiming($filePath)->log($this->resultHandler, __METHOD__);

        if (self::stopped($read)) {
            return self::unfinished($read);
        }

        return Result::successWithArray($read->isFailure() ? ['start' => 0.0, 'fileStart' => 0.0] : ['start' => $read->getValue()['start'], 'fileStart' => $read->getValue()['fileStart']], '', LogLevel::Debug);
    }

    /**
     * The chapter starts of the file after the start of its video, `$videoStart` in the file's own
     * timestamps, counted from there. A file whose chapters cannot be read is treated as one with none.
     *
     * @return Result<list<float>>
     */
    private function chapterStarts(string $filePath, float $videoStart): Result
    {
        $read = $this->ffprobe->chapterStarts($filePath)->log($this->resultHandler, __METHOD__);
        if (self::stopped($read)) {
            return self::unfinished($read);
        }
        if ($read->isFailure()) {
            return Result::successWithArray([], '', LogLevel::Debug);
        }

        return Result::successWithArray(array_values(array_filter(
            array_map(static fn(float $start): float => round($start - $videoStart, 6), $read->getValue()),
            static fn(float $start): bool => $start > 0.0,
        )), '', LogLevel::Debug);
    }

    /**
     * The mark nearest the target strictly inside the window, or null when none is.
     *
     * @param list<float> $marks
     */
    private static function nearestInside(array $marks, float $target, float $from, float $to): ?float
    {
        $nearest = null;
        foreach ($marks as $mark) {
            if ($mark > $from && $mark < $to && ($nearest === null || abs($mark - $target) < abs($nearest - $target))) {
                $nearest = $mark;
            }
        }

        return $nearest;
    }
}
