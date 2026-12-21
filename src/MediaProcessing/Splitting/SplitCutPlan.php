<?php

declare(strict_types=1);

namespace App\MediaProcessing\Splitting;

use App\Core\Utils\DurationFormatter;
use App\Core\Utils\ListWords;

/**
 * The cut points chosen for a split, what each cut that needs a look is at, the cuts that were
 * found nowhere, and every candidate the detection found.
 *
 * A cut is noted when no black screen was found near it, so it sits at a chapter mark, a nearly
 * black screen, a scene change during a silence, or the exact share of the runtime, or when the
 * nearest black screen is far from where the cut was expected. The parts of such a split follow
 * Finished Output like any other, and one sentence on the file's row says where each noted cut is
 * and at what, such as "Cut at 11:19, at a nearly black screen." A cut is also unsure, which Finished Output's Wait When Unsure keeps in Staged Files, when it
 * is at a nearly black screen, a scene change during a silence, or the exact share of the runtime,
 * or when its black screen or chapter mark lies more than half the search window from where it was
 * expected. A cut that was found nowhere is missing. It stands at the exact share of the runtime,
 * and Split Evenly When No Break Is Found decides it: off, the file is not split, and on, the cut
 * is made there.
 *
 * The candidates are each black stretch, nearly black stretch, and scene change during a silence
 * found in a cut's search window and each chapter mark of the file, which the Adjust Cuts dialog
 * draws so a person moves a cut to one of them. A note about the whole search, such as one that
 * says a search failed, follows that sentence on the file's row.
 */
final readonly class SplitCutPlan
{
    /** The least time between two cuts, in seconds, below which the parts are not episodes. */
    public const float MINIMUM_CUT_GAP = 60.0;

    /**
     * @param list<float>        $cuts   Seconds into the original, ascending.
     * @param array<int, string> $doubts What each noted cut is at, such as "a nearly black
     *                                   screen", keyed by the cut's position, where 0 is the
     *                                   cut before episode 2.
     * @param array<int, float> $missing The exact share of the runtime, in seconds, of each cut
     *                                   that was found nowhere, which is where it stands, keyed
     *                                   the same way.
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
     * @param list<int> $farCuts The position of each cut with no keyframe within
     *                           {@see SplitCutFinder::KEYFRAME_REACH_SECONDS} of it, whose part
     *                           starts on the first keyframe after it, however far.
     * @param array<int, float> $blacksOverSound Where the nearly black screen nearest each missing
     *                           cut is, in seconds, when the sound goes on through it, so it is
     *                           no break, keyed by the cut's position.
     */
    public function __construct(
        public array $cuts,
        public array $doubts = [],
        public array $missing = [],
        public array $unsure = [],
        public array $expected = [],
        public array $windows = [],
        public array $blacks = [],
        public array $chapters = [],
        public array $faint = [],
        public array $scenes = [],
        public array $notes = [],
        public ?array $sent = null,
        public array $farCuts = [],
        public array $blacksOverSound = [],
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
     * @param bool $foundOnly Compare only the cuts that were found, as for a file whose missing
     *                        cuts are not made.
     * @return array{float, float}|null
     */
    public function crowdedCuts(bool $foundOnly = false): ?array
    {
        $cuts = array_values($foundOnly ? array_diff_key($this->cuts, $this->missing) : $this->cuts);
        for ($index = 1, $count = count($cuts); $index < $count; $index++) {
            if ($cuts[$index] - $cuts[$index - 1] < self::MINIMUM_CUT_GAP) {
                return [$cuts[$index - 1], $cuts[$index]];
            }
        }

        return null;
    }

    /**
     * What the task monitor and the Staged Files page say of a plan with noted cuts or notes about
     * the search, or null for a plan with neither.
     */
    public function cutNote(): ?string
    {
        $sentences = [...$this->notedCuts(), ...$this->notes];

        return $sentences === [] ? null : implode(' ', $sentences);
    }

    /**
     * What the row of a file left whole says of each nearly black screen that was not taken as a
     * break because the sound goes on through it, such as "The nearly black screen at 12:15 is not
     * taken as a break, because the sound goes on through it.", or null when there is none. A
     * person sees such a screen on the timeline of Choose Where to Cut, so the row says why the
     * file was not cut there.
     */
    public function blacksOverSoundNote(): ?string
    {
        $times = array_map(DurationFormatter::position(...), array_values(array_intersect_key($this->blacksOverSound, $this->missing)));

        return match (count($times)) {
            0 => null,
            1 => sprintf('The nearly black screen at %s is not taken as a break, because the sound goes on through it.', $times[0]),
            default => sprintf('The nearly black screens at %s are not taken as breaks, because the sound goes on through them.', ListWords::joined($times)),
        };
    }

    /**
     * One sentence that says where the file is cut and at what, for the noted cuts alone, such as
     * "Cut at 25:56 and 48:56, each at a scene change during a silence, and at 1:15:05, at a nearly
     * black screen." Cuts at the same kind of place share its name, so a file of many episodes
     * still gets one short sentence.
     *
     * @return list<string> The sentence, or nothing when no cut is noted.
     */
    private function notedCuts(): array
    {
        $places = [];
        foreach ($this->doubts as $position => $place) {
            $places[$place][] = DurationFormatter::position($this->cuts[$position] ?? 0.0);
        }
        $named = [];
        foreach ($places as $place => $times) {
            $named[] = sprintf('at %s, %sat %s', ListWords::joined($times), count($times) > 1 ? 'each ' : '', $place);
        }
        $last = array_pop($named);
        if ($last === null) {
            return [];
        }

        // Semicolons part three places or more, because the commas inside each would run together.
        return ['Cut ' . match (count($named)) {
            0 => $last,
            1 => $named[0] . ', and ' . $last,
            default => implode('; ', $named) . '; and ' . $last,
        } . '.'];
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
