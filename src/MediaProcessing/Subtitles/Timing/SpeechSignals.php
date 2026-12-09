<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Timing;

use App\Core\Utils\Cast;

/**
 * The two speech signals {@see SpeechAligner} scores a subtitle with, built from a speech profile.
 *
 * A speech profile is a string of bytes, one for each hundredth of a second of one audio track,
 * each the power of the speech band in steps of half a decibel under the loudest level of the
 * track, so a byte of 0 is the loudest and a larger byte is quieter. The loudest level itself is
 * not needed, because every signal here is measured against its own surroundings and then scaled
 * to a mean of zero and a spread of one.
 *
 * The coarse signal finds the shift. It adds two parts, each scaled to a mean of zero and a spread
 * of one: the loudness of the last tenth of a second over the loudness of the ten seconds around
 * it, and the wobble of loudness at the rate of syllables less its own ten-second average. It is
 * kept as a running sum at a tenth of a second, so the signal under any span costs two reads. The
 * fine signal sets the shift to the hundredth of a second. It is the rise of the loudness averaged
 * over 50 milliseconds from one hundredth to the next, kept as a running sum at a hundredth of a
 * second, packed as doubles in a string, because a PHP array of floats takes 16 bytes a value and
 * the string takes 8.
 *
 * The signals are built a stretch at a time, with enough of the stretches on either side to
 * compute every moving average exactly, so no array ever holds a whole film at a hundredth of a
 * second: a two-hour profile is 720,000 bytes, and the built signals take about 7 MB.
 */
final readonly class SpeechSignals
{
    /** Profile frames in one coarse unit, a tenth of a second. */
    public const int COARSE_FRAMES = 10;

    /** The length of one profile frame. */
    public const int FRAME_MS = 10;

    /** The length of one coarse unit. */
    public const int COARSE_MS = self::COARSE_FRAMES * self::FRAME_MS;

    /** Profile frames built at once. */
    private const int STRETCH_FRAMES = 30_000;

    /** Frames read on either side of a stretch, more than the widest moving average needs. */
    private const int MARGIN_FRAMES = 1_200;

    /** The share of the quietest frames raised to the level of the quietest frame above them, so silence is one level. */
    private const float FLOOR_SHARE = 0.05;

    /**
     * Half the widest moving average, so a frame at least this far from either end of the
     * profile has every window whole and is averaged without the checks at the ends.
     */
    private const int WIDEST_HALF = 500;

    /** The lags the first pass of a wide coarse search steps over, and averages at each lag it reads. */
    private const int BOX_UNITS = 5;

    /** The peaks of the first pass of a wide coarse search scored again at every lag. */
    private const int REFINED_PEAKS = 8;

    /** The distance in coarse units under which two peaks of the first pass count as one. */
    private const int REFINED_REACH = 20;

    /**
     * @param list<float> $coarse The running sum of the coarse signal at a tenth of a second,
     *        whose entry k is the sum over the first k units, so it holds one more entry than units.
     * @param string $fine The running sum of the raw rise of loudness at a hundredth of a second,
     *        packed as little-endian doubles, one more than the frames.
     * @param float $fineMean The mean of the raw rise of loudness, which {@see fineSum()} takes off.
     * @param float $fineSpread The spread of the raw rise of loudness, which {@see fineSum()} divides by.
     */
    private function __construct(
        public int $frames,
        public array $coarse,
        private string $fine,
        private float $fineMean,
        private float $fineSpread,
    ) {}

    /** Builds both signals from a speech profile, one byte for each hundredth of a second. */
    public static function fromProfile(string $profile): self
    {
        $frames = strlen($profile);
        $floor = self::floorByte($profile, $frames);

        $levels = [];
        for ($byte = 0; $byte < 256; $byte++) {
            $levels[] = -min($byte, $floor) / 20.0;
        }

        $coarseMod = [];
        $coarseLoud = [];
        $sums = ['mod' => 0.0, 'mod2' => 0.0, 'loud' => 0.0, 'loud2' => 0.0, 'cross' => 0.0, 'rise' => 0.0, 'rise2' => 0.0];
        $fine = pack('e', 0.0);
        for ($from = 0; $from < $frames; $from += self::STRETCH_FRAMES) {
            $stretch = self::stretch($profile, $frames, $levels, $from, min($frames, $from + self::STRETCH_FRAMES), $sums);
            array_push($coarseMod, ...$stretch['mod']);
            array_push($coarseLoud, ...$stretch['loud']);
            $fine .= $stretch['fine'];
        }

        $n = max($frames, 1);
        $modMean = $sums['mod'] / $n;
        $loudMean = $sums['loud'] / $n;
        $modSpread = self::spread($sums['mod2'] / $n - $modMean * $modMean);
        $loudSpread = self::spread($sums['loud2'] / $n - $loudMean * $loudMean);
        $correlation = ($sums['cross'] / $n - $modMean * $loudMean) / ($modSpread * $loudSpread);
        // The two parts are each scaled to a spread of one, and their sum is scaled again, so
        // the coarse signal has a spread of one whatever the two parts share.
        $sumSpread = self::spread(2.0 + 2.0 * $correlation);

        $coarse = [0.0];
        $running = 0.0;
        $units = intdiv($frames + self::COARSE_FRAMES - 1, self::COARSE_FRAMES);
        for ($unit = 0; $unit < $units; $unit++) {
            $count = min(self::COARSE_FRAMES, $frames - $unit * self::COARSE_FRAMES);
            $value = ($coarseMod[$unit] - $count * $modMean) / $modSpread + ($coarseLoud[$unit] - $count * $loudMean) / $loudSpread;
            $running += $value / $sumSpread;
            $coarse[] = $running;
        }
        $riseMean = $sums['rise'] / $n;

        return new self($frames, $coarse, $fine, $riseMean, self::spread($sums['rise2'] / $n - $riseMean * $riseMean));
    }

    /** The length of the profile. */
    public function durationMs(): int
    {
        return $this->frames * self::FRAME_MS;
    }

    /** The number of coarse units. */
    public function units(): int
    {
        return count($this->coarse) - 1;
    }

    /**
     * The coarse score of every `$step`-th lag from `$low` to `$high`, in coarse units: the
     * coarse signal summed under every span, each moved by the lag. A span moved off either end
     * of the profile scores nothing there.
     *
     * A search of every lag over a wide range is made in two passes, because it is the costliest
     * work of a sync: the first scores every {@see BOX_UNITS}-th lag with the signal summed over
     * the {@see BOX_UNITS} lags around it, so no peak falls between the lags it reads, and the
     * second scores every lag around the {@see REFINED_PEAKS} highest of those exactly. The lags
     * the second pass reads carry their exact scores and the others the averages of the first,
     * so a list returned for a wide range is keyed only by the lags read.
     *
     * @param list<int> $starts The spans' starts in coarse units.
     * @param list<int> $ends The spans' ends in coarse units.
     * @param positive-int $step
     * @return array<int, float> The score of each lag read, keyed by the lag.
     */
    public function coarseScores(array $starts, array $ends, int $low, int $high, int $step = 1): array
    {
        if ($starts === [] || $ends === []) {
            return array_fill($low, $high - $low + 1, 0.0);
        }
        // Each span adds the running sum at its end and takes it away at its start, so spans
        // that meet cancel and the work grows with the places where speech may start or stop.
        $weights = [];
        foreach ($starts as $i => $start) {
            $weights[$start] = ($weights[$start] ?? 0) - 1;
            $weights[$ends[$i]] = ($weights[$ends[$i]] ?? 0) + 1;
        }
        $weights = array_filter($weights, static fn(int $weight): bool => $weight !== 0);
        if ($weights === []) {
            return array_fill($low, $high - $low + 1, 0.0);
        }
        ksort($weights);
        $places = array_keys($weights);
        $counts = array_values($weights);
        $from = $places[0] + $low - self::BOX_UNITS;
        $sums = $this->clampedSums($from, $places[count($places) - 1] + $high + self::BOX_UNITS);
        $places = array_map(static fn(int $place): int => $place - $from, $places);

        if ($step > 1 || $high - $low < self::BOX_UNITS * self::REFINED_REACH) {
            return self::lagScores($sums, $places, $counts, $low, $high, $step);
        }
        $boxed = [0.0];
        $running = 0.0;
        foreach ($sums as $sum) {
            $running += $sum;
            $boxed[] = $running;
        }
        // The box of lags around lag g covers the units g - half to g + half past each place,
        // which the running sum of the running sum gives in two reads.
        $half = intdiv(self::BOX_UNITS, 2);
        $coarse = self::boxScores($boxed, array_map(static fn(int $place): int => $place - $half, $places), $counts, $low, $high);
        $scores = $coarse;
        arsort($coarse);
        $refined = [];
        foreach (array_keys($coarse) as $lag) {
            foreach ($refined as $peak) {
                if (abs($lag - $peak) <= self::REFINED_REACH) {
                    continue 2;
                }
            }
            $refined[] = $lag;
            $exact = self::lagScores($sums, $places, $counts, max($low, $lag - self::BOX_UNITS), min($high, $lag + self::BOX_UNITS), 1);
            foreach ($exact as $near => $score) {
                $scores[$near] = $score;
            }
            if (count($refined) === self::REFINED_PEAKS) {
                break;
            }
        }
        ksort($scores);

        return $scores;
    }

    /**
     * The scores of every `$step`-th lag from `$low` to `$high`, each the running sums at the
     * places, moved by the lag, times their counts.
     *
     * @param list<float> $sums
     * @param list<int> $places Indexes into `$sums` at a lag of zero.
     * @param list<int> $counts
     * @param positive-int $step
     * @return array<int, float>
     */
    private static function lagScores(array $sums, array $places, array $counts, int $low, int $high, int $step): array
    {
        $scores = [];
        $count = count($places);
        for ($lag = $low; $lag <= $high; $lag += $step) {
            $score = 0.0;
            for ($i = 0; $i < $count; $i++) {
                $score += $counts[$i] * $sums[$places[$i] + $lag];
            }
            $scores[$lag] = $score;
        }

        return $scores;
    }

    /**
     * The mean score of the {@see BOX_UNITS} lags around every {@see BOX_UNITS}-th lag from
     * `$low` to `$high`, read from the running sum of the running sums.
     *
     * @param list<float> $boxed
     * @param list<int> $places Indexes into `$boxed` of the first unit of each box at a lag of zero.
     * @param list<int> $counts
     * @return array<int, float>
     */
    private static function boxScores(array $boxed, array $places, array $counts, int $low, int $high): array
    {
        $scores = [];
        $count = count($places);
        $width = self::BOX_UNITS;
        for ($lag = $low; $lag <= $high; $lag += $width) {
            $score = 0.0;
            for ($i = 0; $i < $count; $i++) {
                $at = $places[$i] + $lag;
                $score += $counts[$i] * ($boxed[$at + $width] - $boxed[$at]);
            }
            $scores[$lag] = $score / $width;
        }

        return $scores;
    }

    /**
     * The coarse running sum from index `$from` to `$to`, reindexed from zero, with the first
     * entry repeated before the profile and the last after it, so a span off either end scores
     * nothing there.
     *
     * @return list<float>
     */
    private function clampedSums(int $from, int $to): array
    {
        $last = count($this->coarse) - 1;
        if ($from >= 0 && $to <= $last) {
            return array_slice($this->coarse, $from, $to - $from + 1);
        }
        $sums = [];
        for ($index = $from; $index <= $to; $index++) {
            $sums[] = $this->coarse[$index < 0 ? 0 : ($index > $last ? $last : $index)];
        }

        return $sums;
    }

    /**
     * The coarse signal summed under one span of coarse units, moved by a lag.
     */
    public function coarseSum(int $start, int $end, int $lag): float
    {
        $last = count($this->coarse) - 1;
        $a = max(0, min($last, $start + $lag));
        $b = max(0, min($last, $end + $lag));

        return $this->coarse[$b] - $this->coarse[$a];
    }

    /**
     * The fine score of every lag from `$low` to `$high`, in frames: the fine signal, scaled to
     * a mean of zero and a spread of one, summed under every span, each moved by the lag. A span
     * moved off either end of the profile scores nothing there.
     *
     * @param list<int> $starts The spans' starts in frames.
     * @param list<int> $ends The spans' ends in frames.
     * @return array<int, float> The score of each lag, keyed by the lag.
     */
    public function fineScores(array $starts, array $ends, int $low, int $high): array
    {
        $scores = array_fill($low, $high - $low + 1, 0.0);
        foreach ($starts as $i => $start) {
            $from = max(0, min($this->frames, $start + $low));
            $to = max(0, min($this->frames, $ends[$i] + $high));
            $sums = unpack('e' . ($to - $from + 1), $this->fine, $from * 8);
            if ($sums === false) {
                continue;
            }
            for ($lag = $low; $lag <= $high; $lag++) {
                $a = max(0, min($this->frames, $start + $lag));
                $b = max(0, min($this->frames, $ends[$i] + $lag));
                $scores[$lag] += Cast::toFloat($sums[$b - $from + 1]) - Cast::toFloat($sums[$a - $from + 1]) - $this->fineMean * ($b - $a);
            }
        }
        foreach ($scores as $lag => $score) {
            $scores[$lag] = $score / $this->fineSpread;
        }

        return $scores;
    }

    /**
     * The fine signal summed under one span of frames, moved by a lag.
     */
    public function fineSum(int $start, int $end, int $lag): float
    {
        return $this->fineScores([$start], [$end], $lag, $lag)[$lag];
    }

    /**
     * The byte at which the quietest frames are floored: the profile's byte at the share
     * {@see FLOOR_SHARE} from its quiet end, read from a count of each byte value.
     */
    private static function floorByte(string $profile, int $frames): int
    {
        if ($frames === 0) {
            return 255;
        }
        $counts = count_chars($profile, 0);
        $rank = (int) ($frames * self::FLOOR_SHARE);
        $seen = 0;
        for ($byte = 255; $byte >= 0; $byte--) {
            $seen += $counts[$byte];
            if ($seen > $rank) {
                return $byte;
            }
        }

        return 0;
    }

    /**
     * The coarse parts and the fine rise of one stretch of frames, `$from` to `$to`, which starts
     * on a coarse unit, with the sums the signals are scaled by added to `$sums`.
     *
     * Every moving average is centered on its frame, and at either end of the profile its window
     * keeps its width and slides inward, as at the start, or is cut short, as at the end, so a
     * frame's value is the same whichever stretch computes it. The averages are read from running
     * sums, and each pass computes every average it can, because this is the work of a sync that
     * grows with the length of the film.
     *
     * @param list<float> $levels The log level of each byte value, with the quietest floored.
     * @param array{mod: float, mod2: float, loud: float, loud2: float, cross: float, rise: float, rise2: float} $sums
     *        The running sums of the parts, their squares, and the product of the two coarse parts,
     *        where `rise` is also the last entry of the fine running sum.
     * @param-out array{mod: float, mod2: float, loud: float, loud2: float, cross: float, rise: float, rise2: float} $sums
     * @return array{mod: list<float>, loud: list<float>, fine: string} The wobble and the loudness
     *         summed over each coarse unit, and the fine running sum of the stretch's frames packed.
     */
    private static function stretch(string $profile, int $frames, array $levels, int $from, int $to, array &$sums): array
    {
        $readFrom = max(0, $from - self::MARGIN_FRAMES);
        $readTo = min($frames, $to + self::MARGIN_FRAMES);
        $levelSums = [0.0];
        $running = 0.0;
        foreach (unpack('C*', substr($profile, $readFrom, $readTo - $readFrom)) ?: [] as $byte) {
            $running += $levels[Cast::toInt($byte)];
            $levelSums[] = $running;
        }

        // The wobble: the spread of the level's short average about its 30-frame average,
        // averaged over 25 frames.
        $nearFrom = max(0, $from - self::MARGIN_FRAMES + 60);
        $nearTo = min($frames, $to + self::MARGIN_FRAMES - 60);
        $short = [];
        $bandSums = [0.0];
        $running = 0.0;
        for ($i = $nearFrom; $i < $nearTo; $i++) {
            if ($i >= self::WIDEST_HALF && $i + self::WIDEST_HALF <= $frames) {
                $at = $i - $readFrom;
                $value = ($levelSums[$at + 3] - $levelSums[$at - 2]) / 5;
                $difference = $value - ($levelSums[$at + 15] - $levelSums[$at - 15]) / 30;
            } else {
                $value = self::average($levelSums, $readFrom, $frames, $i, 5);
                $difference = $value - self::average($levelSums, $readFrom, $frames, $i, 30);
            }
            $short[] = $value;
            $running += $difference * $difference;
            $bandSums[] = $running;
        }
        $wobbleFrom = max(0, $from - self::MARGIN_FRAMES + 90);
        $wobbleTo = min($frames, $to + self::MARGIN_FRAMES - 90);
        $wobble = [];
        $wobbleSums = [0.0];
        $running = 0.0;
        for ($i = $wobbleFrom; $i < $wobbleTo; $i++) {
            $value = sqrt($i >= self::WIDEST_HALF && $i + self::WIDEST_HALF <= $frames
                ? ($bandSums[$i - $nearFrom + 13] - $bandSums[$i - $nearFrom - 12]) / 25
                : self::average($bandSums, $nearFrom, $frames, $i, 25));
            $wobble[] = $value;
            $running += $value;
            $wobbleSums[] = $running;
        }

        $mod = [];
        $loud = [];
        $unitMod = 0.0;
        $unitLoud = 0.0;
        $packed = [];
        for ($i = $from; $i < $to; $i++) {
            if ($i >= self::WIDEST_HALF && $i + self::WIDEST_HALF <= $frames) {
                $at = $i - $wobbleFrom;
                $modValue = $wobble[$at] - ($wobbleSums[$at + 500] - $wobbleSums[$at - 500]) / 1000;
                $at = $i - $readFrom;
                $loudValue = ($levelSums[$at + 5] - $levelSums[$at - 5]) / 10 - ($levelSums[$at + 500] - $levelSums[$at - 500]) / 1000;
            } else {
                $modValue = $wobble[$i - $wobbleFrom] - self::average($wobbleSums, $wobbleFrom, $frames, $i, 1000);
                $loudValue = self::average($levelSums, $readFrom, $frames, $i, 10) - self::average($levelSums, $readFrom, $frames, $i, 1000);
            }
            $rise = $i === 0 ? 0.0 : max(0.0, $short[$i - $nearFrom] - $short[$i - 1 - $nearFrom]);
            if ($i % self::COARSE_FRAMES === 0 && $i > $from) {
                $mod[] = $unitMod;
                $loud[] = $unitLoud;
                $unitMod = 0.0;
                $unitLoud = 0.0;
            }
            $unitMod += $modValue;
            $unitLoud += $loudValue;
            $sums['mod'] += $modValue;
            $sums['mod2'] += $modValue * $modValue;
            $sums['loud'] += $loudValue;
            $sums['loud2'] += $loudValue * $loudValue;
            $sums['cross'] += $modValue * $loudValue;
            $sums['rise'] += $rise;
            $sums['rise2'] += $rise * $rise;
            $packed[] = $sums['rise'];
        }

        $mod[] = $unitMod;
        $loud[] = $unitLoud;

        return ['mod' => $mod, 'loud' => $loud, 'fine' => pack('e*', ...$packed)];
    }

    /**
     * The centered moving average of `$width` frames at frame `$i`, from the running sum of
     * values that start at frame `$offset`, whose entry k is the sum of the first k values.
     *
     * @param list<float> $sums
     */
    private static function average(array $sums, int $offset, int $frames, int $i, int $width): float
    {
        $low = $i - intdiv($width, 2);
        if ($low < 0) {
            $low = 0;
        }
        $high = $low + $width;
        if ($high > $frames) {
            $high = $frames;
        }

        return ($sums[$high - $offset] - $sums[$low - $offset]) / ($high - $low);
    }

    /** The square root of a variance, or one when the variance is zero, so a flat signal divides by one. */
    private static function spread(float $variance): float
    {
        return $variance > 1e-12 ? sqrt($variance) : 1.0;
    }
}
