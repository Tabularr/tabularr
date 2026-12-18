<?php

declare(strict_types=1);

namespace App\MediaProcessing\Splitting;

use App\Core\Utils\DurationFormatter;

/**
 * The cut points chosen for a split, a sentence for each cut the choice is unsure of, the cuts
 * that nothing confirms, and every candidate the detection found.
 *
 * A cut is noted when no black screen was found near it, so it sits at a chapter mark, a nearly
 * black screen, or a scene change during a silence, or when the nearest black screen is far from
 * where the cut was expected. The parts of such a split
 * follow Finished Output like any other, and the sentences say on the file's row why each cut
 * is where it is. A cut whose black screen or chapter mark lies more than half the search window
 * from where it was expected is unsure, which Finished Output's Wait When Unsure keeps in Staged
 * Files. A cut that neither a black screen nor a chapter mark confirms is unconfirmed, because
 * Allow Unconfirmed Cuts decides it: off, the file is not split, and on, the cut is made, and it
 * is unsure too. It sits at an even share of the runtime, or with Search for Weaker Signs on at a
 * nearly black screen or a scene change during a silence in its window when there is one.
 *
 * The candidates are each black stretch, nearly black stretch, and scene change during a silence
 * found in a cut's search window and each chapter mark of the file, which the Adjust Cuts dialog
 * draws so a person moves a cut to one of them. A note about the whole search, such as one that
 * says a search failed, follows the sentences about the cuts on the file's row.
 */
final readonly class SplitCutPlan
{
    /** The least time between two cuts, in seconds, below which the parts are not episodes. */
    public const float MINIMUM_CUT_GAP = 60.0;

    /**
     * @param list<float>        $cuts   Seconds into the original, ascending.
     * @param array<int, string> $doubts One sentence per noted cut, keyed by the cut's
     *                                   position, where 0 is the cut before episode 2.
     * @param array<int, float> $unconfirmed The even share of the runtime, in seconds, of each
     *                                   cut nothing confirms, which is where it was expected,
     *                                   keyed the same way.
     * @param array<int, string> $unsure Why each unsure cut is unsure, as the end of a sentence
     *                                   such as "the cut at 22:31 lies 2:10 from where it was
     *                                   expected", keyed the same way.
     * @param list<float> $expected Where each cut was expected, in seconds, in cut order.
     * @param list<array{float, float}> $windows Each cut's search window, from and to, in seconds.
     * @param list<array{float, float}> $blacks Each black stretch found in a window, start and end.
     * @param list<float> $chapters Each chapter mark of the file after its start, in seconds.
     * @param list<array{float, float}> $faint Each nearly black stretch found in a window, start and end.
     * @param list<float> $scenes Each scene change during a silence found in a window, in seconds.
     * @param list<string> $notes Whole sentences about the search as a whole.
     * @param list<float>|null $sent What each cut is sent to FFmpeg, in seconds to the thousandth,
     *                               which starts the part after it on the keyframe nearest the
     *                               cut, or null when the keyframes could not be read.
     * @param array<int, string> $weakSigns Where each unconfirmed cut placed at a weaker sign
     *                                   is, such as "the nearly black screen at 12:15", keyed
     *                                   the same way. Every other unconfirmed cut is at its even
     *                                   share.
     * @param list<int> $farCuts The position of each cut with no keyframe within
     *                           {@see SplitCutFinder::KEYFRAME_REACH_SECONDS} of it, whose part
     *                           starts on the first keyframe after it, however far.
     */
    public function __construct(
        public array $cuts,
        public array $doubts = [],
        public array $unconfirmed = [],
        public array $unsure = [],
        public array $expected = [],
        public array $windows = [],
        public array $blacks = [],
        public array $chapters = [],
        public array $faint = [],
        public array $scenes = [],
        public array $notes = [],
        public ?array $sent = null,
        public array $weakSigns = [],
        public array $farCuts = [],
    ) {}

    /**
     * A sentence for each part whose cut has no keyframe within reach, which starts on the first
     * keyframe after the cut however far that is, such as "Part 2 starts 24 seconds after its cut, on
     * the first keyframe after it, because no keyframe lies within 15 seconds of the cut." The part
     * after the first cut is part 2. Where each part starts in the original, in seconds, comes from
     * the split, and before a split, or for a part whose start is not after its cut, the sentence
     * says where the part starts without how far.
     *
     * @param list<float>|null $partStarts Where each part starts in the original, the first part included.
     * @return list<string>
     */
    public function farCutNotes(?array $partStarts): array
    {
        $reach = (int) SplitCutFinder::KEYFRAME_REACH_SECONDS;
        $notes = [];
        foreach ($this->farCuts as $position) {
            $part = $position + 2;
            $after = isset($partStarts[$position + 1], $this->cuts[$position]) ? $partStarts[$position + 1] - $this->cuts[$position] : 0.0;
            $notes[] = $after >= 1.0
                ? sprintf('Part %d starts %s after its cut, on the first keyframe after it, because no keyframe lies within %d seconds of the cut.', $part, self::howFar($after), $reach)
                : sprintf('Part %d starts on the first keyframe after its cut, because no keyframe lies within %d seconds of the cut.', $part, $reach);
        }

        return $notes;
    }

    /** How far a part starts after its cut, in whole seconds and in words, as "24 seconds" or "1 minute 35 seconds". */
    private static function howFar(float $seconds): string
    {
        return DurationFormatter::words((int) floor($seconds));
    }

    /**
     * The first two neighboring cuts less than {@see MINIMUM_CUT_GAP} apart, or null when each
     * cut follows the one before it by at least that much. Two equal cuts give one part too
     * few, so a part would hold two episodes under one name.
     *
     * @return array{float, float}|null
     */
    public function crowdedCuts(): ?array
    {
        for ($index = 1, $count = count($this->cuts); $index < $count; $index++) {
            if ($this->cuts[$index] - $this->cuts[$index - 1] < self::MINIMUM_CUT_GAP) {
                return [$this->cuts[$index - 1], $this->cuts[$index]];
            }
        }

        return null;
    }

    /**
     * What the task monitor and the Staged Files page say of a plan with doubts, which is why
     * each noted cut is where it is and then the notes about the search, or null for a sure plan.
     */
    public function cutNote(): ?string
    {
        $sentences = [...array_values($this->doubts), ...$this->notes];

        return $sentences === [] ? null : implode(' ', $sentences);
    }

    /**
     * The timeline the Adjust Cuts dialog opens on: the original's length, the cuts, where each
     * was expected and its search window, every candidate found, and the episode each part
     * becomes with the episodes a person may give a part instead. Times are in seconds, to the
     * thousandth.
     *
     * @param list<int> $parts The episode number of each part, in order.
     * @param list<array{number: int, title: string}> $episodes The episodes a part may become.
     * @param list<float>|null $sent The cuts the split is sent, which differ from the plan's when
     *        the task rounds them, or null for the plan's own.
     * @return array<string, mixed>
     */
    public function timeline(float $duration, int $season, array $parts, array $episodes, ?array $sent = null): array
    {
        $ms = static fn(float $seconds): float => round($seconds, 3);

        return [
            'kind' => 'timeline',
            'duration' => $ms($duration),
            'cuts' => array_map($ms, $sent ?? $this->cuts),
            'expected' => array_map($ms, $this->expected),
            'windows' => array_map(static fn(array $window): array => [$ms($window[0]), $ms($window[1])], $this->windows),
            'blacks' => array_map(static fn(array $black): array => [$ms($black[0]), $ms($black[1])], $this->blacks),
            'chapters' => array_map($ms, $this->chapters),
            'faint' => array_map(static fn(array $black): array => [$ms($black[0]), $ms($black[1])], $this->faint),
            'scenes' => array_map($ms, $this->scenes),
            'season' => $season,
            'parts' => $parts,
            'episodes' => $episodes,
        ];
    }
}
