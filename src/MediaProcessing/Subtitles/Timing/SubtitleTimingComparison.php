<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Timing;

use App\Config\SettingsRegistry;

/**
 * Finds the Basic Sync offset and speed that line one subtitle up with a second one, the reference,
 * and says how sure it is. The reference is a text track inside the subtitle's video, or the same
 * subtitle as it was before a sync, and never another subtitle file beside the video.
 *
 * Both subtitles are lists of spoken lines from {@see DialogueCues}. The comparison tries each
 * speed of {@see SPEEDS} and, for each, the offsets within {@see MAX_OFFSET_MS}, and keeps the
 * change under which the most lines of the subtitle land on a line of the other one. It pairs
 * lines in two ways, and the first that is sure wins:
 *
 * 1. By text, for two subtitles in one language. A line pairs with a line of the same text whose
 *    start and end both come within {@see TOLERANCE_MS}, which is how Edit Tracks' dialogue check
 *    pairs two tracks.
 * 2. By timing, for two subtitles in different languages, whose lines still start and stop when
 *    the same person speaks. Each start pairs with one start of the other subtitle within the
 *    tolerance, and each end with one end, and a change scores the starts and ends it pairs.
 *
 * Lines one subtitle has and the other lacks, such as added credits, a song, or a line the other
 * leaves out, pair with nothing and cost nothing, so they never pull the answer away. Offsets are
 * found by a vote: every pair of lines that could be the same line votes for the offset between
 * them, and the offsets with the most votes are then scored exactly and refined to the median of
 * their paired lines' differences.
 *
 * The answer is only shown when it is sure: at least {@see MIN_AGREEING} lines and
 * {@see MIN_COVERAGE} of the shorter subtitle's lines agree, and the change scores at least
 * {@see MIN_MARGIN} times the best change that moves the lines elsewhere by more than
 * {@see RIVAL_DISTANCE_MS}. Two subtitles in different languages whose lines are split
 * differently meet that less often, so the comparison says nothing about them rather than guess.
 */
final class SubtitleTimingComparison
{
    /** How far apart two paired lines may start or end, the tolerance of Edit Tracks' dialogue check. */
    public const int TOLERANCE_MS = SettingsRegistry::TRACK_ISSUE_TIMING_TOLERANCE_MS;

    /**
     * The largest offset tried, and the largest an answer may hold. A subtitle made for a cut with
     * a longer opening is minutes off and one offset still mends it, while a subtitle further off
     * than ten minutes was made for another cut, which no single offset mends. The vote's work
     * grows with the window, and at ten minutes a comparison of two real subtitles of a film takes
     * under a second.
     */
    public const int MAX_OFFSET_MS = 600_000;

    /** The fewest agreeing lines that make an answer, so a short subtitle is never matched by chance. */
    public const int MIN_AGREEING = 20;

    /** The smallest share of the shorter subtitle's lines that must agree. */
    public const float MIN_COVERAGE = 0.3;

    /** How many times the best other change the answer must score. */
    public const float MIN_MARGIN = 2.0;

    /** Two changes that move a line by more than this, at the first or the last line, are different answers. */
    public const int RIVAL_DISTANCE_MS = 2_000;

    /** The Basic Sync speeds tried, No Change first, which wins a tie. */
    public const array SPEEDS = [
        SubtitleSpeed::None,
        SubtitleSpeed::FilmToPal,
        SubtitleSpeed::PalToFilm,
        SubtitleSpeed::FilmToCinema,
        SubtitleSpeed::CinemaToFilm,
        SubtitleSpeed::CinemaToPal,
        SubtitleSpeed::PalToCinema,
    ];

    /** The share of the best score a change of the speed read from the slope must keep to replace it. */
    private const float SNAPPED_SHARE = 0.9;

    /** The width of one vote's offset bin. */
    private const int BIN_MS = 100;

    /** The gap within which two events of one text are one line, as a sign drawn frame by frame is. */
    private const int JOINED_GAP_MS = 50;

    /** The best offsets of each speed that are scored exactly. */
    private const int PEAKS = 3;

    /** A text said more often than this in either subtitle, such as "Yes.", casts no vote, because its pairs are mostly wrong. */
    private const int REPEATED_TEXT = 4;

    /** @var list<array{int, int, string}> The subtitle's lines as start, end, and text key, in start order. */
    private readonly array $subject;

    /** @var list<array{int, int, string}> The other subtitle's lines, in start order. */
    private readonly array $reference;

    /** @var list<int> */
    private readonly array $subjectStarts;

    /** @var list<int> */
    private readonly array $subjectEnds;

    /** @var list<int> */
    private readonly array $referenceStarts;

    /** @var list<int> */
    private readonly array $referenceEnds;

    /** @var array<string, array{starts: list<int>, ends: list<int>}> The other subtitle's lines of each text, in start order. */
    private readonly array $referenceByText;

    /** @var array<string, list<int>> The starts of the subtitle's lines of each text. */
    private readonly array $subjectByText;

    /**
     * @param list<array{start: int, end: int, text: string}> $subject the subtitle to line up
     * @param list<array{start: int, end: int, text: string}> $reference the subtitle it is lined up with
     */
    public function __construct(array $subject, array $reference)
    {
        $this->subject = self::sorted($subject);
        $this->reference = self::sorted($reference);
        $this->subjectStarts = array_column($this->subject, 0);
        $subjectEnds = array_column($this->subject, 1);
        sort($subjectEnds);
        $this->subjectEnds = $subjectEnds;
        $this->referenceStarts = array_column($this->reference, 0);
        $referenceEnds = array_column($this->reference, 1);
        sort($referenceEnds);
        $this->referenceEnds = $referenceEnds;

        $byText = [];
        foreach ($this->reference as [$start, $end, $text]) {
            if ($text !== '') {
                $byText[$text]['starts'][] = $start;
                $byText[$text]['ends'][] = $end;
            }
        }
        $this->referenceByText = $byText;
        $subjectByText = [];
        foreach ($this->subject as [$start, , $text]) {
            if ($text !== '') {
                $subjectByText[$text][] = $start;
            }
        }
        $this->subjectByText = $subjectByText;
    }

    /**
     * Lines the subtitle up with the other one, as the class says.
     *
     * @param list<array{start: int, end: int, text: string}> $subject
     * @param list<array{start: int, end: int, text: string}> $reference
     */
    public static function compare(array $subject, array $reference): SubtitleTimingMatch
    {
        return (new self($subject, $reference))->best();
    }

    /** The answer for the two subtitles this comparison holds. */
    public function best(): SubtitleTimingMatch
    {
        $subjectLines = count($this->subject);
        $referenceLines = count($this->reference);
        if (min($subjectLines, $referenceLines) < self::MIN_AGREEING) {
            return SubtitleTimingMatch::tooFewLines($subjectLines, $referenceLines);
        }

        $byText = $this->decide(SubtitleTimingMethod::Text, $this->candidates(SubtitleTimingMethod::Text));
        if ($byText !== null && $byText->found) {
            return $byText;
        }
        $byTiming = $this->decide(SubtitleTimingMethod::Timing, $this->candidates(SubtitleTimingMethod::Timing));
        if ($byTiming === null) {
            return $byText ?? new SubtitleTimingMatch(false, SubtitleTimingMethod::Timing, 0, SubtitleSpeed::None, 0, $subjectLines, $referenceLines, 0.0);
        }

        return $byText !== null && !$byTiming->found && $byText->confidence > $byTiming->confidence ? $byText : $byTiming;
    }

    /**
     * How well one change lines the subtitle up: how many of its lines agree, the score the
     * comparison ranks changes by, and each agreeing line's start beside its partner's. By text
     * the score is the agreeing lines; by timing it is the paired starts and the paired ends
     * together.
     *
     * @return array{agreeing: int, score: int, pairs: list<array{int, int}>}
     */
    public function score(SubtitleSpeed $speed, int $offsetMs, SubtitleTimingMethod $method): array
    {
        $factor = $speed->factor(1.0);
        if ($method === SubtitleTimingMethod::Timing) {
            $pairs = [];
            foreach (self::paired(self::mapped($this->subjectStarts, $factor, $offsetMs), $this->referenceStarts) as [$i, $j]) {
                $pairs[] = [$this->subjectStarts[$i], $this->referenceStarts[$j]];
            }
            $ends = self::paired(self::mapped($this->subjectEnds, $factor, $offsetMs), $this->referenceEnds);

            return ['agreeing' => count($pairs), 'score' => count($pairs) + count($ends), 'pairs' => $pairs];
        }

        $used = [];
        $pairs = [];
        foreach ($this->subject as [$start, $end, $text]) {
            $group = $this->referenceByText[$text] ?? null;
            if ($group === null) {
                continue;
            }
            $mappedStart = (int) round($start * $factor) + $offsetMs;
            $mappedEnd = (int) round($end * $factor) + $offsetMs;
            $count = count($group['starts']);
            $best = null;
            $bestDistance = 0;
            for ($k = self::lowerBound($group['starts'], $mappedStart - self::TOLERANCE_MS); $k < $count && $group['starts'][$k] <= $mappedStart + self::TOLERANCE_MS; $k++) {
                if (isset($used[$text][$k]) || abs($group['ends'][$k] - $mappedEnd) > self::TOLERANCE_MS) {
                    continue;
                }
                $distance = abs($group['starts'][$k] - $mappedStart);
                if ($best === null || $distance < $bestDistance) {
                    $best = $k;
                    $bestDistance = $distance;
                }
            }
            if ($best !== null) {
                $used[$text][$best] = true;
                $pairs[] = [$start, $group['starts'][$best]];
            }
        }

        return ['agreeing' => count($pairs), 'score' => count($pairs), 'pairs' => $pairs];
    }

    /**
     * The changes worth scoring exactly: for each speed, the offsets with the most votes, each
     * refined to the median difference of its paired lines.
     *
     * @return list<array{speed: SubtitleSpeed, offset: int, agreeing: int, score: int, pairs: list<array{int, int}>}>
     */
    private function candidates(SubtitleTimingMethod $method): array
    {
        $candidates = [];
        foreach (self::SPEEDS as $speed) {
            $votes = $method === SubtitleTimingMethod::Text ? $this->textVotes($speed->factor(1.0)) : $this->timingVotes($speed->factor(1.0));
            foreach (self::peaks($votes) as $offset) {
                $candidates[] = $this->refined($speed, $offset, $method);
            }
        }

        return $candidates;
    }

    /**
     * Votes for offsets from pairs of lines with the same text, by offset bin.
     *
     * @return array<int, int>
     */
    private function textVotes(float $factor): array
    {
        $votes = [];
        foreach ($this->subjectByText as $text => $starts) {
            $group = $this->referenceByText[$text] ?? null;
            if ($group === null || count($starts) > self::REPEATED_TEXT || count($group['starts']) > self::REPEATED_TEXT) {
                continue;
            }
            foreach ($starts as $start) {
                $mapped = (int) round($start * $factor);
                foreach ($group['starts'] as $referenceStart) {
                    $difference = $referenceStart - $mapped;
                    if (abs($difference) <= self::MAX_OFFSET_MS) {
                        $bin = intdiv($difference - self::floorRemainder($difference), self::BIN_MS);
                        $votes[$bin] = ($votes[$bin] ?? 0) + 1;
                    }
                }
            }
        }

        return $votes;
    }

    /**
     * Votes for offsets from every pair of starts within {@see MAX_OFFSET_MS} of each other, by
     * offset bin.
     *
     * @return array<int, int>
     */
    private function timingVotes(float $factor): array
    {
        $votes = [];
        $references = $this->referenceStarts;
        $count = count($references);
        foreach ($this->subjectStarts as $start) {
            $mapped = (int) round($start * $factor);
            for ($k = self::lowerBound($references, $mapped - self::MAX_OFFSET_MS); $k < $count && $references[$k] <= $mapped + self::MAX_OFFSET_MS; $k++) {
                $difference = $references[$k] - $mapped;
                $bin = intdiv($difference - self::floorRemainder($difference), self::BIN_MS);
                $votes[$bin] = ($votes[$bin] ?? 0) + 1;
            }
        }

        return $votes;
    }

    /**
     * The centers of the windows, each as wide as two tolerances, that hold the most votes,
     * at most {@see PEAKS} of them and no two closer than a window.
     *
     * @param array<int, int> $votes
     * @return list<int>
     */
    private static function peaks(array $votes): array
    {
        if ($votes === []) {
            return [];
        }
        $width = intdiv(2 * self::TOLERANCE_MS, self::BIN_MS);
        $windows = [];
        foreach (array_keys($votes) as $first) {
            $sum = 0;
            for ($bin = $first; $bin < $first + $width; $bin++) {
                $sum += $votes[$bin] ?? 0;
            }
            $windows[$first] = $sum;
        }
        arsort($windows);
        $peaks = [];
        foreach ($windows as $first => $sum) {
            foreach ($peaks as $taken) {
                if (abs($taken - $first) < $width) {
                    continue 2;
                }
            }
            $peaks[] = $first;
            if (count($peaks) === self::PEAKS) {
                break;
            }
        }

        return array_map(static fn(int $first): int => $first * self::BIN_MS + self::TOLERANCE_MS, $peaks);
    }

    /**
     * The change at a voted offset, moved by the median difference of its paired lines when
     * that scores at least as well.
     *
     * @return array{speed: SubtitleSpeed, offset: int, agreeing: int, score: int, pairs: list<array{int, int}>}
     */
    private function refined(SubtitleSpeed $speed, int $offset, SubtitleTimingMethod $method): array
    {
        $factor = $speed->factor(1.0);
        $best = ['speed' => $speed, 'offset' => $offset] + $this->score($speed, $offset, $method);
        for ($round = 0; $round < 2 && $best['pairs'] !== []; $round++) {
            $moved = self::median(array_map(static fn(array $pair): int => $pair[1] - (int) round($pair[0] * $factor), $best['pairs']));
            if ($moved === $best['offset']) {
                break;
            }
            $next = ['speed' => $speed, 'offset' => $moved] + $this->score($speed, $moved, $method);
            if ($next['score'] < $best['score']) {
                break;
            }
            $best = $next;
        }

        return $best;
    }

    /**
     * The answer among the candidates, with how sure it is, or null when there were none.
     *
     * The candidate that scores best wins, but its speed is then read again from the slope of
     * its paired lines, because two frame rate pairs whose factors differ by a tenth of a
     * percent, such as 25 to 24 and 25 to 23.976, pair almost the same lines on a short subtitle,
     * while the slope of the lines tells them apart on any subtitle of a few minutes.
     *
     * @param list<array{speed: SubtitleSpeed, offset: int, agreeing: int, score: int, pairs: list<array{int, int}>}> $candidates
     */
    private function decide(SubtitleTimingMethod $method, array $candidates): ?SubtitleTimingMatch
    {
        if ($candidates === []) {
            return null;
        }
        usort($candidates, static fn(array $a, array $b): int => [$b['score'], $a['speed'] === SubtitleSpeed::None ? 0 : 1, abs($a['offset'])]
            <=> [$a['score'], $b['speed'] === SubtitleSpeed::None ? 0 : 1, abs($b['offset'])]);
        // The best change's paired lines are fitted again at every speed, because the vote hears
        // only offsets within the largest one tried. A subtitle further off than that has no
        // candidate at its true speed, and a change of another speed that crosses the truth in the
        // middle of the video would stand unrivaled without one.
        foreach (self::SPEEDS as $speed) {
            if ($candidates[0]['pairs'] !== []) {
                $factor = $speed->factor(1.0);
                $candidates[] = $this->refined($speed, self::median(array_map(static fn(array $pair): int => $pair[1] - (int) round($pair[0] * $factor), $candidates[0]['pairs'])), $method);
            }
        }
        usort($candidates, static fn(array $a, array $b): int => [$b['score'], $a['speed'] === SubtitleSpeed::None ? 0 : 1, abs($a['offset'])]
            <=> [$a['score'], $b['speed'] === SubtitleSpeed::None ? 0 : 1, abs($b['offset'])]);
        $best = $candidates[0];
        $speed = self::nearestSpeed(self::slope($best['pairs']) ?? $best['speed']->factor(1.0));
        if ($speed !== $best['speed'] && $best['pairs'] !== []) {
            $factor = $speed->factor(1.0);
            $offset = self::median(array_map(static fn(array $pair): int => $pair[1] - (int) round($pair[0] * $factor), $best['pairs']));
            $snapped = $this->refined($speed, $offset, $method);
            if ($snapped['score'] >= $best['score'] * self::SNAPPED_SHARE) {
                $best = $snapped;
            }
        }

        $rival = 0;
        foreach ($candidates as $candidate) {
            if ($this->distance($candidate, $best) > self::RIVAL_DISTANCE_MS) {
                $rival = max($rival, $candidate['score']);
            }
        }

        $coverage = $best['agreeing'] / min(count($this->subject), count($this->reference));
        $margin = $best['score'] > 0 ? 1 - $rival / $best['score'] : 0.0;
        // An offset past the largest one tried is never sure, because the vote found it by chance
        // and would miss it on another subtitle as far off.
        $found = $best['agreeing'] >= self::MIN_AGREEING && $coverage >= self::MIN_COVERAGE && $best['score'] >= self::MIN_MARGIN * $rival
            && abs($best['offset']) <= self::MAX_OFFSET_MS;

        return new SubtitleTimingMatch(
            $found,
            $method,
            $best['offset'],
            $best['speed'],
            $best['agreeing'],
            count($this->subject),
            count($this->reference),
            round(max(0.0, min(1.0, $coverage * $margin)), 3),
        );
    }

    /**
     * The least squares slope of the partner's start against the line's own start, or null when
     * the lines span too little time to tell.
     *
     * @param list<array{int, int}> $pairs
     */
    private static function slope(array $pairs): ?float
    {
        $count = count($pairs);
        if ($count < 2) {
            return null;
        }
        $meanX = array_sum(array_column($pairs, 0)) / $count;
        $meanY = array_sum(array_column($pairs, 1)) / $count;
        $covariance = 0.0;
        $variance = 0.0;
        foreach ($pairs as [$x, $y]) {
            $covariance += ($x - $meanX) * ($y - $meanY);
            $variance += ($x - $meanX) ** 2;
        }

        return $variance > 0.0 ? $covariance / $variance : null;
    }

    /** The speed of {@see SPEEDS} whose factor is nearest to a slope. */
    private static function nearestSpeed(float $slope): SubtitleSpeed
    {
        $nearest = SubtitleSpeed::None;
        foreach (self::SPEEDS as $speed) {
            if (abs($speed->factor(1.0) - $slope) < abs($nearest->factor(1.0) - $slope)) {
                $nearest = $speed;
            }
        }

        return $nearest;
    }

    /**
     * How far apart two changes put a line, at the subtitle's first line or at its last,
     * whichever is further, because two changes of different speeds drift apart along the video.
     *
     * @param array{speed: SubtitleSpeed, offset: int} $one
     * @param array{speed: SubtitleSpeed, offset: int} $other
     */
    private function distance(array $one, array $other): int
    {
        $first = $this->subjectStarts[0];
        $last = $this->subjectStarts[count($this->subjectStarts) - 1];
        $oneFactor = $one['speed']->factor(1.0);
        $otherFactor = $other['speed']->factor(1.0);
        $at = static fn(float $factor, int $offset, int $ms): int => (int) round($ms * $factor) + $offset;

        return max(
            abs($at($oneFactor, $one['offset'], $first) - $at($otherFactor, $other['offset'], $first)),
            abs($at($oneFactor, $one['offset'], $last) - $at($otherFactor, $other['offset'], $last)),
        );
    }

    /**
     * The pairs between two sorted lists of times, as the index in each list, each time paired
     * with at most one time of the other list within the tolerance. Walking both lists in order
     * and pairing whenever two times are close enough pairs as many times as any pairing can.
     *
     * @param list<int> $times
     * @param list<int> $others
     * @return list<array{int, int}>
     */
    private static function paired(array $times, array $others): array
    {
        $pairs = [];
        $i = 0;
        $j = 0;
        $count = count($times);
        $otherCount = count($others);
        while ($i < $count && $j < $otherCount) {
            $difference = $others[$j] - $times[$i];
            if (abs($difference) <= self::TOLERANCE_MS) {
                $pairs[] = [$i, $j];
                $i++;
                $j++;
            } elseif ($difference > 0) {
                $i++;
            } else {
                $j++;
            }
        }

        return $pairs;
    }

    /**
     * @param list<int> $times
     * @return list<int>
     */
    private static function mapped(array $times, float $factor, int $offset): array
    {
        return array_map(static fn(int $ms): int => (int) round($ms * $factor) + $offset, $times);
    }

    /**
     * The lines in the order they start, with the events of one text that follow each other
     * within `JOINED_GAP_MS` joined into one line. An ASS subtitle draws a moving sign as one
     * event a frame, thousands of events of a few texts, which are one line on the screen and
     * would otherwise outweigh the dialogue and make the comparison take minutes. A line with no
     * text, such as a sound description, is never joined, because two of them are two lines.
     *
     * @param list<array{start: int, end: int, text: string}> $lines
     * @return list<array{int, int, string}>
     */
    private static function sorted(array $lines): array
    {
        $sorted = array_map(static fn(array $line): array => [$line['start'], max($line['start'], $line['end']), $line['text']], $lines);
        sort($sorted);
        $starts = [];
        /** @var array<int, int> $ends */
        $ends = [];
        $texts = [];
        /** @var array<string, int> $lastOfText */
        $lastOfText = [];
        foreach ($sorted as [$start, $end, $text]) {
            $last = $text === '' ? null : ($lastOfText[$text] ?? null);
            if ($last !== null && $start <= $ends[$last] + self::JOINED_GAP_MS) {
                $ends[$last] = max($ends[$last], $end);
                continue;
            }
            if ($text !== '') {
                $lastOfText[$text] = count($starts);
            }
            $starts[] = $start;
            $ends[] = $end;
            $texts[] = $text;
        }

        $joined = [];
        foreach ($starts as $i => $start) {
            $joined[] = [$start, $ends[$i], $texts[$i]];
        }

        return $joined;
    }

    /** @param non-empty-list<int> $values */
    private static function median(array $values): int
    {
        sort($values);
        $middle = intdiv(count($values), 2);

        return count($values) % 2 === 1 ? $values[$middle] : intdiv($values[$middle - 1] + $values[$middle], 2);
    }

    /** The remainder of a division by the bin width that is never negative, so a bin is a floor. */
    private static function floorRemainder(int $value): int
    {
        return (($value % self::BIN_MS) + self::BIN_MS) % self::BIN_MS;
    }

    /**
     * The first index whose value is at least `$value`.
     *
     * @param list<int> $sorted
     */
    private static function lowerBound(array $sorted, int $value): int
    {
        $low = 0;
        $high = count($sorted);
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            if ($sorted[$middle] < $value) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $low;
    }
}
