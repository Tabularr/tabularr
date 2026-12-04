<?php

declare(strict_types=1);

namespace App\MediaManager;

/**
 * What the media managers looked like just before title folders moved, so the sink that
 * took it can tell afterwards whether a stale refresh pass ran during the move.
 *
 * Each entry maps a connection id to the newest command id that connection had listed. A
 * refresh pass with a higher id began during the move. {@see none()} watches nothing.
 */
final readonly class TitleMoveWatch
{
    /** @param array<int, int> $sinceCommandIds */
    public function __construct(public array $sinceCommandIds = []) {}

    public static function none(): self
    {
        return new self();
    }

    /** The watch of several sinks as one. Connection ids are unique across sinks. */
    public function with(self $other): self
    {
        return new self($this->sinceCommandIds + $other->sinceCommandIds);
    }

    public function sinceCommandId(int $connectionId): ?int
    {
        return $this->sinceCommandIds[$connectionId] ?? null;
    }
}
