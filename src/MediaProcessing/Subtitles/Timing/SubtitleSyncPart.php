<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Timing;

/**
 * One part of a {@see SubtitleSyncChange}: a list of lines whose times are multiplied by
 * `factor` and then moved by `offsetMs`.
 *
 * Lines are numbered from 1 in the order the file holds them, as {@see SubtitleRetimer} counts
 * them: each timing line of SRT or WebVTT, and each Dialogue or Comment event of ASS or SSA. A
 * part lists its lines rather than a first and a last, because an ASS file stored by style holds
 * the lines of one stretch of the video scattered among the lines of others. A part that runs
 * through the end also covers every line after the last it lists, which is how one offset and one
 * speed for the whole file is written as one part without the number of lines.
 */
final readonly class SubtitleSyncPart
{
    /** @var array<int, true> The listed lines, keyed by number, for {@see covers()}. */
    private array $listed;

    /**
     * @param list<int> $lines The part's line numbers in the order of the file.
     * @param bool $throughEnd Whether the part also covers every line after the last it lists.
     */
    public function __construct(
        public array $lines,
        public float $factor,
        public int $offsetMs,
        public bool $throughEnd = false,
    ) {
        $this->listed = array_fill_keys($lines, true);
    }

    /** The part of the lines from `$first` to `$last`, or from `$first` to the end of the file when `$last` is null. */
    public static function range(int $first, ?int $last, float $factor, int $offsetMs): self
    {
        return new self($last === null ? [$first] : range($first, max($first, $last)), $factor, $offsetMs, $last === null);
    }

    /** The part of every line of the file. */
    public static function everyLine(float $factor, int $offsetMs): self
    {
        return self::range(1, null, $factor, $offsetMs);
    }

    /** The first line the part lists, or zero when it lists none. */
    public function firstLine(): int
    {
        return $this->lines[0] ?? 0;
    }

    /** The last line the part lists, or null when the part runs through the end of the file. */
    public function lastLine(): ?int
    {
        return $this->throughEnd ? null : ($this->lines === [] ? 0 : $this->lines[count($this->lines) - 1]);
    }

    /** Whether this part covers the line with this number. */
    public function covers(int $line): bool
    {
        return isset($this->listed[$line]) || ($this->throughEnd && $this->lines !== [] && $line > $this->lines[count($this->lines) - 1]);
    }

    /** Whether the part covers every line of a file, from the first through the end. */
    public function coversEveryLine(): bool
    {
        return $this->throughEnd && $this->lines === [1];
    }

    /** Where a time of one of its lines lands, in milliseconds, before any clamp. */
    public function timeOf(int $ms): int
    {
        return (int) round($ms * $this->factor) + $this->offsetMs;
    }

    /** Whether the part leaves its lines' times as they are. */
    public function movesNothing(): bool
    {
        return $this->offsetMs === 0 && abs($this->factor - 1.0) < 1e-9;
    }
}
