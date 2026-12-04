<?php

declare(strict_types=1);

namespace App\MediaServer\WatchHistory;

use App\Core\Utils\Cast;

/** What one account has watched of one episode or movie, as its media server holds it. */
final readonly class WatchState
{
    /**
     * @param bool $watched Whether the server shows it as watched.
     * @param int $plays How often it was played to the end.
     * @param int|null $lastPlayedAt When it was last played, as a Unix time.
     * @param int $positionMs Where playback stopped, 0 at the start.
     * @param float|null $rating The account's own rating from 0 to 10.
     * @param int|null $ratedAt When it was rated, as a Unix time, where the server says.
     */
    public function __construct(
        public bool $watched = false,
        public int $plays = 0,
        public ?int $lastPlayedAt = null,
        public int $positionMs = 0,
        public ?float $rating = null,
        public ?int $ratedAt = null,
    ) {}

    /** @return array{bool, int, int|null, int, float|null} what a save keeps of it */
    public function toArray(): array
    {
        return [$this->watched, $this->plays, $this->lastPlayedAt, $this->positionMs, $this->rating];
    }

    /** @param array<array-key, mixed> $state */
    public static function fromArray(array $state): self
    {
        return new self(
            Cast::toBool($state[0] ?? false),
            max(0, Cast::toInt($state[1] ?? 0)),
            Cast::toIntOrNull($state[2] ?? null),
            max(0, Cast::toInt($state[3] ?? 0)),
            Cast::toFloatOrNull($state[4] ?? null),
        );
    }

    /** Both states together, which one item takes when two marks meet on it. The one played last says where it stopped. */
    public function with(self $other): self
    {
        $thisIsLast = ($this->lastPlayedAt ?? 0) > ($other->lastPlayedAt ?? 0);
        [$last, $first] = $thisIsLast ? [$this, $other] : [$other, $this];

        return new self(
            $this->watched || $other->watched,
            max($this->plays, $other->plays),
            $last->lastPlayedAt,
            $last->positionMs,
            $last->rating ?? $first->rating,
        );
    }

    /** Whether the account holds nothing about it. */
    public function isEmpty(): bool
    {
        return !$this->watched && $this->plays === 0 && $this->positionMs === 0 && $this->rating === null;
    }
}
