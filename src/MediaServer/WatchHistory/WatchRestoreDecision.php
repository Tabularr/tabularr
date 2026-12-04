<?php

declare(strict_types=1);

namespace App\MediaServer\WatchHistory;

/**
 * Decides what a restore writes for one item, from the saved state and the state now.
 *
 * A restore adds: it marks as watched, raises a count, sets a position, and fills an empty rating.
 * An exact restore makes the state the saved one, so it also clears and lowers. Neither touches an
 * item the account played after the save, nor a rating it gave after, because those are newer than
 * what was saved. What the app wrote itself is neither.
 */
final readonly class WatchRestoreDecision
{
    /** A position under a minute is none, because Plex ignores one when it is set. */
    private const int MIN_POSITION_MS = 60_000;

    /** Two positions closer than this are one, because a server rounds what it is given. */
    private const int POSITION_TOLERANCE_MS = 2_000;

    private function __construct(public WatchRestoreAction $action, public WatchState $want) {}

    /**
     * @param int $savedAt The server's clock when the save was made.
     * @param bool $ownPlay Whether the app wrote the last play itself.
     * @param bool $ownRating Whether the app wrote the rating itself.
     */
    public static function of(WatchState $saved, WatchState $now, int $savedAt, bool $exact, bool $ownPlay = false, bool $ownRating = false): self
    {
        $want = self::want($saved, $now, $exact);
        if ($now->rating !== null && $now->ratedAt !== null && $now->ratedAt > $savedAt && !$ownRating) {
            $want = new WatchState($want->watched, $want->plays, $want->lastPlayedAt, $want->positionMs, $now->rating);
        }
        if (self::same($want, $now)) {
            $short = !$exact && !self::same($saved, $now);

            return new self($short ? WatchRestoreAction::AlreadyMore : WatchRestoreAction::Same, $now);
        }
        if ($now->lastPlayedAt !== null && $now->lastPlayedAt > $savedAt && !$ownPlay) {
            return new self(WatchRestoreAction::PlayedSince, $now);
        }

        return new self(WatchRestoreAction::Change, $want);
    }

    private static function want(WatchState $saved, WatchState $now, bool $exact): WatchState
    {
        if ($exact) {
            return $saved;
        }
        $behind = $now->plays <= $saved->plays && (!$now->watched || $saved->watched);

        return new WatchState(
            $now->watched || $saved->watched,
            max($now->plays, $saved->plays),
            $behind ? $saved->lastPlayedAt ?? $now->lastPlayedAt : $now->lastPlayedAt,
            $behind && self::position($now) === 0 && self::position($saved) > 0 ? $saved->positionMs : $now->positionMs,
            $now->rating ?? $saved->rating,
        );
    }

    /** Whether a change of the first state to the second clears or lowers something. */
    public static function takesAway(WatchState $now, WatchState $want): bool
    {
        return $want->plays < $now->plays
            || ($now->watched && !$want->watched)
            || self::position($want) < self::position($now) - self::POSITION_TOLERANCE_MS
            || ($now->rating !== null && ($want->rating ?? 0.0) < $now->rating);
    }

    /**
     * Whether a person would call the two states the same. The time of the last play is no part of
     * it, because Plex takes none.
     */
    public static function same(WatchState $a, WatchState $b): bool
    {
        return $a->watched === $b->watched
            && $a->plays === $b->plays
            && abs(self::position($a) - self::position($b)) < self::POSITION_TOLERANCE_MS
            && $a->rating === $b->rating;
    }

    private static function position(WatchState $state): int
    {
        return $state->positionMs < self::MIN_POSITION_MS ? 0 : $state->positionMs;
    }
}
