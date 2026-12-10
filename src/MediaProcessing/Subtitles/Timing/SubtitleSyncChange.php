<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Timing;

use App\Core\Models\Result;
use App\Core\Utils\Cast;

/**
 * A timing change of a subtitle as a list of parts, each a list of its lines whose times are
 * multiplied by the part's factor and then moved by its offset. A line that no part covers is
 * taken out.
 *
 * Basic Sync's one offset and one speed is the change of one part that covers every line, so
 * every caller reads the same parts whether the change has one or several. A change in several
 * parts is what a sync against the speech finds when the video was cut differently from the copy
 * the subtitle was timed for: each stretch moves by its own shift, and the lines of a scene the
 * video lacks are taken out. {@see takenOut()} lists them by number, for the person who checks
 * the sync before it is written.
 *
 * The speed works from the start of the video, so an offset is in the video's time. A time that
 * comes out before zero is clamped by {@see SubtitleRetimer}, which also keeps a line moved across
 * a join from overlapping the next part.
 */
final readonly class SubtitleSyncChange
{
    /** The largest offset either way, ten hours in milliseconds. */
    public const int MAX_OFFSET_MS = 36_000_000;

    public const float MIN_FACTOR = 0.5;

    public const float MAX_FACTOR = 2.0;

    /**
     * @param non-empty-list<SubtitleSyncPart> $parts In the order of the stretches of the video
     *        they move, with no line in two parts.
     * @param SubtitleSpeed $speed The speed Basic Sync chose, which names the factor of a change
     *        of one part in its description.
     * @param int|null $untilMs Where a cut ends the subtitle, in its own time before the change,
     *        or null when nothing ends it. {@see window()} sets it.
     */
    private function __construct(
        public array $parts,
        private SubtitleSpeed $speed,
        public ?int $untilMs = null,
    ) {}

    /**
     * The change these option values describe, one part over every line, or why they describe
     * none.
     *
     * @return Result<self>
     */
    public static function fromValues(mixed $offsetMs, mixed $speed, mixed $customFactor): Result
    {
        $offset = Cast::toInt($offsetMs);
        $chosen = SubtitleSpeed::tryFrom(strtolower(trim(Cast::toString($speed))));
        if ($chosen === null) {
            return Result::invalidArgumentFailure('The speed is not one Basic Sync knows.');
        }
        if (abs($offset) > self::MAX_OFFSET_MS) {
            return Result::invalidArgumentFailure('The offset is more than ten hours.');
        }
        $factor = $chosen->factor(Cast::toFloat($customFactor));
        if (!self::factorFits($factor)) {
            return Result::invalidArgumentFailure('The custom speed factor is outside 0.5 to 2.');
        }

        return Result::successWithObject(new self([SubtitleSyncPart::everyLine($factor, $offset)], $chosen));
    }

    /**
     * The change these parts describe, or why they describe none: each part lists at least one
     * line, its lines run in the order of the file from line 1 on, no line is in two parts, only
     * one part may run through the end of the file and then after every line another part lists,
     * and each keeps its offset within ten hours and its factor within 0.5 to 2. The parts keep
     * the order they are given in, which is the order of the stretches of the video they move,
     * because {@see SubtitleRetimer} ends a line of one part where a later part's first line starts.
     *
     * @param list<SubtitleSyncPart> $parts
     * @return Result<self>
     */
    public static function inParts(array $parts): Result
    {
        if ($parts === []) {
            return Result::invalidArgumentFailure('A change in parts needs at least one part.');
        }
        $owner = [];
        $throughEnd = null;
        $lastListed = 0;
        foreach ($parts as $index => $part) {
            $number = $index + 1;
            $refusal = match (true) {
                $part->lines === [] => sprintf('Part %d lists no line.', $number),
                $part->lines[0] < 1 => sprintf('Part %d starts at line %d, and lines are numbered from 1.', $number, $part->lines[0]),
                !self::ascending($part->lines) => sprintf('Part %d lists its lines out of the order of the file.', $number),
                $part->throughEnd && $throughEnd !== null => sprintf('Parts %d and %d both run through the end of the file, so only one may.', $throughEnd, $number),
                abs($part->offsetMs) > self::MAX_OFFSET_MS => sprintf('The offset of part %d is more than ten hours.', $number),
                !self::factorFits($part->factor) => sprintf('The speed factor of part %d is outside 0.5 to 2.', $number),
                default => null,
            };
            if ($refusal === null) {
                foreach ($part->lines as $line) {
                    if (isset($owner[$line])) {
                        $refusal = sprintf('Line %d is in part %d and in part %d.', $line, $owner[$line], $number);
                        break;
                    }
                    $owner[$line] = $number;
                }
            }
            if ($refusal !== null) {
                return Result::invalidArgumentFailure($refusal);
            }
            $throughEnd = $part->throughEnd ? $number : $throughEnd;
            $lastListed = max($lastListed, $part->lines[count($part->lines) - 1]);
        }
        if ($throughEnd !== null && $parts[$throughEnd - 1]->lines[count($parts[$throughEnd - 1]->lines) - 1] < $lastListed) {
            return Result::invalidArgumentFailure(sprintf("Part %d runs through the end of the file, which another part's line %d is in.", $throughEnd, $lastListed));
        }

        return Result::successWithObject(new self(array_values($parts), SubtitleSpeed::Custom));
    }

    /** @param list<int> $lines */
    private static function ascending(array $lines): bool
    {
        for ($i = 1, $count = count($lines); $i < $count; $i++) {
            if ($lines[$i] <= $lines[$i - 1]) {
                return false;
            }
        }

        return true;
    }

    /**
     * The stretch of a subtitle from `$fromMs` to `$untilMs`, moved so that it starts at zero,
     * which is how Split Multi-Episode Files gives each part the cues of its own stretch. A cue
     * that starts at or after `$untilMs` is removed, and one that runs past it ends there, so a
     * cue across a cut is in both parts. Null for `$untilMs` keeps every cue to the end.
     */
    public static function window(int $fromMs, ?int $untilMs): self
    {
        return new self([SubtitleSyncPart::everyLine(1.0, -$fromMs)], SubtitleSpeed::None, $untilMs);
    }

    /** Whether every time stays where it is and no line is taken out. */
    public function isNoChange(): bool
    {
        return $this->coversEveryLine() && $this->parts[0]->movesNothing() && $this->untilMs === null;
    }

    /** The part that moves the line with this number, or null when the line is taken out. */
    public function partOf(int $line): ?SubtitleSyncPart
    {
        $index = $this->partIndexOf($line);

        return $index === null ? null : $this->parts[$index];
    }

    /** The place in {@see $parts} of the part that moves this line, or null when it is taken out. */
    public function partIndexOf(int $line): ?int
    {
        foreach ($this->parts as $index => $part) {
            if ($part->covers($line)) {
                return $index;
            }
        }

        return null;
    }

    /** Whether no part covers the line with this number, so the change takes it out. */
    public function takesOut(int $line): bool
    {
        return $this->partOf($line) === null;
    }

    /**
     * The numbers of the lines the change takes out of a subtitle of `$lineCount` lines, in
     * order: every line no part covers.
     *
     * @return list<int>
     */
    public function takenOut(int $lineCount): array
    {
        $out = [];
        for ($line = 1; $line <= $lineCount; $line++) {
            if ($this->partIndexOf($line) === null) {
                $out[] = $line;
            }
        }

        return $out;
    }

    /** Where a time of this line lands, in milliseconds, before any clamp, or null when the line is taken out. */
    public function timeOf(int $ms, int $line): ?int
    {
        return $this->partOf($line)?->timeOf($ms);
    }

    /**
     * A cue's start and end after the change, or null when the change takes its line out or ends
     * it at or before zero, which removes it. A start before zero becomes zero, and a cue that
     * already ends at zero, as an ASS template comment does, stays there. A window's end removes
     * a cue that starts at or after it and ends a cue that runs past it. `$hundredths` rounds both
     * as ASS writes them.
     *
     * @return array{int, int}|null
     */
    public function cueTimes(int $startMs, int $endMs, int $line, bool $hundredths = false): ?array
    {
        $part = $this->partOf($line);
        if ($part === null) {
            return null;
        }
        if ($this->untilMs !== null) {
            if ($startMs >= $this->untilMs && $endMs > 0) {
                return null;
            }
            $endMs = min($endMs, $this->untilMs);
        }
        $start = $part->timeOf($startMs);
        $end = $part->timeOf($endMs);
        if ($hundredths) {
            $start = (int) round($start / 10) * 10;
            $end = (int) round($end / 10) * 10;
        }

        if ($end <= 0) {
            return $endMs <= 0 ? [0, 0] : null;
        }

        return [max(0, $start), $end];
    }

    /** The change in words, as a task report and the panel's summary say it. */
    public function describe(): string
    {
        if ($this->coversEveryLine()) {
            return ucfirst(self::moveInWords($this->parts[0], $this->speed) ?? 'No timing change');
        }
        $offsets = array_map(static fn(SubtitleSyncPart $part): int => $part->offsetMs, $this->parts);
        $earliest = min($offsets);
        $latest = max($offsets);
        $words = [count($this->parts) === 1 ? 'In 1 part' : 'In ' . count($this->parts) . ' parts'];
        $words[] = $earliest === $latest
            ? self::offsetInWords($earliest)
            : 'from ' . self::offsetInWords($earliest) . ' to ' . self::offsetInWords($latest);
        $stretched = array_filter($this->parts, static fn(SubtitleSyncPart $part): bool => abs($part->factor - 1.0) >= 1e-9);
        if ($stretched !== []) {
            $words[] = 'with a speed change';
        }

        return implode(', ', $words);
    }

    /** Whether the change has one part, from the first line through the end, so it moves every line alike. */
    public function coversEveryLine(): bool
    {
        return count($this->parts) === 1 && $this->parts[0]->coversEveryLine();
    }

    /** One part's move and speed in words, or null when it moves nothing. */
    private static function moveInWords(SubtitleSyncPart $part, SubtitleSpeed $speed): ?string
    {
        $words = [];
        if ($part->offsetMs !== 0) {
            $words[] = self::offsetInWords($part->offsetMs);
        }
        if (abs($part->factor - 1.0) >= 1e-9) {
            $words[] = $speed === SubtitleSpeed::Custom
                ? 'speed times ' . rtrim(rtrim(sprintf('%.6f', $part->factor), '0'), '.')
                : 'speed ' . $speed->label() . ' fps';
        }

        return $words === [] ? null : implode(', ', $words);
    }

    private static function offsetInWords(int $offsetMs): string
    {
        return $offsetMs === 0 ? 'not moved' : ($offsetMs > 0 ? 'later by ' : 'earlier by ') . self::seconds(abs($offsetMs));
    }

    private static function factorFits(float $factor): bool
    {
        return is_finite($factor) && $factor >= self::MIN_FACTOR && $factor <= self::MAX_FACTOR;
    }

    /** A length in milliseconds as seconds, with the decimals it needs, as "1.25 s". */
    public static function seconds(int $ms): string
    {
        $text = rtrim(rtrim(sprintf('%.3f', $ms / 1000), '0'), '.');

        return $text . ' s';
    }
}
