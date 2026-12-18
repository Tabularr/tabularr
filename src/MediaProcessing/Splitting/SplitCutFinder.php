<?php

declare(strict_types=1);

namespace App\MediaProcessing\Splitting;

use App\Core\Logging\LoggerInterface;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;

/**
 * Finds where a multi-episode file is cut, one cut fewer than the episode count, without writing
 * anything, so Split Multi-Episode File and the lab's scorer run the same search.
 *
 * Each cut is expected at its share of the runtime, moved later by the expected opening, and
 * searched for in a window either side of that. The black screen whose middle is nearest the
 * expected cut is taken. Where the window holds none, the chapter mark nearest it is, and where
 * it holds neither, the cut falls at the exact share of the runtime, which nothing confirms.
 * blackdetect runs over each window alone, which is faster on a long file.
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

    public function __construct(
        private readonly BlackScreenDetector $blackScreenDetector,
        private readonly FfprobeClient $ffprobe,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * The cuts of the file, with what doubts each one and what the Adjust Cuts dialog draws.
     *
     * A chapter mark and a candidate far from its target are doubts, which the file's row names
     * while the parts follow Finished Output. A cut at the exact share of the runtime is
     * unconfirmed, and Allow Unconfirmed Cuts decides whether it is made.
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
            $baseTarget = ($durationSeconds * $k) / $episodeCount;
            $fractions[] = max(0.0, min($durationSeconds, $baseTarget));

            // The padding lets blackdetect find a candidate before the actual target, such as the
            // intro credits. Allow Unconfirmed Cuts does not move it, because the option decides
            // only a cut nothing confirms.
            $expectedCuts[] = max(0.0, min($durationSeconds, $baseTarget + $padding));
        }

        $selected = [];
        $doubts = [];
        $unconfirmed = [];

        // Read once, because the timeline the Adjust Cuts dialog opens on draws every chapter mark.
        $chapterStarts = $this->chapterStarts($filePath);
        $windows = [];
        $blacks = [];
        $unsure = [];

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

            // No black-screen candidate or chapter mark was found for this expected cut, so it
            // falls back to the exact share of the runtime, which nothing confirms. Whether the
            // cut is made there is Allow Unconfirmed Cuts' decision, which the caller reads.
            $fraction = $fractions[$index];
            $selected[] = $fraction;
            $unconfirmed[$index] = $fraction;
            $unsure[$index] = sprintf('nothing confirms the cut at %s', DurationFormatter::position($fraction));
            $this->logger->verbose(sprintf(
                'No black-screen candidate or chapter mark found near %.3f s, so the cut would be at the exact fraction, %.3f s.',
                $target,
                $fraction,
            ));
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
