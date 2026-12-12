<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Timing;

/**
 * One search of {@see SpeechAligner}: the spoken lines of one subtitle against the signals of one
 * speech profile, from the whole-file search to the parts. Every threshold is a constant of
 * {@see SpeechAligner}.
 *
 * The steps run in order. The whole file is searched for one shift and speed, and a steady drift
 * is folded into the speed. The subtitle is split into windows of about six minutes, and each
 * window's search proposes its best shifts, with the clear best shift of each two minutes within
 * it, so a stretch between two ad breaks close together has a shift of its own. When the
 * subtitle spans more of the video than the video holds, the windows are searched near no change
 * too. The pieces are then chosen line by line among those shifts, where moving from one shift to another costs {@see SpeechAligner::SWITCH_COST} less a
 * bonus for the pause before the line, so a join falls at the pause that scores best. Where the
 * second of two pieces moves earlier than the first, the subtitle holds time the video lacks, and
 * the lines that fit in that time or would start on the second piece are taken out, while a line
 * longer than that time keeps its place. Every piece is searched again on
 * its own lines and goes back into a neighbor when it is not clear enough, unless it stands far
 * above chance, and the pieces left are set to the hundredth of a second and given a drift of
 * their own when one fits. A second disc that lands inside the first while its lines score in
 * place is taken for lines listed out of order, and the search runs again on the lines in time
 * order. A subtitle the windows refuse is lined up as one piece when the whole file's best
 * stands far above chance and a window agrees with it.
 *
 * Lines are counted from zero among the spoken lines, and {@see parts()} turns them into
 * positions in the cue list at the end.
 */
final readonly class SpeechSearch
{
    /**
     * @param list<int> $starts The spoken lines' starts in milliseconds, in the order of the cue list.
     * @param list<int> $ends The spoken lines' ends in milliseconds.
     * @param list<int> $positions Each spoken line's position in the cue list.
     * @param int $unchangedMs How near no change an answer is left as no change, as {@see SpeechAligner::UNCHANGED_MS} says.
     * @param list<int> $lineStartsMs Every line's start in milliseconds, by its position in the cue
     *     list, when the lines are on one disc, so {@see parts()} gives a line that is no spoken line
     *     the part of the spoken line nearest it in time. Empty gives it the part of the next spoken
     *     line in the file.
     */
    public function __construct(
        private SpeechSignals $signals,
        private array $starts,
        private array $ends,
        private array $positions,
        private int $unchangedMs = SpeechAligner::UNCHANGED_MS,
        private array $lineStartsMs = [],
    ) {}

    /**
     * The change in parts, or the refusal, for a subtitle that passed the checks made before any
     * signal is built.
     *
     * @param list<int> $breaks The spoken lines that start a second disc.
     * @param list<SubtitleSpeed> $speeds
     */
    public function answer(int $lineCount, array $breaks, float $coverage, array $speeds): SpeechAlignment
    {
        $spoken = count($this->starts);
        $durationMs = $this->signals->durationMs();
        $whole = $this->wholeFile($speeds);
        $windows = $this->windows($breaks, $whole, $coverage > 1.0);
        $sureShare = $this->sureShare($windows, $whole, $durationMs);
        $pieces = $this->pieces($windows, $whole, $breaks);
        [$pieces, $failed] = $this->checkPieces($pieces, $breaks);
        $pieces = $this->mergeAgreeing($pieces, $breaks);
        if ($this->discsOverlap($pieces, $breaks, $whole['offsetMs'])) {
            return $this->inTimeOrder()->answer($lineCount, [], $coverage, $speeds);
        }
        $agreeShare = $this->agreeShare($windows, $pieces, $whole, $durationMs);

        $refusal = null;
        if ($sureShare < SpeechAligner::MIN_SURE_SHARE && $whole['ratio'] < SpeechAligner::STRONG_RATIO) {
            $refusal = SpeechRefusal::NoPiecesAgree;
        }
        if ($refusal !== null && $failed === null && count($pieces) > 1 && min(array_map(static fn(SpeechPiece $piece): float => $piece->standout, $pieces)) >= SpeechAligner::STANDOUT) {
            // Pieces that each stand far above chance agree on the video, though the windows,
            // which straddle the joins, are not sure on their own.
            $refusal = null;
        }
        if ($failed !== null && (count($pieces) === 1 || $refusal === null)) {
            $refusal = SpeechRefusal::NotClearlyBest;
        }
        if ($coverage < SpeechAligner::MIN_COVERAGE && $whole['ratio'] < SpeechAligner::PART_RATIO) {
            $refusal = SpeechRefusal::CoversTooLittle;
        }
        $ratio = $failed['ratio'] ?? min(array_map(static fn(SpeechPiece $piece): float => $piece->ratio, $pieces));
        $required = $failed['required'] ?? (count($pieces) === 1 ? SpeechAligner::ONE_PIECE_RATIO : SpeechAligner::PIECE_RATIO);
        if ($refusal === SpeechRefusal::CoversTooLittle) {
            $ratio = $whole['ratio'];
            $required = SpeechAligner::PART_RATIO;
        }
        if ($refusal !== null && $refusal !== SpeechRefusal::CoversTooLittle && $this->bestIsNoChange($whole)) {
            $unchanged = new SpeechPiece(0, max(0, $spoken - 1), 0, 1.0, $whole['ratio']);
            [$parts, $partRatios] = $this->parts([$unchanged], $lineCount);

            return SpeechAlignment::lined($lineCount, $parts, $partRatios, $spoken, $coverage, $whole['ratio'], SpeechAligner::UNCHANGED_RATIO, $speeds, $sureShare, $agreeShare, $whole['offsetMs'], $whole['factor']);
        }
        if ($refusal !== null && $this->standsOut($whole, $windows, $pieces)) {
            // The whole file's best change stands so far above chance, and a window agrees with
            // it so closely, that no other video's subtitle has done so, though a rival a few
            // seconds away scores nearly as well, as in dense dialogue where every shift of a
            // second or two still covers speech.
            $pieces = [new SpeechPiece(0, max(0, $spoken - 1), $whole['offsetMs'], $whole['factor'], $whole['ratio'])];
            $refusal = null;
            $ratio = $whole['ratio'];
            $required = SpeechAligner::STANDOUT_NEEDS_NO_RATIO;
        }
        if ($refusal !== null) {
            return SpeechAlignment::refused($lineCount, $refusal, $spoken, $coverage, $ratio, $required, $speeds, $sureShare, $agreeShare, $whole['offsetMs'], $whole['factor']);
        }

        [$pieces, $keptThrough] = $this->joined($pieces, $breaks);
        $tuned = [];
        foreach ($pieces as $piece) {
            $fine = $this->fineShift($piece->first, $piece->last, $piece->factor, $piece->offsetMs, SpeechAligner::FINE_WINDOW_MS);
            $tuned[] = $this->drift($piece->withChange($piece->factor, $fine));
        }
        if ($this->isNearlyNoChange($tuned) || (count($tuned) === 1 && $tuned[0]->factor === 1.0 && $this->bestIsNoChange($whole) && abs($tuned[0]->offsetMs - $whole['offsetMs']) > SpeechAligner::FINE_LEAP_MS)) {
            $tuned = [new SpeechPiece(0, max(0, $spoken - 1), 0, 1.0, $whole['ratio'])];
        } else {
            $tuned = $this->withLinesOverJoins($tuned, $keptThrough);
        }
        $kept = $this->trimOutside($tuned, $durationMs);

        [$parts, $partRatios] = $this->parts($kept, $lineCount);

        return SpeechAlignment::lined($lineCount, $parts, $partRatios, $spoken, $coverage, $ratio, $required, $speeds, $sureShare, $agreeShare, $whole['offsetMs'], $whole['factor']);
    }

    /**
     * One shift and speed for the whole file: each speed searched within
     * {@see SpeechAligner::MAX_SHIFT_MS}, where a speed must score 2% more than no change to
     * replace it, and then a steady drift folded into the speed when the file's stretches agree on one.
     *
     * @param list<SubtitleSpeed> $speeds
     * @return array{offsetMs: int, factor: float, ratio: float, score: float, standout: float}
     */
    private function wholeFile(array $speeds): array
    {
        $reach = intdiv(SpeechAligner::MAX_SHIFT_MS, SpeechSignals::COARSE_MS);
        $last = count($this->starts) - 1;
        $best = ['offsetMs' => 0, 'factor' => 1.0, 'ratio' => 0.0, 'score' => -INF, 'standout' => 0.0];
        foreach ($speeds as $speed) {
            $factor = $speed->factor(1.0);
            $found = $this->search(0, $last, $factor, -$reach, $reach);
            if ($best['score'] === -INF || $found['score'] > $best['score'] * ($speed === SubtitleSpeed::None ? 1.0 : 1.02)) {
                $best = ['offsetMs' => $found['offsetMs'], 'factor' => $factor, 'ratio' => $found['ratio'], 'score' => $found['score'], 'standout' => $found['standout']];
            }
        }
        $best = $this->longerThanVideo($best, $speeds);

        $slope = $this->steadyDrift($best['factor'], $best['offsetMs']);
        if ($slope === null) {
            return $best;
        }
        $factor = self::snapFactor($best['factor'], $best['factor'] * (1 + $slope));
        $drifted = $this->search(0, $last, $factor, -$reach, $reach);
        if ($drifted['score'] <= $best['score'] + SpeechAligner::DRIFT_GAIN / 3 * abs($best['score'])) {
            return $best;
        }

        return ['offsetMs' => $drifted['offsetMs'], 'factor' => $factor, 'ratio' => $drifted['ratio'], 'score' => $drifted['score'], 'standout' => $drifted['standout']];
    }

    /**
     * The whole file's change, or a better one further back when the subtitle runs on more than
     * {@see SpeechAligner::MAX_SHIFT_MS} past the end of the video, as a whole film's subtitle
     * does against its second half. The shifts that move the subtitle back so far are first
     * searched a second at a time at each speed, because the speed the whole file chose is
     * chance when half its lines miss the video, and the best of them again at a tenth of a
     * second.
     *
     * @param array{offsetMs: int, factor: float, ratio: float, score: float, standout: float} $best
     * @param list<SubtitleSpeed> $speeds
     * @return array{offsetMs: int, factor: float, ratio: float, score: float, standout: float}
     */
    private function longerThanVideo(array $best, array $speeds): array
    {
        $unit = SpeechSignals::COARSE_MS;
        $reach = intdiv(SpeechAligner::MAX_SHIFT_MS, $unit);
        $last = count($this->starts) - 1;
        $kept = $best;
        foreach ($speeds as $speed) {
            $factor = $speed->factor(1.0);
            $overhang = (int) round(($this->ends === [] ? 0 : max($this->ends)) * $factor / $unit) - $this->signals->units();
            if ($overhang <= $reach) {
                continue;
            }
            $wide = self::judge($this->scores(0, $last, $factor, -$overhang - $reach, -$reach, SpeechAligner::WIDE_STEP_UNITS), $unit);
            $center = intdiv($wide['offsetMs'], $unit);
            $found = $this->search(0, $last, $factor, $center - $reach, $center + $reach);
            // The two are judged by their ratios, not their scores, because at the shift that
            // keeps every line over the video each line lands on some speech, which scores more
            // than half the lines landing on the right speech.
            if ($found['ratio'] > max($kept['ratio'], SpeechAligner::ONE_PIECE_RATIO)) {
                $kept = ['offsetMs' => $found['offsetMs'], 'factor' => $factor, 'ratio' => $found['ratio'], 'score' => $found['score'], 'standout' => $found['standout']];
            }
        }

        return $kept;
    }

    /**
     * The slope of a drift the whole file's stretches agree on, or null when they agree on none:
     * each stretch of {@see SpeechAligner::DRIFT_STRETCH_MS} is searched near the whole file's
     * shift, a line through the sure stretches' shifts ignores outliers, and the drift counts when
     * it moves a line by at least half a second over the file and three of four sure stretches
     * sit within a second of the line.
     */
    private function steadyDrift(float $factor, int $offsetMs): ?float
    {
        $near = intdiv(SpeechAligner::DRIFT_SEARCH_MS, SpeechSignals::COARSE_MS);
        $center = intdiv($offsetMs, SpeechSignals::COARSE_MS);
        $points = [];
        foreach ($this->stretches(0, count($this->starts) - 1) as [$a, $b]) {
            $found = $this->search($a, $b, $factor, $center - $near, $center + $near);
            if ($found['ratio'] >= SpeechAligner::SURE_RATIO) {
                $points[] = [($this->starts[$a] + $this->ends[$b]) / 2 * $factor, (float) $found['offsetMs']];
            }
        }
        $fit = self::robustLine($points);
        if ($fit === null) {
            return null;
        }
        [$slope, $intercept] = $fit;
        $close = 0;
        foreach ($points as [$x, $y]) {
            $close += abs($y - ($intercept + $slope * $x)) <= 1000 ? 1 : 0;
        }
        $span = $points[count($points) - 1][0] - $points[0][0];

        return abs($slope) * $span >= 500 && $close >= 0.75 * count($points) ? $slope : null;
    }

    /**
     * The subtitle in windows of about {@see SpeechAligner::WINDOW_MS} of lines, never across a
     * disc break, each searched near the whole file's shift and near the last sure window's
     * shift, and a window that starts a disc also near where the disc before it ended. Each
     * window keeps its best shift, its ratio, whether it is sure, and the best shifts of its
     * search, which the pieces are chosen among.
     *
     * @param list<int> $breaks
     * @param array{offsetMs: int, factor: float, ratio: float, score: float, standout: float} $whole
     * @return list<array{a: int, b: int, offsetMs: int, ratio: float, sure: bool, peaks: list<int>}>
     */
    private function windows(array $breaks, array $whole, bool $spansMore): array
    {
        $count = count($this->starts);
        $discStart = array_flip($breaks);
        $factor = $whole['factor'];
        $reach = SpeechAligner::MAX_SHIFT_MS;
        $prior = $whole['offsetMs'];
        $lastEnd = null;
        $windows = [];
        $start = 0;
        while ($start < $count) {
            $end = $start;
            while ($end + 1 < $count && !isset($discStart[$end + 1]) && $this->starts[$end + 1] - $this->starts[$start] < SpeechAligner::WINDOW_MS) {
                $end++;
            }
            // A subtitle that spans more of the video than the video holds, as one with ad breaks
            // does, starts near no change and ends near the whole file's shift, which is where
            // its longest stretch lies, so its windows are searched near no change too.
            $low = min($whole['offsetMs'], $prior, $spansMore ? 0 : $prior) - $reach;
            $high = max($whole['offsetMs'], $prior, $spansMore ? 0 : $prior) + $reach;
            if (isset($discStart[$start]) && $lastEnd !== null) {
                $guess = $lastEnd - (int) round($this->starts[$start] * $factor);
                $low = min($low, $guess - 60_000);
                $high = max($high, $guess + $reach);
            }
            $scores = $this->scores($start, $end, $factor, intdiv($low, SpeechSignals::COARSE_MS), intdiv($high, SpeechSignals::COARSE_MS));
            $found = self::judge($scores, SpeechSignals::COARSE_MS);
            $sure = $found['ratio'] >= SpeechAligner::SURE_RATIO && $end - $start >= SpeechAligner::SURE_WINDOW_LINES;
            if ($sure) {
                $prior = $found['offsetMs'];
            }
            $lastEnd = (int) round($this->ends[$end] * $factor) + ($sure ? $found['offsetMs'] : $prior);
            $windows[] = ['a' => $start, 'b' => $end, 'offsetMs' => $found['offsetMs'], 'ratio' => $found['ratio'], 'sure' => $sure, 'peaks' => self::peaks($scores)];
            $start = $end + 1;
        }

        return $windows;
    }

    /**
     * Whether a disc's first piece lands more than {@see SpeechAligner::DISC_OVERLAP_MS} before
     * the end of the piece before it, and its lines score at their listed times, under the whole
     * file's change, at least {@see SpeechAligner::IN_PLACE_SHARE} as far over the median as at
     * their own best shift. A second disc does neither, because its lines follow the first disc's
     * and their listed times fall in the first disc's half of the video. Lines listed after the
     * others, as the lyrics of an opening song can be after the dialogue, do both, and are
     * searched again in the order they are spoken.
     *
     * @param non-empty-list<SpeechPiece> $pieces
     * @param list<int> $breaks
     */
    private function discsOverlap(array $pieces, array $breaks, int $wholeOffsetMs): bool
    {
        $discStart = array_flip($breaks);
        $reach = intdiv(SpeechAligner::MAX_SHIFT_MS, SpeechSignals::COARSE_MS);
        foreach ($pieces as $i => $piece) {
            if ($i === 0 || !isset($discStart[$piece->first])) {
                continue;
            }
            $before = $pieces[$i - 1];
            if ($piece->timeOf($this->starts[$piece->first]) >= $before->timeOf($this->ends[$before->last]) - SpeechAligner::DISC_OVERLAP_MS) {
                continue;
            }
            $center = intdiv($piece->offsetMs, SpeechSignals::COARSE_MS);
            $own = $this->search($piece->first, $piece->last, $piece->factor, $center - $reach, $center + $reach);
            $listed = $this->piecesScore($piece->first, $piece->last, $piece->withChange($piece->factor, $wholeOffsetMs));
            if ($listed - $own['median'] >= SpeechAligner::IN_PLACE_SHARE * ($own['score'] - $own['median'])) {
                return true;
            }
        }

        return false;
    }

    /** The same search with the spoken lines sorted by their start, so no disc break is left. */
    private function inTimeOrder(): self
    {
        $order = array_keys($this->starts);
        usort($order, fn(int $a, int $b): int => [$this->starts[$a], $a] <=> [$this->starts[$b], $b]);

        return new self(
            $this->signals,
            array_map(fn(int $i): int => $this->starts[$i], $order),
            array_map(fn(int $i): int => $this->ends[$i], $order),
            array_map(fn(int $i): int => $this->positions[$i], $order),
            $this->unchangedMs,
        );
    }

    /**
     * The share of the windows that are sure, counting only the windows the whole file's change
     * puts mostly inside the video, because a window of lines the video does not hold has no
     * speech to be sure of.
     *
     * @param list<array{a: int, b: int, offsetMs: int, ratio: float, sure: bool, peaks: list<int>}> $windows
     * @param array{offsetMs: int, factor: float, ratio: float, score: float, standout: float} $whole
     */
    private function sureShare(array $windows, array $whole, int $durationMs): float
    {
        $counted = 0;
        $sure = 0;
        foreach ($windows as $window) {
            $from = $this->starts[$window['a']] * $whole['factor'] + $whole['offsetMs'];
            $to = $this->ends[$window['b']] * $whole['factor'] + $whole['offsetMs'];
            $inside = min($to, $durationMs) - max($from, 0);
            if ($to <= $from || $inside < 0.5 * ($to - $from)) {
                continue;
            }
            $counted++;
            $sure += $window['sure'] ? 1 : 0;
        }

        return $counted === 0 ? 0.0 : $sure / $counted;
    }

    /**
     * The pieces, chosen line by line among the shifts the windows proposed: each line scores the
     * coarse signal under it at each shift, moving to another shift costs
     * {@see SpeechAligner::SWITCH_COST} less a bonus for the pause before the line, and moving at
     * a disc break costs nothing, because the times start over there. The best path over every
     * line is found in one pass, and each run of lines on one shift is a piece.
     *
     * @param list<array{a: int, b: int, offsetMs: int, ratio: float, sure: bool, peaks: list<int>}> $windows
     * @param array{offsetMs: int, factor: float, ratio: float, score: float, standout: float} $whole
     * @param list<int> $breaks
     * @return non-empty-list<SpeechPiece>
     */
    private function pieces(array $windows, array $whole, array $breaks): array
    {
        $factor = $whole['factor'];
        $unit = SpeechSignals::COARSE_MS;
        $shifts = [intdiv($whole['offsetMs'], $unit)];
        foreach ($windows as $window) {
            foreach ($window['peaks'] as $peak) {
                $shifts[] = $peak;
            }
        }
        foreach ($this->shortPeaks($windows, $factor, $breaks) as $peak) {
            $shifts[] = $peak;
        }
        $shifts = self::distinct($shifts, intdiv(SpeechAligner::SAME_SHIFT_MS, $unit));
        $count = count($this->starts);
        $discStart = array_flip($breaks);

        $starts = [];
        $ends = [];
        for ($i = 0; $i < $count; $i++) {
            $starts[] = (int) round($this->starts[$i] * $factor / $unit);
            $ends[] = (int) round($this->ends[$i] * $factor / $unit);
        }
        $k = count($shifts);
        $best = [];
        $from = [];
        $previous = array_fill(0, $k, 0.0);
        for ($i = 0; $i < $count; $i++) {
            $top = 0;
            for ($s = 1; $s < $k; $s++) {
                if ($previous[$s] > $previous[$top]) {
                    $top = $s;
                }
            }
            $pause = $i === 0 ? 0 : max(0, $this->starts[$i] - $this->ends[$i - 1]);
            $switch = isset($discStart[$i]) ? 0.0 : SpeechAligner::SWITCH_COST - SpeechAligner::SWITCH_PAUSE_BONUS * log(1 + $pause / 2000);
            $row = [];
            $back = [];
            for ($s = 0; $s < $k; $s++) {
                $stay = $previous[$s];
                $move = $previous[$top] - $switch;
                [$base, $came] = $top !== $s && $move > $stay ? [$move, $top] : [$stay, $s];
                $row[] = $base + $this->signals->coarseSum($starts[$i], $ends[$i], $shifts[$s]);
                $back[] = $came;
            }
            $from[] = $back;
            $previous = $row;
            $best = $row;
        }

        $state = 0;
        foreach ($best as $s => $score) {
            if ($score > $best[$state]) {
                $state = $s;
            }
        }
        $path = array_fill(0, $count, 0);
        for ($i = $count - 1; $i >= 0; $i--) {
            $path[$i] = $state;
            $state = $from[$i][$state];
        }

        $pieces = [];
        $first = 0;
        for ($i = 1; $i <= $count; $i++) {
            if ($i === $count || $path[$i] !== $path[$i - 1] || isset($discStart[$i])) {
                $pieces[] = new SpeechPiece($first, $i - 1, $shifts[$path[$i - 1]] * $unit, $factor);
                $first = $i;
            }
        }

        return $pieces === [] ? [new SpeechPiece(0, max(0, $count - 1), $whole['offsetMs'], $factor)] : $pieces;
    }

    /**
     * The best shifts of short windows of {@see SpeechAligner::SHORT_WINDOW_MS} of lines, each
     * searched within {@see SpeechAligner::MAX_SHIFT_MS} of the shift of the long window that
     * holds it and of the last clear short window's shift in its disc, which follows a run of ad
     * breaks further than one long window reaches, and kept only when clearly best, because a stretch between two ad breaks close
     * together is shorter than a long window and has no peak of its own there.
     *
     * @param list<array{a: int, b: int, offsetMs: int, ratio: float, sure: bool, peaks: list<int>}> $windows
     * @param list<int> $breaks
     * @return list<int> Lags in coarse units.
     */
    private function shortPeaks(array $windows, float $factor, array $breaks): array
    {
        $discStart = array_flip($breaks);
        $reach = intdiv(SpeechAligner::MAX_SHIFT_MS, SpeechSignals::COARSE_MS);
        $peaks = [];
        $prior = null;
        foreach ($windows as $window) {
            $center = intdiv($window['offsetMs'], SpeechSignals::COARSE_MS);
            if (isset($discStart[$window['a']])) {
                $prior = null;
            }
            $start = $window['a'];
            while ($start <= $window['b']) {
                $end = $start;
                while ($end + 1 <= $window['b'] && !isset($discStart[$end + 1]) && $this->starts[$end + 1] - $this->starts[$start] < SpeechAligner::SHORT_WINDOW_MS) {
                    $end++;
                }
                if ($end - $start >= SpeechAligner::SURE_WINDOW_LINES) {
                    $found = $this->search($start, $end, $factor, min($center, $prior ?? $center) - $reach, max($center, $prior ?? $center) + $reach);
                    if ($found['ratio'] >= SpeechAligner::SURE_RATIO) {
                        $prior = intdiv($found['offsetMs'], SpeechSignals::COARSE_MS);
                        $peaks[] = $prior;
                    }
                }
                $start = $end + 1;
            }
        }

        return $peaks;
    }

    /**
     * Every piece searched again on its own lines within {@see SpeechAligner::MAX_SHIFT_MS} of its
     * shift. A piece of fewer than {@see SpeechAligner::MIN_PIECE_LINES} lines first goes into a
     * neighbor without a search, because it is too short to place on its own. Then the least
     * clear piece that falls short of its ratio goes into the neighbor whose shift scores its
     * lines better, unless a disc break lies between them, and the pieces are checked again, until
     * every piece is clear or one is left. A piece whose lines did not change keeps its search.
     * The second value names the ratio of the least clear piece that failed and the ratio it
     * needed, or is null when none failed.
     *
     * @param non-empty-list<SpeechPiece> $pieces
     * @param list<int> $breaks
     * @return array{non-empty-list<SpeechPiece>, array{ratio: float, required: float}|null}
     */
    private function checkPieces(array $pieces, array $breaks): array
    {
        $reach = intdiv(SpeechAligner::MAX_SHIFT_MS, SpeechSignals::COARSE_MS);
        $discStart = array_flip($breaks);
        $pieces = $this->absorbShort($pieces, $discStart);
        $searched = [];
        while (true) {
            $checked = [];
            $worst = null;
            $required = count($pieces) === 1 ? SpeechAligner::ONE_PIECE_RATIO : SpeechAligner::PIECE_RATIO;
            $found = [];
            foreach ($pieces as $piece) {
                $key = $piece->first . ':' . $piece->last;
                if (!isset($searched[$key])) {
                    $center = intdiv($piece->offsetMs, SpeechSignals::COARSE_MS);
                    $searched[$key] = $this->search($piece->first, $piece->last, $piece->factor, $center - $reach, $center + $reach);
                }
                $found[] = $searched[$key];
                $checked[] = $piece->withShift($searched[$key]['offsetMs'], $searched[$key]['ratio'], $searched[$key]['standout']);
            }
            $pieces = $checked;
            foreach ($pieces as $i => $piece) {
                $need = match (true) {
                    self::isBlip($pieces, $i, $discStart), $this->landsOnANeighbor($pieces, $i, $discStart) => SpeechAligner::BLIP_PIECE_RATIO,
                    self::standsApart($pieces, $i, $discStart) => max($required, SpeechAligner::APART_PIECE_RATIO),
                    default => $required,
                };
                $short = $found[$i]['ratio'] / $need;
                if ($need !== SpeechAligner::BLIP_PIECE_RATIO && $found[$i]['standout'] >= SpeechAligner::PIECE_STANDOUT) {
                    // A piece that stands far above chance is clear though a rival a few
                    // seconds away scores nearly as well, but a piece that leaves its two
                    // neighbors' shift and returns to it still needs its ratio.
                    $short = max($short, 1.0);
                }
                if (count($pieces) > 1) {
                    $short = min($short, $this->separation($pieces, $i, $found[$i], $discStart) / SpeechAligner::MIN_SEPARATION);
                }
                if ($short < 1.0 && ($worst === null || $short < $worst['short'])) {
                    $worst = ['index' => $i, 'ratio' => $found[$i]['ratio'], 'required' => $need, 'short' => $short, 'byRatio' => $found[$i]['ratio'] < $need];
                }
            }
            if ($worst === null) {
                return [$pieces, null];
            }
            $merged = $this->mergeIntoNeighbor($pieces, $worst['index'], $discStart);
            if ($merged === null) {
                if (!$worst['byRatio']) {
                    return [$pieces, null];
                }

                return [$pieces, ['ratio' => $worst['ratio'], 'required' => $worst['required']]];
            }
            $pieces = $merged;
        }
    }

    /**
     * Whether a piece's shift stands apart from the shift its two neighbors in its disc share,
     * which a cut, an ad break, or a missing scene never makes, because each moves every line
     * after it alike.
     *
     * @param list<SpeechPiece> $pieces
     * @param array<int, int> $discStart
     */
    private static function isBlip(array $pieces, int $i, array $discStart): bool
    {
        $before = $pieces[$i - 1] ?? null;
        $piece = $pieces[$i] ?? null;
        $after = $pieces[$i + 1] ?? null;
        if ($before === null || $piece === null || $after === null || isset($discStart[$piece->first]) || isset($discStart[$after->first])) {
            return false;
        }

        return abs($before->offsetMs - $after->offsetMs) <= SpeechAligner::RIVAL_MS && abs($piece->offsetMs - $before->offsetMs) > SpeechAligner::RIVAL_MS;
    }

    /**
     * Whether the first piece of a disc puts its lines where the next piece, which lines up
     * better, already puts its own. That holds when the first piece's first line lands after the
     * next piece's first line, which lies inside the video, and at least
     * {@see SpeechAligner::SHARED_STRETCH_SHARE} of the first piece's lines start within
     * {@see SpeechAligner::SHARED_LINE_MS} of a line of the next piece. The lines of a subtitle
     * come in the order they are spoken, so an opening placed in the middle of the next run is a
     * chance peak, as the cold open of Grey's Anatomy S10E09 scores on the trial's opening
     * statement 8.5 minutes in. Each line counts on its own, because a piece found by the search
     * can still hold a line or two of the part beside it, and an opening whose last lines only
     * reach into the next run, as the lines of a scene the video lacks do, keeps its place.
     *
     * @param list<SpeechPiece> $pieces
     * @param array<int, int> $discStart
     */
    private function landsOnANeighbor(array $pieces, int $i, array $discStart): bool
    {
        $piece = $pieces[$i];
        if (($i > 0 && !isset($discStart[$piece->first])) || $i + 1 >= count($pieces) || isset($discStart[$pieces[$i + 1]->first])) {
            return false;
        }
        $next = $pieces[$i + 1];
        $theirFirst = $next->timeOf($this->starts[$next->first]);
        if ($next->ratio <= $piece->ratio || $theirFirst < 0 || $piece->timeOf($this->starts[$piece->first]) < $theirFirst) {
            return false;
        }
        $theirs = [];
        for ($line = $next->first; $line <= $next->last; $line++) {
            $theirs[] = $next->timeOf($this->starts[$line]);
        }
        sort($theirs);
        $shared = 0;
        for ($line = $piece->first; $line <= $piece->last; $line++) {
            if (self::hasNear($theirs, $piece->timeOf($this->starts[$line]), SpeechAligner::SHARED_LINE_MS)) {
                $shared++;
            }
        }

        return $shared >= SpeechAligner::SHARED_STRETCH_SHARE * ($piece->last - $piece->first + 1);
    }

    /**
     * Whether one of the sorted times lies within `$reach` of a time.
     *
     * @param list<float> $sorted
     */
    private static function hasNear(array $sorted, float $at, int $reach): bool
    {
        $low = 0;
        $high = count($sorted);
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            if ($sorted[$middle] < $at - $reach) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $low < count($sorted) && $sorted[$low] <= $at + $reach;
    }

    /**
     * Whether a piece's shift is more than {@see SpeechAligner::RIVAL_MS} from the shift of each
     * neighbor in its disc, which a cut or an ad break makes and a chance peak of a few lines
     * makes too.
     *
     * @param list<SpeechPiece> $pieces
     * @param array<int, int> $discStart
     */
    private static function standsApart(array $pieces, int $i, array $discStart): bool
    {
        $piece = $pieces[$i];
        $neighbors = [];
        if ($i > 0 && !isset($discStart[$piece->first])) {
            $neighbors[] = $pieces[$i - 1];
        }
        if ($i + 1 < count($pieces) && !isset($discStart[$pieces[$i + 1]->first])) {
            $neighbors[] = $pieces[$i + 1];
        }
        foreach ($neighbors as $neighbor) {
            if (abs($neighbor->offsetMs - $piece->offsetMs) <= SpeechAligner::RIVAL_MS) {
                return false;
            }
        }

        return $neighbors !== [];
    }

    /**
     * How far a piece stands apart from the neighbors it could join: the best score of its own
     * lines less their score at the closer neighbor's change, over the best score less the median
     * score of its search. A piece of its own, as after a cut or an ad break, scores its
     * neighbor's change near the median, about 1, while a stretch of weak speech that drew a
     * shift of its own by chance scores its neighbor's change nearly as well as its own, near 0.
     * A disc break between two pieces keeps them apart, which counts as 1.
     *
     * @param non-empty-list<SpeechPiece> $pieces
     * @param array{offsetMs: int, ratio: float, score: float, median: float, standout: float} $found
     * @param array<int, int> $discStart
     */
    private function separation(array $pieces, int $i, array $found, array $discStart): float
    {
        $piece = $pieces[$i];
        $spread = $found['score'] - $found['median'];
        if ($spread <= 1e-9) {
            return 0.0;
        }
        $nearest = null;
        if ($i > 0 && !isset($discStart[$piece->first])) {
            $nearest = $this->piecesScore($piece->first, $piece->last, $piece->withChange($piece->factor, $pieces[$i - 1]->offsetMs));
        }
        if ($i + 1 < count($pieces) && !isset($discStart[$pieces[$i + 1]->first])) {
            $after = $this->piecesScore($piece->first, $piece->last, $piece->withChange($piece->factor, $pieces[$i + 1]->offsetMs));
            $nearest = $nearest === null ? $after : max($nearest, $after);
        }

        return $nearest === null ? 1.0 : ($found['score'] - $nearest) / $spread;
    }

    /**
     * The pieces with each piece of fewer than {@see SpeechAligner::MIN_PIECE_LINES} lines merged
     * into a neighbor, the shortest first, except a piece a disc break keeps apart from both.
     *
     * @param non-empty-list<SpeechPiece> $pieces
     * @param array<int, int> $discStart
     * @return non-empty-list<SpeechPiece>
     */
    private function absorbShort(array $pieces, array $discStart): array
    {
        $stuck = [];
        while (count($pieces) > 1) {
            $shortest = null;
            foreach ($pieces as $i => $piece) {
                $lines = $piece->last - $piece->first + 1;
                if ($lines < SpeechAligner::MIN_PIECE_LINES && !isset($stuck[$piece->first]) && ($shortest === null || $lines < $shortest[1])) {
                    $shortest = [$i, $lines];
                }
            }
            if ($shortest === null) {
                return $pieces;
            }
            $merged = $this->mergeIntoNeighbor($pieces, $shortest[0], $discStart);
            if ($merged === null) {
                $stuck[$pieces[$shortest[0]]->first] = true;
                continue;
            }
            $pieces = $merged;
        }

        return $pieces;
    }

    /**
     * The pieces with every two neighbors whose shifts lie within
     * {@see SpeechAligner::SAME_SHIFT_MS} of each other made one, unless a disc break lies between
     * them, because their searches on their own lines came back to one shift.
     *
     * @param non-empty-list<SpeechPiece> $pieces
     * @param list<int> $breaks
     * @return non-empty-list<SpeechPiece>
     */
    private function mergeAgreeing(array $pieces, array $breaks): array
    {
        $discStart = array_flip($breaks);
        $merged = [$pieces[0]];
        foreach (array_slice($pieces, 1) as $piece) {
            $k = count($merged) - 1;
            $before = $merged[$k];
            if (isset($discStart[$piece->first]) || abs($piece->offsetMs - $before->offsetMs) > SpeechAligner::SAME_SHIFT_MS) {
                $merged[] = $piece;
                continue;
            }
            $larger = $piece->last - $piece->first > $before->last - $before->first ? $piece : $before;
            $merged[$k] = $larger->withLines($before->first, $piece->last);
        }

        return $merged;
    }

    /**
     * The share of the windows of at least {@see SpeechAligner::SURE_WINDOW_LINES} lines inside
     * the video whose own best shift lies within {@see SpeechAligner::RIVAL_MS} of the piece that
     * holds the window's middle line. A subtitle of another video agrees by chance only, so
     * about one window in a few dozen, while a subtitle of this video agrees even where its windows
     * are not clear on their own.
     *
     * @param list<array{a: int, b: int, offsetMs: int, ratio: float, sure: bool, peaks: list<int>}> $windows
     * @param non-empty-list<SpeechPiece> $pieces
     * @param array{offsetMs: int, factor: float, ratio: float, score: float, standout: float} $whole
     */
    private function agreeShare(array $windows, array $pieces, array $whole, int $durationMs): float
    {
        $counted = 0;
        $agreeing = 0;
        foreach ($windows as $window) {
            if ($window['b'] - $window['a'] < SpeechAligner::SURE_WINDOW_LINES) {
                continue;
            }
            $from = $this->starts[$window['a']] * $whole['factor'] + $whole['offsetMs'];
            $to = $this->ends[$window['b']] * $whole['factor'] + $whole['offsetMs'];
            if ($to <= $from || min($to, $durationMs) - max($from, 0) < 0.5 * ($to - $from)) {
                continue;
            }
            $middle = intdiv($window['a'] + $window['b'], 2);
            foreach ($pieces as $piece) {
                if ($middle >= $piece->first && $middle <= $piece->last) {
                    $counted++;
                    $agreeing += abs($window['offsetMs'] - $piece->offsetMs) <= SpeechAligner::RIVAL_MS ? 1 : 0;
                    break;
                }
            }
        }

        return $counted === 0 ? 0.0 : $agreeing / $counted;
    }

    /**
     * The pieces with the piece at `$i` merged into the neighbor whose shift scores its lines
     * better, or null when it has no neighbor it may join, because it is the only piece or a disc
     * break separates it from both.
     *
     * @param non-empty-list<SpeechPiece> $pieces
     * @param array<int, int> $discStart
     * @return non-empty-list<SpeechPiece>|null
     */
    private function mergeIntoNeighbor(array $pieces, int $i, array $discStart): ?array
    {
        $piece = $pieces[$i];
        $options = [];
        if ($i > 0 && !isset($discStart[$piece->first])) {
            $options[$i - 1] = $this->piecesScore($piece->first, $piece->last, $pieces[$i - 1]);
        }
        if ($i + 1 < count($pieces) && !isset($discStart[$pieces[$i + 1]->first])) {
            $options[$i + 1] = $this->piecesScore($piece->first, $piece->last, $pieces[$i + 1]);
        }
        if ($options === []) {
            return null;
        }
        arsort($options);
        $into = (int) array_key_first($options);
        $neighbor = $pieces[$into];
        $pieces[$into] = $neighbor->withLines(min($neighbor->first, $piece->first), max($neighbor->last, $piece->last));
        array_splice($pieces, $i, 1);

        return $pieces === [] ? null : $pieces;
    }

    /** The coarse score of the lines `$a` to `$b` at a piece's change. */
    private function piecesScore(int $a, int $b, SpeechPiece $piece): float
    {
        $score = 0.0;
        $lag = intdiv($piece->offsetMs, SpeechSignals::COARSE_MS);
        for ($i = $a; $i <= $b; $i++) {
            $score += $this->signals->coarseSum((int) round($this->starts[$i] * $piece->factor / SpeechSignals::COARSE_MS), (int) round($this->ends[$i] * $piece->factor / SpeechSignals::COARSE_MS), $lag);
        }

        return $score;
    }

    /**
     * The pieces with each join set again by {@see join()} among the lines around it, which
     * scores the fine signal too and takes out the lines of a scene the video lacks. A join at a
     * disc break stays there. Each piece ends at the last line it scores, which the fine step and
     * the drift are measured on, and the second value gives, by the piece's place, the last line
     * it keeps, which {@see withLinesOverJoins()} hands it after those steps.
     *
     * @param non-empty-list<SpeechPiece> $pieces
     * @param list<int> $breaks
     * @return array{non-empty-list<SpeechPiece>, array<int, int>}
     */
    private function joined(array $pieces, array $breaks): array
    {
        $discStart = array_flip($breaks);
        $keptThrough = [];
        for ($p = 1, $n = count($pieces); $p < $n; $p++) {
            $before = $pieces[$p - 1];
            $after = $pieces[$p];
            if (isset($discStart[$after->first])) {
                continue;
            }
            $low = max($before->first, $after->first - SpeechAligner::JOIN_REACH_LINES);
            $high = min($after->last, $after->first + SpeechAligner::JOIN_REACH_LINES);
            [$lastOfBefore, $firstOfAfter, $lastKept] = $this->join($low, $high, $before, $after);
            $pieces[$p - 1] = $before->withLines($before->first, max($before->first, $lastOfBefore));
            $pieces[$p] = $after->withLines(min($after->last, max(0, $firstOfAfter)), $after->last);
            if ($lastKept > $pieces[$p - 1]->last) {
                $keptThrough[$p - 1] = $lastKept;
            }
        }

        return [array_values($pieces), $keptThrough];
    }

    /**
     * The pieces with the lines {@see join()} keeps over each join handed to the piece before it,
     * after the fine step and the drift, which are measured without them, because a line that
     * runs into the time the video lacks would move a short piece's best fine shift. A line is
     * handed over only while it starts, under the piece's change, before the first line of every
     * later piece, so the lines stay in order, and is otherwise left out with the lines after it.
     *
     * @param non-empty-list<SpeechPiece> $pieces
     * @param array<int, int> $keptThrough The last line each piece keeps, by its place.
     * @return non-empty-list<SpeechPiece>
     */
    private function withLinesOverJoins(array $pieces, array $keptThrough): array
    {
        return array_map(function (int $p, SpeechPiece $piece) use ($pieces, $keptThrough): SpeechPiece {
            $lastKept = $keptThrough[$p] ?? $piece->last;
            $earliest = INF;
            foreach (array_slice($pieces, $p + 1) as $later) {
                $earliest = min($earliest, $later->timeOf($this->starts[$later->first]));
            }
            $last = $piece->last;
            while ($last < $lastKept && $piece->timeOf($this->starts[$last + 1]) < $earliest) {
                $last++;
            }

            return $last === $piece->last ? $piece : $piece->withLines($piece->first, $last);
        }, array_keys($pieces), $pieces);
    }

    /**
     * Where one piece ends and the next begins among the lines `$low` to `$high`: the last line
     * of the first piece and the first line of the second.
     *
     * Each candidate first line of the second piece scores the lines before the join at the first
     * change, the lines from it at the second, and a bonus for the subtitle's pause before it,
     * because cuts and ad breaks fall between scenes. When the second piece moves earlier than the
     * first, the subtitle holds time the video lacks. The lines of the first piece that would run
     * past the second piece's first line then score for neither piece, and those of them that
     * {@see landsInTheLackingTime()} are taken out of both pieces: they belong to a scene the video
     * does not have, and kept they would come out of order. The others stay with the first piece.
     *
     * @return array{int, int, int} The last line of the first piece that scores, the first line of
     *     the second, and the last line the first piece keeps.
     */
    private function join(int $low, int $high, SpeechPiece $before, SpeechPiece $after): array
    {
        $sumBefore = [$low - 1 => 0.0];
        for ($i = $low; $i <= $high; $i++) {
            $sumBefore[$i] = $sumBefore[$i - 1] + $this->lineScore($i, $before);
        }
        $sumAfter = [$high + 1 => 0.0];
        for ($i = $high; $i >= $low; $i--) {
            $sumAfter[$i] = $sumAfter[$i + 1] + $this->lineScore($i, $after);
        }

        $best = [$low, $low + 1, $low];
        $bestScore = -INF;
        for ($j = $low + 1; $j <= $high; $j++) {
            // A line that runs past the second piece's first line runs into the time the video
            // lacks, so it scores for neither piece, and it is kept unless it lies in that time.
            $scored = $j - 1;
            $limit = $after->timeOf($this->starts[$j]);
            while ($scored >= $low && $before->timeOf($this->ends[$scored]) > $limit) {
                $scored--;
            }
            $lacking = $before->timeOf($this->starts[$j]) - $limit;
            $lastKept = $scored;
            while ($lastKept + 1 < $j && !$this->landsInTheLackingTime($lastKept + 1, $before, $limit, $lacking)) {
                $lastKept++;
            }
            $pause = max(0, $this->starts[$j] - $this->ends[$j - 1]);
            $score = ($scored >= $low ? $sumBefore[$scored] : 0.0) + $sumAfter[$j] + SpeechAligner::PAUSE_WEIGHT * log(1 + $pause / 2000);
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = [max($scored, $low - 1), $j, max($lastKept, $low - 1)];
            }
        }

        return $best;
    }

    /**
     * Whether a line of the first piece of a join belongs to the time the video lacks, where the
     * second piece starts at `$limit` and moves `$lacking` milliseconds earlier than the first.
     * Such a line runs past `$limit` under the first piece's change, and either starts there or
     * later, so it would come out of order, or is no longer than the time the video lacks, so it
     * can lie wholly in a scene the video does not have. A longer line that starts before `$limit`
     * holds speech the video has, and keeps its place, because two pieces a second apart are no
     * missing scene, and the line that runs on over the join ends where the next piece starts.
     */
    private function landsInTheLackingTime(int $line, SpeechPiece $before, float $limit, float $lacking): bool
    {
        $start = $before->timeOf($this->starts[$line]);
        $end = $before->timeOf($this->ends[$line]);

        return $end > $limit && ($start >= $limit || $end - $start <= $lacking);
    }

    /**
     * A piece's shift set to the hundredth of a second with the fine signal, within `$windowMs`
     * of the shift given, scoring the first {@see SpeechAligner::FINE_SPAN_MS} of each line.
     */
    private function fineShift(int $a, int $b, float $factor, int $offsetMs, int $windowMs): int
    {
        [$starts, $ends] = $this->fineSpans($a, $b, $factor);
        $center = intdiv($offsetMs, SpeechSignals::FRAME_MS);
        $reach = intdiv($windowMs, SpeechSignals::FRAME_MS);

        return self::judge($this->signals->fineScores($starts, $ends, $center - $reach, $center + $reach), SpeechSignals::FRAME_MS)['offsetMs'];
    }

    /**
     * A piece given a drift of its own when its stretches line up along one: the fine shift of
     * each stretch of {@see SpeechAligner::DRIFT_STRETCH_MS}, a line through them that ignores
     * outliers, snapped to 1001/1000 when it is within a tenth of that, kept when it raises the
     * fine score by more than 1% and moves a line by at least 200 milliseconds.
     */
    private function drift(SpeechPiece $piece): SpeechPiece
    {
        $points = [];
        foreach ($this->stretches($piece->first, $piece->last) as [$a, $b]) {
            $points[] = [($this->starts[$a] + $this->ends[$b]) / 2 * $piece->factor, (float) $this->fineShift($a, $b, $piece->factor, $piece->offsetMs, 3_000)];
        }
        $fit = self::robustLine($points);
        if ($fit === null) {
            return $piece;
        }
        [$slope, $intercept] = $fit;
        $change = abs($slope) * ($points[count($points) - 1][0] - $points[0][0]);
        $close = 0;
        foreach ($points as [$x, $y]) {
            $close += abs($y - ($intercept + $slope * $x)) <= SpeechAligner::DRIFT_FIT_MS ? 1 : 0;
        }
        // A drift no stretch shows clearly is a chance slope, and it would move a subtitle that
        // is right, so it must move the piece's ends apart, fit most stretches, and score better.
        if ($change < SpeechAligner::MIN_DRIFT_MS || $close < 0.75 * count($points)) {
            return $piece;
        }
        $factor = self::snapFactor($piece->factor, $piece->factor * (1 + $slope));
        $offset = $this->fineShift($piece->first, $piece->last, $factor, (int) round($intercept), 1_000);
        $before = $this->fineScore($piece->first, $piece->last, $piece->factor, $piece->offsetMs);
        $after = $this->fineScore($piece->first, $piece->last, $factor, $offset);
        if ($after <= $before + SpeechAligner::DRIFT_GAIN * abs($before)) {
            return $piece;
        }

        return $piece->withChange($factor, $offset);
    }

    /**
     * Whether the whole file's best change stands at least {@see SpeechAligner::STANDOUT} spreads
     * above the scores of the shifts far from it, and at least one window of
     * {@see SpeechAligner::SURE_WINDOW_LINES} lines finds its own best shift within
     * {@see SpeechAligner::STANDOUT_AGREE_MS} of it. Another video's subtitle stands at most about
     * four spreads above chance where a window agrees with it, because its best is the largest of
     * many chance scores. No window may need a place of its own, as {@see needsItsOwnPlace()}
     * says, because the whole file's change is then right for some stretches only, as in a
     * subtitle with ad breaks or a recut video, whose pieces the search found too unsure to take.
     * For the same reason the pieces the search found must place at least
     * {@see SpeechAligner::STANDOUT_PIECES_SHARE} of the spoken lines within
     * {@see SpeechAligner::STANDOUT_AGREE_MS} of the change, because pieces that put most lines
     * somewhere else, though none of them was sure enough to take, say that one shift does not
     * fit the whole file.
     *
     * @param array{offsetMs: int, factor: float, ratio: float, score: float, standout: float} $whole
     * @param list<array{a: int, b: int, offsetMs: int, ratio: float, sure: bool, peaks: list<int>}> $windows
     * @param list<SpeechPiece> $pieces
     */
    private function standsOut(array $whole, array $windows, array $pieces): bool
    {
        if ($whole['standout'] < SpeechAligner::STANDOUT) {
            return false;
        }
        $agreeing = 0;
        foreach ($pieces as $piece) {
            if (abs($piece->offsetMs - $whole['offsetMs']) <= SpeechAligner::STANDOUT_AGREE_MS) {
                $agreeing += $piece->last - $piece->first + 1;
            }
        }
        if ($agreeing < SpeechAligner::STANDOUT_PIECES_SHARE * count($this->starts)) {
            return false;
        }
        $agrees = false;
        foreach ($windows as $window) {
            if ($window['b'] - $window['a'] < SpeechAligner::SURE_WINDOW_LINES) {
                continue;
            }
            if (abs($window['offsetMs'] - $whole['offsetMs']) <= SpeechAligner::STANDOUT_AGREE_MS) {
                $agrees = true;
            } elseif ($this->needsItsOwnPlace($window, $whole)) {
                return false;
            }
        }

        return $agrees;
    }

    /**
     * Whether a window that disagrees with the whole file's change needs a place of its own: most
     * of its lines start inside the video under that change, its own best shift beats the
     * runner-up by {@see SpeechAligner::OWN_PLACE_RATIO}, the whole file's change scores its lines
     * less than {@see SpeechAligner::OWN_PLACE_FIT} spreads above the scores of the shifts far
     * from it, which is where chance puts them, unless the window is sure of its own best shift,
     * and its own best shift stands at least {@see SpeechAligner::OWN_PLACE_GAP} spreads higher
     * above chance than that. A window of lines the speech fits nowhere, as the lyrics of a
     * closing song, beats no runner-up, a window of loosely timed lines over sparse speech finds
     * its own best barely higher than the whole file's change, and the lines a change puts before
     * the start of the video are taken out rather than placed wrong.
     *
     * @param array{a: int, b: int, offsetMs: int, ratio: float, sure: bool, peaks: list<int>} $window
     * @param array{offsetMs: int, factor: float, ratio: float, score: float, standout: float} $whole
     */
    private function needsItsOwnPlace(array $window, array $whole): bool
    {
        if ($window['ratio'] < SpeechAligner::OWN_PLACE_RATIO) {
            return false;
        }
        $durationMs = $this->signals->durationMs();
        $inside = 0;
        for ($i = $window['a']; $i <= $window['b']; $i++) {
            $at = $this->starts[$i] * $whole['factor'] + $whole['offsetMs'];
            $inside += $at >= 0 && $at <= $durationMs ? 1 : 0;
        }
        if ($inside * 2 < $window['b'] - $window['a'] + 1) {
            return false;
        }
        $unit = SpeechSignals::COARSE_MS;
        $reach = intdiv(SpeechAligner::MAX_SHIFT_MS, $unit);
        $center = intdiv($whole['offsetMs'], $unit);
        $fit = self::spreadsAboveChance($this->scores($window['a'], $window['b'], $whole['factor'], $center - $reach, $center + $reach), $center);
        if ($fit >= SpeechAligner::OWN_PLACE_FIT && !$window['sure']) {
            return false;
        }
        $own = intdiv($window['offsetMs'], $unit);
        $found = self::judge($this->scores($window['a'], $window['b'], $whole['factor'], $own - $reach, $own + $reach), $unit);

        return $found['standout'] - $fit >= SpeechAligner::OWN_PLACE_GAP;
    }

    /**
     * How many spreads the score at one lag stands above the mean of the scores more than
     * {@see SpeechAligner::CHANCE_MS} from it, as {@see judge()} measures the best's standout.
     *
     * @param array<int, float> $scores Keyed by the lag in coarse units.
     */
    private static function spreadsAboveChance(array $scores, int $lag): float
    {
        $chance = intdiv(SpeechAligner::CHANCE_MS, SpeechSignals::COARSE_MS);
        $far = array_values(array_filter($scores, static fn(int $other): bool => abs($other - $lag) > $chance, ARRAY_FILTER_USE_KEY));
        if (count($far) < 2) {
            return 0.0;
        }
        $mean = array_sum($far) / count($far);
        $spread = sqrt(max(0.0, array_sum(array_map(static fn(float $score): float => ($score - $mean) ** 2, $far)) / count($far)));

        return $spread <= 1e-9 ? 0.0 : (($scores[$lag] ?? $mean) - $mean) / $spread;
    }

    /**
     * Whether the whole file's best shift is no change, within the window of no change
     * at no speed change and with at least {@see SpeechAligner::UNCHANGED_RATIO}. Another video's
     * subtitle lands its best shift that near no change too rarely to be taken for a right one.
     *
     * @param array{offsetMs: int, factor: float, ratio: float} $whole
     */
    private function bestIsNoChange(array $whole): bool
    {
        return $whole['factor'] === 1.0
            && abs($whole['offsetMs']) <= $this->unchangedMs
            && $whole['ratio'] >= SpeechAligner::UNCHANGED_RATIO;
    }

    /**
     * Whether the answer is one piece at no speed change that moves the lines by at most
     * the window of no change, {@see SpeechAligner::UNCHANGED_MS} or a check's narrower one, which is within the error of the speech signal, because
     * the fine step puts a line on the onset of the speech, and a right subtitle shows a line a
     * little before it.
     *
     * @param non-empty-list<SpeechPiece> $pieces
     */
    private function isNearlyNoChange(array $pieces): bool
    {
        return count($pieces) === 1
            && $pieces[0]->factor === 1.0
            && abs($pieces[0]->offsetMs) <= $this->unchangedMs;
    }

    /**
     * The pieces without the lines a piece puts wholly before the start of the video or after its
     * end, which the video does not hold, as when the subtitle is for a whole film and the video
     * one part of it.
     *
     * @param non-empty-list<SpeechPiece> $pieces
     * @return non-empty-list<SpeechPiece>
     */
    private function trimOutside(array $pieces, int $durationMs): array
    {
        $kept = [];
        foreach ($pieces as $piece) {
            $first = $piece->first;
            $last = $piece->last;
            while ($first < $last && $piece->timeOf($this->ends[$first]) <= 0) {
                $first++;
            }
            while ($last > $first && $piece->timeOf($this->starts[$last]) >= $durationMs) {
                $last--;
            }
            $kept[] = $piece->withLines($first, $last);
        }

        return $kept;
    }

    /**
     * The pieces, which count spoken lines, as parts that count the lines of the cue list. A line
     * that is no spoken line belongs to the part of the next spoken line, and to the part before
     * it after the last one, except where spoken lines between two parts were taken out, which
     * takes out every line between them too. When every line's start is known, such a line, a sign
     * or a song shown beside the dialogue, belongs instead to the part of the spoken line nearest
     * it in time, and is taken out only when the spoken lines on both sides of it in time are,
     * because an ASS subtitle lists its signs apart from its dialogue, and the next spoken line in
     * the file can be minutes away from the sign.
     *
     * @param non-empty-list<SpeechPiece> $pieces
     * @return array{list<SubtitleSyncPart>, list<float>} The parts, and each part's ratio.
     */
    private function parts(array $pieces, int $lineCount): array
    {
        // Each spoken line's piece in the order of the cue list, which differs from the order
        // the lines were searched in when the subtitle lists them out of order.
        $pieceAt = [];
        foreach ($pieces as $p => $piece) {
            for ($i = $piece->first; $i <= $piece->last; $i++) {
                $pieceAt[$this->positions[$i]] = $p;
            }
        }
        $spokenAt = array_flip($this->positions);
        ksort($spokenAt);
        $spokenPositions = array_keys($spokenAt);

        // A cue that is no spoken line goes with the next spoken line, or with the last one
        // after it, and is taken out with a spoken line taken out on either side of it.
        $owner = array_fill(0, $lineCount, null);
        $previous = null;
        $next = 0;
        for ($position = 0; $position < $lineCount; $position++) {
            if (isset($spokenAt[$position])) {
                $owner[$position] = isset($pieceAt[$position]) ? $pieces[$pieceAt[$position]] : null;
                $previous = $position;
                $next++;
                continue;
            }
            $after = $spokenPositions[$next] ?? null;
            if ($previous !== null && !isset($pieceAt[$previous])) {
                continue;
            }
            $owner[$position] = $after === null ? $owner[$previous ?? 0] : (isset($pieceAt[$after]) ? $pieces[$pieceAt[$after]] : null);
        }
        if ($this->lineStartsMs !== []) {
            $owner = $this->ownersByTime($owner, $pieces, $pieceAt, $spokenAt);
        }

        // Each piece hands over the lines it owns in the order of the file, numbered from 1,
        // and a piece that owns every line is the one part of the whole file.
        $lines = [];
        foreach ($owner as $position => $piece) {
            if ($piece !== null) {
                $lines[spl_object_id($piece)][] = $position + 1;
            }
        }
        $parts = [];
        $ratios = [];
        foreach ($pieces as $piece) {
            $own = $lines[spl_object_id($piece)] ?? [];
            if ($own === []) {
                continue;
            }
            $parts[] = count($own) === $lineCount
                ? SubtitleSyncPart::everyLine($piece->factor, $piece->offsetMs)
                : new SubtitleSyncPart($own, $piece->factor, $piece->offsetMs);
            $ratios[] = round($piece->ratio, 2);
        }

        return [$parts, $ratios];
    }

    /**
     * `$owner` with each line that is no spoken line given the piece of the spoken line nearest it
     * in time, or of the other spoken line beside it in time when the nearest one is taken out, and
     * no piece when both are taken out.
     *
     * @param array<int, SpeechPiece|null> $owner Each line's piece by its position, or null for a line taken out.
     * @param non-empty-list<SpeechPiece> $pieces
     * @param array<int, int> $pieceAt Each spoken line's piece by its position.
     * @param array<int, int> $spokenAt The spoken lines' positions, as keys.
     * @return array<int, SpeechPiece|null>
     */
    private function ownersByTime(array $owner, array $pieces, array $pieceAt, array $spokenAt): array
    {
        $spoken = [];
        foreach (array_keys($spokenAt) as $position) {
            $spoken[] = [$this->lineStartsMs[$position] ?? 0, $position];
        }
        sort($spoken);
        $count = count($spoken);
        foreach (array_keys($owner) as $position) {
            if (isset($spokenAt[$position]) || $count === 0) {
                continue;
            }
            $at = $this->lineStartsMs[$position] ?? 0;
            // The first spoken line that starts after this line, so the one before it starts at or before it.
            $low = 0;
            $high = $count;
            while ($low < $high) {
                $mid = intdiv($low + $high, 2);
                if ($spoken[$mid][0] <= $at) {
                    $low = $mid + 1;
                } else {
                    $high = $mid;
                }
            }
            $sides = [];
            foreach ([$low - 1, $low] as $side) {
                if ($side >= 0 && $side < $count && isset($pieceAt[$spoken[$side][1]])) {
                    $sides[] = [abs($spoken[$side][0] - $at), $pieceAt[$spoken[$side][1]]];
                }
            }
            if ($sides === []) {
                $owner[$position] = null;
                continue;
            }
            usort($sides, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
            $owner[$position] = $pieces[$sides[0][1]];
        }

        return $owner;
    }

    /**
     * The best coarse shift of the lines `$a` to `$b` at a factor, between the lags `$low` and
     * `$high` in coarse units, with its score, its ratio, and the median score of the lags.
     *
     * @return array{offsetMs: int, ratio: float, score: float, median: float, standout: float}
     */
    private function search(int $a, int $b, float $factor, int $low, int $high): array
    {
        return self::judge($this->scores($a, $b, $factor, $low, $high), SpeechSignals::COARSE_MS);
    }

    /**
     * The coarse score of the lines `$a` to `$b` at a factor at every `$step`-th lag from `$low`
     * to `$high`.
     *
     * @param positive-int $step
     * @return array<int, float>
     */
    private function scores(int $a, int $b, float $factor, int $low, int $high, int $step = 1): array
    {
        $starts = [];
        $ends = [];
        for ($i = $a; $i <= $b; $i++) {
            $starts[] = (int) round($this->starts[$i] * $factor / SpeechSignals::COARSE_MS);
            $ends[] = (int) round($this->ends[$i] * $factor / SpeechSignals::COARSE_MS);
        }

        return $this->signals->coarseScores($starts, $ends, $low, $high, $step);
    }

    /**
     * The best lag of a list of scores in milliseconds, its score, the ratio of the best score
     * less the median over the best score at least {@see SpeechAligner::RIVAL_MS} away less the
     * median, and the standout, how many spreads the best score stands above the mean of the
     * scores more than {@see SpeechAligner::CHANCE_MS} from it.
     *
     * @param array<int, float> $scores Keyed by the lag in units of `$unitMs`.
     * @return array{offsetMs: int, ratio: float, score: float, median: float, standout: float}
     */
    private static function judge(array $scores, int $unitMs): array
    {
        arsort($scores);
        $best = (int) array_key_first($scores);
        $top = $scores[$best];
        $values = array_values($scores);
        $median = $values[intdiv(count($values), 2)];
        $far = intdiv(SpeechAligner::RIVAL_MS, $unitMs);
        $rival = null;
        foreach ($scores as $lag => $score) {
            if (abs($lag - $best) > $far) {
                $rival = $score;
                break;
            }
        }
        $ratio = $rival === null || $rival - $median <= 1e-9 ? SpeechAligner::RATIO_CAP : min(SpeechAligner::RATIO_CAP, ($top - $median) / ($rival - $median));

        // How far the best stands above the scores of the lags far from it, in their own spread,
        // which chance alone keeps low however broad the best's own peak is.
        $chance = intdiv(SpeechAligner::CHANCE_MS, $unitMs);
        $sum = 0.0;
        $squares = 0.0;
        $count = 0;
        foreach ($scores as $lag => $score) {
            if (abs($lag - $best) > $chance) {
                $sum += $score;
                $squares += $score * $score;
                $count++;
            }
        }
        $standout = 0.0;
        if ($count > 1) {
            $mean = $sum / $count;
            $spread = sqrt(max(0.0, $squares / $count - $mean * $mean));
            $standout = $spread <= 1e-9 ? SpeechAligner::RATIO_CAP : min(SpeechAligner::RATIO_CAP, ($top - $mean) / $spread);
        }

        return ['offsetMs' => $best * $unitMs, 'ratio' => $ratio, 'score' => $top, 'median' => $median, 'standout' => $standout];
    }

    /**
     * The lags of the highest {@see SpeechAligner::WINDOW_PEAKS} peaks of a list of scores, each
     * more than {@see SpeechAligner::RIVAL_MS} from the others and standing at least half as far
     * over the median as the best.
     *
     * @param array<int, float> $scores Keyed by the lag in coarse units.
     * @return list<int>
     */
    private static function peaks(array $scores): array
    {
        arsort($scores);
        $values = array_values($scores);
        $median = $values[intdiv(count($values), 2)];
        $far = intdiv(SpeechAligner::RIVAL_MS, SpeechSignals::COARSE_MS);
        $peaks = [];
        $top = null;
        foreach ($scores as $lag => $score) {
            $top ??= $score;
            if ($score - $median < 0.5 * ($top - $median)) {
                break;
            }
            foreach ($peaks as $peak) {
                if (abs($lag - $peak) <= $far) {
                    continue 2;
                }
            }
            $peaks[] = (int) $lag;
            if (count($peaks) === SpeechAligner::WINDOW_PEAKS) {
                break;
            }
        }

        return $peaks;
    }

    /**
     * The lags with no two closer than `$apart`, the first of each close group kept.
     *
     * @param list<int> $lags
     * @return non-empty-list<int>
     */
    private static function distinct(array $lags, int $apart): array
    {
        $kept = [$lags[0] ?? 0];
        foreach ($lags as $lag) {
            foreach ($kept as $have) {
                if (abs($lag - $have) <= $apart) {
                    continue 2;
                }
            }
            $kept[] = $lag;
        }

        return $kept;
    }

    /**
     * The score a join gives one line at a piece's change: its fine signal and ten times its
     * coarse signal, so the two count alike at their two resolutions.
     */
    private function lineScore(int $i, SpeechPiece $piece): float
    {
        $factor = $piece->factor;
        $fineStart = (int) round($this->starts[$i] * $factor / SpeechSignals::FRAME_MS);
        $fineEnd = (int) round($this->ends[$i] * $factor / SpeechSignals::FRAME_MS);
        $coarseStart = (int) round($this->starts[$i] * $factor / SpeechSignals::COARSE_MS);
        $coarseEnd = (int) round($this->ends[$i] * $factor / SpeechSignals::COARSE_MS);

        return $this->signals->fineSum($fineStart, $fineEnd, intdiv($piece->offsetMs, SpeechSignals::FRAME_MS))
            + SpeechSignals::COARSE_FRAMES * $this->signals->coarseSum($coarseStart, $coarseEnd, intdiv($piece->offsetMs, SpeechSignals::COARSE_MS));
    }

    /** The fine score of the lines `$a` to `$b` at one change. */
    private function fineScore(int $a, int $b, float $factor, int $offsetMs): float
    {
        [$starts, $ends] = $this->fineSpans($a, $b, $factor);
        $lag = intdiv($offsetMs, SpeechSignals::FRAME_MS);

        return $this->signals->fineScores($starts, $ends, $lag, $lag)[$lag];
    }

    /**
     * The first {@see SpeechAligner::FINE_SPAN_MS} of each of the lines `$a` to `$b` at a factor, in frames.
     *
     * @return array{list<int>, list<int>}
     */
    private function fineSpans(int $a, int $b, float $factor): array
    {
        $span = intdiv(SpeechAligner::FINE_SPAN_MS, SpeechSignals::FRAME_MS);
        $starts = [];
        $ends = [];
        for ($i = $a; $i <= $b; $i++) {
            $start = (int) round($this->starts[$i] * $factor / SpeechSignals::FRAME_MS);
            $starts[] = $start;
            $ends[] = min((int) round($this->ends[$i] * $factor / SpeechSignals::FRAME_MS), $start + $span);
        }

        return [$starts, $ends];
    }

    /**
     * The lines `$a` to `$b` in stretches of {@see SpeechAligner::DRIFT_STRETCH_MS}, keeping the
     * stretches of more than 25 lines, because a shorter stretch places its shift too loosely to
     * fit a drift by.
     *
     * @return list<array{int, int}>
     */
    private function stretches(int $a, int $b): array
    {
        // A film's stretches are five minutes long, and an episode's a sixth of it down to two
        // minutes, so a short episode still has the four stretches a drift is fitted through.
        $length = (int) min(SpeechAligner::DRIFT_STRETCH_MS, max(SpeechAligner::MIN_DRIFT_STRETCH_MS, ($this->starts[$b] - $this->starts[$a]) / 6));
        $stretches = [];
        while ($a <= $b) {
            $end = $a;
            while ($end + 1 <= $b && $this->starts[$end + 1] - $this->starts[$a] < $length) {
                $end++;
            }
            if ($end - $a >= SpeechAligner::MIN_DRIFT_STRETCH_LINES) {
                $stretches[] = [$a, $end];
            }
            $a = $end + 1;
        }

        return $stretches;
    }

    /**
     * A line through points that ignores outliers: the median of the slopes between every two
     * points at least a minute apart, and the median of what each point leaves over that slope.
     * Null with fewer than four points.
     *
     * @param list<array{float, float}> $points
     * @return array{float, float}|null
     */
    private static function robustLine(array $points): ?array
    {
        $count = count($points);
        if ($count < 4) {
            return null;
        }
        $slopes = [];
        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j < $count; $j++) {
                if ($points[$j][0] - $points[$i][0] > 60_000) {
                    $slopes[] = ($points[$j][1] - $points[$i][1]) / ($points[$j][0] - $points[$i][0]);
                }
            }
        }
        if ($slopes === []) {
            return null;
        }
        sort($slopes);
        $slope = $slopes[intdiv(count($slopes), 2)];
        $rests = [];
        foreach ($points as [$x, $y]) {
            $rests[] = $y - $slope * $x;
        }
        sort($rests);

        return [$slope, $rests[intdiv($count, 2)]];
    }

    /**
     * A factor snapped to the speed 1001/1000 or 1000/1001 from `$base`, or from any speed
     * {@see SpeechAligner::speedsFor()} tries, when it lies within a tenth of that step, because
     * a piece's base may itself be a drift that missed the step.
     */
    private static function snapFactor(float $base, float $factor): float
    {
        $nominals = [$base];
        foreach (SpeechAligner::speedsFor() as $speed) {
            $nominals[] = $speed->factor(1.0);
        }
        foreach ($nominals as $nominal) {
            foreach ([1001 / 1000, 1000 / 1001] as $known) {
                if (abs($factor / $nominal - $known) < 0.00015) {
                    return $nominal * $known;
                }
            }
        }

        return $factor;
    }
}
