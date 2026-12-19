<?php

declare(strict_types=1);

namespace App\MediaProcessing\Splitting;

use App\Core\Logging\LoggerInterface;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;

/**
 * Finds where a multi-episode file is cut, one cut fewer than the episode count, without writing
 * anything, so Split Multi-Episode File and the lab's scorer run the same search.
 *
 * Each cut is expected at its share of the runtime, moved later by the expected opening, and
 * searched for in a window either side of that. The black screen whose middle is nearest the
 * expected cut is taken. Where the window holds none, the chapter mark nearest it is. Where it
 * holds neither, a second FFmpeg run over the window looks for a nearly black screen and then for
 * a scene change during a silence, and the one nearest the expected cut is taken and is unsure.
 * Where that finds nothing too, the cut falls at the exact share of the runtime, which nothing
 * confirms. The second run is skipped when the episodes' stored runtimes say the file holds fewer
 * episodes than its name gives, because there a weak sign is most often a scene inside one
 * episode. Each run reads one window alone, which is faster on a long file.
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
     * A chapter mark, a nearly black screen, a scene change during a silence, and a candidate far
     * from its target are doubts, which the file's row names while the parts follow Finished
     * Output. A cut at the exact share of the runtime is unconfirmed, and Allow Unconfirmed Cuts
     * decides whether it is made.
     */
    public function find(string $filePath, float $durationSeconds, int $episodeCount, SplitCutSearch $search, SplitOptions $options): SplitCutPlan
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

            // The padding lets blackdetect find a candidate before the actual target, such as the
            // intro credits. Allow Unconfirmed Cuts does not move it, because the option decides
            // only a cut nothing confirms.
            $expectedCuts[] = max(0.0, min($durationSeconds, $baseTarget + $padding));
        }

        $selected = [];
        $doubts = [];
        $unconfirmed = [];
        $weakSigns = [];

        // Read once, because the timeline the Adjust Cuts dialog opens on draws every chapter mark.
        $chapterStarts = $this->chapterStarts($filePath);
        $windows = [];
        $blacks = [];
        $unsure = [];
        $faint = [];
        $scenes = [];
        $notes = [];
        $runtimesBeyond = $search->runtimesBeyond($durationSeconds, $episodeCount);
        $faintFailed = false;

        foreach ($expectedCuts as $index => $target) {
            $rangeStart = max(0.0, $target - $window);
            $rangeEnd = min($durationSeconds, $target + $window);
            $windows[] = [$rangeStart, $rangeEnd];

            // Run blackdetect over this small range alone, which is fast, and it returns
            // absolute timestamps. A failed sub-run falls back to no candidates.
            $detected = $this->blackScreenDetector
                ->detectBlackScreens($filePath, $options, $rangeStart, $rangeEnd, $search->downscaleFactor)
                ->log($this->resultHandler, __METHOD__);
            $candidates = $detected->isFailure() ? [] : $detected->getValue();
            foreach ($candidates as $c) {
                $blacks[] = [(float) ($c['start'] ?? 0.0), (float) ($c['end'] ?? 0.0)];
            }

            // Find the candidate closest to the target.
            $best = null;
            $bestDist = INF;
            foreach ($candidates as $c) {
                $middle = (float) ($c['middle'] ?? 0.0);
                $dist = abs($middle - $target);
                if ($dist < $bestDist) {
                    $bestDist = $dist;
                    $best = $middle;
                }
            }

            if ($best !== null) {
                $selected[] = (float) $best;
                if ($bestDist > $window * self::UNSURE_CUT_WINDOW_SHARE) {
                    $doubts[$index] = sprintf(
                        'The black screen for the cut at %s is %s from where the cut was expected, at %s.',
                        DurationFormatter::position((float) $best),
                        DurationFormatter::position($bestDist),
                        DurationFormatter::position($target),
                    );
                    $unsure[$index] = sprintf('the cut at %s lies %s from where it was expected', DurationFormatter::position((float) $best), DurationFormatter::position($bestDist));
                }
                continue;
            }

            // No black screen, so a chapter mark in the same window is the next best sign of
            // where an episode starts. A chapter list can also mark scenes every few minutes,
            // so the file's row says the cut was taken from one.
            $chapter = self::nearestInside($chapterStarts, $target, $rangeStart, $rangeEnd);
            if ($chapter !== null) {
                $selected[] = $chapter;
                $this->logger->verbose(sprintf(
                    'No black-screen candidate found near %.3f s, so the cut is at the chapter mark at %.3f s.',
                    $target,
                    $chapter,
                ));
                $doubts[$index] = sprintf(
                    'No black screen near %s, so the cut is at the chapter mark at %s.',
                    DurationFormatter::position($fractions[$index]),
                    DurationFormatter::position($chapter),
                );
                if (abs($chapter - $target) > $window * self::UNSURE_CUT_WINDOW_SHARE) {
                    $unsure[$index] = sprintf('the cut at %s lies %s from where it was expected', DurationFormatter::position($chapter), DurationFormatter::position(abs($chapter - $target)));
                }
                continue;
            }

            // Neither was found, so the cut is unconfirmed. With Search for Weaker Signs on, the
            // window is read again for a nearly black screen and a scene change during a silence,
            // which places the cut, unless the runtimes say the file holds fewer episodes or an
            // earlier window's read failed, as it does for each window of a file when FFmpeg lacks
            // a filter. A weaker sign places the cut but does not confirm it, because as a cut of
            // its own it split files that hold one episode and scenes inside one episode, so Allow
            // Unconfirmed Cuts still decides whether it is made.
            $fraction = $fractions[$index];
            if ($search->weakSigns && $runtimesBeyond === null && !$faintFailed) {
                $read = $this->faintCutDetector
                    ->detect($filePath, $rangeStart, $rangeEnd, $search->downscaleFactor, $options->debug)
                    ->log($this->resultHandler, __METHOD__);
                if ($read->isFailure()) {
                    $faintFailed = true;
                } else {
                    $found = $read->getValue();
                    array_push($faint, ...$found->blacks);
                    array_push($scenes, ...$found->sceneChanges);
                    $faintBlack = self::nearestInside(array_map(static fn(array $black): float => ($black[0] + $black[1]) / 2.0, $found->blacks), $target, $rangeStart, $rangeEnd);
                    $scene = $faintBlack === null ? self::nearestInside($found->sceneChanges, $target, $rangeStart, $rangeEnd) : null;
                    $weak = $faintBlack ?? $scene;
                    if ($weak !== null) {
                        $kind = $faintBlack !== null ? 'nearly black screen' : 'scene change during a silence';
                        $selected[] = $weak;
                        $unconfirmed[$index] = $fraction;
                        $weakSigns[$index] = sprintf('the %s at %s', $kind, DurationFormatter::position($weak));
                        $unsure[$index] = sprintf('nothing confirms the cut at %s, at a %s', DurationFormatter::position($weak), $kind);
                        continue;
                    }
                }
            }

            // No black-screen candidate or chapter mark was found for this expected cut, so it
            // falls back to the exact share of the runtime, which nothing confirms. Whether the
            // cut is made there is Allow Unconfirmed Cuts' decision, which the caller reads.
            $selected[] = $fraction;
            $unconfirmed[$index] = $fraction;
            $unsure[$index] = sprintf('nothing confirms the cut at %s', DurationFormatter::position($fraction));
            $this->logger->verbose(sprintf(
                'No black-screen candidate or chapter mark found near %.3f s, so the cut would be at the exact fraction, %.3f s.',
                $target,
                $fraction,
            ));
        }

        if ($faintFailed) {
            $notes[] = 'The search for nearly black screens and scene changes during a silence failed, so the cuts were looked for without it.';
        }
        $held = $search->episodesHeld($durationSeconds, $episodeCount);
        if ($held !== null) {
            $notes[] = sprintf(
                'The file may hold %s, not the %s its name gives, because it runs %s, about as long as %s of the series usually %s, while the runtimes stored for the %s in its name add up to %s.',
                CountFormatter::withNoun($held, 'episode', 'episodes'),
                CountFormatter::format($episodeCount),
                DurationFormatter::position($durationSeconds),
                CountFormatter::withNoun($held, 'episode', 'episodes'),
                $held === 1 ? 'runs' : 'run',
                CountFormatter::withNoun($episodeCount, 'episode', 'episodes'),
                DurationFormatter::position((float) $search->runtimesBeyond($durationSeconds, $episodeCount)),
            );
        }

        sort($selected);

        return new SplitCutPlan(
            array_values(array_map(
                static fn(float $v): float => max(0.0, min($durationSeconds, $v)),
                $selected,
            )),
            $doubts,
            $unconfirmed,
            $unsure,
            $expectedCuts,
            $windows,
            $blacks,
            $chapterStarts,
            $faint,
            $scenes,
            $notes,
            weakSigns: $weakSigns,
        );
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
     */
    public function keyframeCuts(string $filePath, SplitCutPlan $plan): SplitCutPlan
    {
        $sent = [];
        $far = [];
        $unread = false;
        foreach ($plan->cuts as $position => $cut) {
            $read = $this->ffprobe
                ->keyframeTimes($filePath, $cut - self::KEYFRAME_REACH_SECONDS, $cut + self::KEYFRAME_REACH_SECONDS)
                ->log($this->resultHandler, __METHOD__);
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

        return new SplitCutPlan(
            $plan->cuts,
            $plan->doubts,
            $plan->unconfirmed,
            $plan->unsure,
            $plan->expected,
            $plan->windows,
            $plan->blacks,
            $plan->chapters,
            $plan->faint,
            $plan->scenes,
            $notes,
            $sent,
            $plan->weakSigns,
            $far,
        );
    }

    /**
     * The chapter starts of the file, without the one at its start. A file whose chapters
     * cannot be read is treated as one with none.
     *
     * @return list<float>
     */
    private function chapterStarts(string $filePath): array
    {
        $read = $this->ffprobe->chapterStarts($filePath)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return [];
        }

        return array_values(array_filter($read->getValue(), static fn(float $start): bool => $start > 0.0));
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
