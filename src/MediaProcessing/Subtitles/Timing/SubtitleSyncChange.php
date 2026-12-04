<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Timing;

use App\Core\Models\Result;
use App\Core\Utils\Cast;

/**
 * The timing change Basic Sync makes: every time is multiplied by the speed's factor, then
 * moved by the offset.
 *
 * The speed works from the start of the video, so the offset is in the video's time. A time
 * that comes out before zero is clamped by {@see SubtitleRetimer}.
 */
final readonly class SubtitleSyncChange
{
    /** The largest offset either way, ten hours in milliseconds. */
    public const int MAX_OFFSET_MS = 36_000_000;

    public const float MIN_FACTOR = 0.5;

    public const float MAX_FACTOR = 2.0;

    /**
     * @param int|null $untilMs Where a cut ends the subtitle, in its own time before the change,
     *        or null when nothing ends it. {@see window()} sets it.
     */
    private function __construct(
        public int $offsetMs,
        public SubtitleSpeed $speed,
        public float $factor,
        public ?int $untilMs = null,
    ) {}

    /**
     * The change these option values describe, or why they describe none.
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
        if (!is_finite($factor) || $factor < self::MIN_FACTOR || $factor > self::MAX_FACTOR) {
            return Result::invalidArgumentFailure('The custom speed factor is outside 0.5 to 2.');
        }

        return Result::successWithObject(new self($offset, $chosen, $factor));
    }

    /**
     * The stretch of a subtitle from `$fromMs` to `$untilMs`, moved so that it starts at zero,
     * which is how Split Multi-Episode Files gives each part the cues of its own stretch. A cue
     * that starts at or after `$untilMs` is removed, and one that runs past it ends there, so a
     * cue across a cut is in both parts. Null for `$untilMs` keeps every cue to the end.
     */
    public static function window(int $fromMs, ?int $untilMs): self
    {
        return new self(-$fromMs, SubtitleSpeed::None, 1.0, $untilMs);
    }

    /** Whether every time stays where it is. */
    public function isNoChange(): bool
    {
        return $this->offsetMs === 0 && abs($this->factor - 1.0) < 1e-9 && $this->untilMs === null;
    }

    /** Where a time of the subtitle lands, in milliseconds, before any clamp. */
    public function timeOf(int $ms): int
    {
        return (int) round($ms * $this->factor) + $this->offsetMs;
    }

    /**
     * A cue's start and end after the change, or null when the change ends it at or before
     * zero, which removes it. A start before zero becomes zero, and a cue that already ends at
     * zero, as an ASS template comment does, stays there. A window's end removes a cue that
     * starts at or after it and ends a cue that runs past it. `$hundredths` rounds both as ASS
     * writes them.
     *
     * @return array{int, int}|null
     */
    public function cueTimes(int $startMs, int $endMs, bool $hundredths = false): ?array
    {
        if ($this->untilMs !== null) {
            if ($startMs >= $this->untilMs && $endMs > 0) {
                return null;
            }
            $endMs = min($endMs, $this->untilMs);
        }
        $start = $this->timeOf($startMs);
        $end = $this->timeOf($endMs);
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
        $parts = [];
        if ($this->offsetMs !== 0) {
            $parts[] = ($this->offsetMs > 0 ? 'Later by ' : 'Earlier by ') . self::seconds(abs($this->offsetMs));
        }
        if (abs($this->factor - 1.0) >= 1e-9) {
            $parts[] = $this->speed === SubtitleSpeed::Custom
                ? 'speed times ' . rtrim(rtrim(sprintf('%.6f', $this->factor), '0'), '.')
                : 'speed ' . $this->speed->label() . ' fps';
        }

        return $parts === [] ? 'No timing change' : ucfirst(implode(', ', $parts));
    }

    /** A length in milliseconds as seconds, with the decimals it needs, as "1.25 s". */
    public static function seconds(int $ms): string
    {
        $text = rtrim(rtrim(sprintf('%.3f', $ms / 1000), '0'), '.');

        return $text . ' s';
    }
}
