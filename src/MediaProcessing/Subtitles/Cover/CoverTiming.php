<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Cover;

use App\MediaProcessing\Subtitles\Cues\Cue;
use App\MediaProcessing\Subtitles\Cues\CueList;

/**
 * Times cues so an opaque box stays on screen across a burned-in subtitle.
 *
 * Bottom cues form one chain in time order and take four steps: the start moves earlier, the
 * end moves later, the end stops at the next start, and a short gap closes. A top cue, placed
 * by `{\an4}` to `{\an9}`, moves earlier and keeps its length, unless Extend Top Boxes puts
 * the top cues in a chain of their own. A cue with no visible text is left out, as
 * {@see CoverText} leaves it out. No step ends a cue at or before its start.
 */
final readonly class CoverTiming
{
    /** An alignment above the bottom band, where the burned-in subtitle sits. */
    private const string RAISED_PATTERN = '/\{\\\\an[4-9]\}/';

    public function apply(CueList $cues, CoverTimingOptions $options): CoverTimingOutcome
    {
        $bottom = [];
        $top = [];
        foreach ($cues->cues as $position => $cue) {
            if (trim($cue->text) === '') {
                continue;
            }
            if (preg_match(self::RAISED_PATTERN, $cue->markup) === 1) {
                $top[] = $position;
                continue;
            }
            $bottom[] = $position;
        }

        $timed = $cues->cues;
        $bridged = $this->chain($cues->cues, $bottom, $options, $timed);
        if ($options->includeTopLines) {
            $bridged = [...$bridged, ...$this->chain($cues->cues, $top, $options, $timed)];
        } else {
            foreach ($top as $position) {
                $timed[$position] = $this->shifted($cues->cues[$position], $options->startEarlierMs);
            }
        }
        sort($bridged);

        return new CoverTimingOutcome(new CueList(array_values($timed)), $bridged);
    }

    /**
     * Applies shift, extend, no overlap and bridge to the cues at `$positions`, writing each
     * timed cue into `$timed` at its position.
     *
     * @param list<Cue> $cues
     * @param list<int> $positions
     * @param array<int, Cue> $timed
     * @param-out array<int, Cue> $timed
     * @return list<int> The index of each cue whose end the bridge moved.
     */
    private function chain(array $cues, array $positions, CoverTimingOptions $options, array &$timed): array
    {
        usort($positions, static fn(int $a, int $b): int => [$cues[$a]->startMs, $a] <=> [$cues[$b]->startMs, $b]);

        $bridged = [];
        foreach ($positions as $order => $position) {
            $cue = $cues[$position];
            $start = $this->earlier($cue->startMs, $options->startEarlierMs);
            $end = $cue->endMs + max(0, $options->endLaterMs);
            $nextPosition = $positions[$order + 1] ?? null;
            if ($nextPosition !== null) {
                [$end, $bridge] = $this->endBefore($cue, $start, $end, $cues[$nextPosition], $options);
                if ($bridge) {
                    $bridged[] = $cue->index;
                }
            }
            $timed[$position] = $this->withTiming($cue, $start, $end);
        }

        return $bridged;
    }

    /**
     * The end after the no overlap and bridge steps, and whether the bridge moved it.
     *
     * Both steps end the cue Remaining Box Gap before the next cue's shifted start. The bridge reads the
     * gap in the input, so a gap equal to Maximum Gap to Close closes.
     *
     * @return array{0: int, 1: bool}
     */
    private function endBefore(Cue $cue, int $start, int $end, Cue $next, CoverTimingOptions $options): array
    {
        $limit = $this->earlier($next->startMs, $options->startEarlierMs) - max(0, $options->gapLeftMs);
        if ($limit <= $start) {
            return [$end, false];
        }
        if ($end >= $limit) {
            return [$limit, false];
        }
        if ($options->closeGaps && $next->startMs - $cue->endMs <= $options->closeGapsUpToMs) {
            return [$limit, true];
        }

        return [$end, false];
    }

    /** A top cue outside the chain moves earlier by the shift and keeps its length. */
    private function shifted(Cue $cue, int $startEarlierMs): Cue
    {
        $start = $this->earlier($cue->startMs, $startEarlierMs);

        return $this->withTiming($cue, $start, $start + $cue->durationMs());
    }

    /** A time moved earlier, never before the start of the video. */
    private function earlier(int $ms, int $byMs): int
    {
        return max(0, $ms - max(0, $byMs));
    }

    private function withTiming(Cue $cue, int $startMs, int $endMs): Cue
    {
        return new Cue(
            index: $cue->index,
            startMs: $startMs,
            endMs: $endMs,
            text: $cue->text,
            markup: $cue->markup,
            italic: $cue->italic,
            soundDescription: $cue->soundDescription,
            lyrics: $cue->lyrics,
        );
    }
}
