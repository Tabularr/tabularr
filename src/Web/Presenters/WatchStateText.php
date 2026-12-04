<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\MediaServer\WatchHistory\WatchRestoreAction;
use App\MediaServer\WatchHistory\WatchRestoreLine;
use App\MediaServer\WatchHistory\WatchState;

/** The words of a watch state, and of what a restore does with one. */
final class WatchStateText
{
    private const int MIN_POSITION_MS = 60_000;

    public static function of(?WatchState $state): string
    {
        if ($state === null) {
            return 'Not found';
        }
        $words = [match (true) {
            $state->plays > 1 => ($state->watched ? 'Watched ' : 'Played ') . $state->plays . ' times',
            $state->watched   => 'Watched',
            $state->plays === 1 => 'Played once',
            default           => '',
        }];
        if ($state->positionMs >= self::MIN_POSITION_MS) {
            $words[] = 'Stopped at ' . self::time($state->positionMs);
        }
        if ($state->rating !== null) {
            $words[] = 'Rated ' . self::rating($state->rating) . ' of 10';
        }
        $words = array_values(array_filter($words, static fn(string $word): bool => $word !== ''));

        return $words === [] ? 'Unwatched' : implode(', ', $words);
    }

    public static function happens(WatchRestoreLine $line): string
    {
        return match (true) {
            $line->action === null                               => 'Left out. ' . $line->problem,
            $line->problem !== ''                                => $line->problem,
            $line->action === WatchRestoreAction::Same           => 'Already so',
            $line->action === WatchRestoreAction::PlayedSince    => 'Left alone, played since the save',
            $line->action === WatchRestoreAction::AlreadyMore    => 'Left alone, already more',
            $line->action === WatchRestoreAction::OutsideTheSave => 'Left alone, a library the save does not hold shares it',
            $line->action === WatchRestoreAction::Change         => self::change($line->now ?? new WatchState(), $line->want ?? $line->saved),
        };
    }

    /** What a run changes of an item, every part of it that goes down named. */
    private static function change(WatchState $now, WatchState $want): string
    {
        $parts = [];
        if ($want->watched !== $now->watched) {
            $parts[] = $want->watched ? 'mark as watched' : 'mark as unwatched';
        }
        // A mark that comes or goes says what its count becomes, unless that is the usual one.
        if ($want->plays !== $now->plays && ($want->watched === $now->watched || $want->plays !== (int) $want->watched)) {
            $parts[] = $want->plays === 0 ? 'clear the count' : 'set the count to ' . $want->plays;
        }
        $had = self::position($now);
        $has = self::position($want);
        if ($has > 0 && $has !== $had) {
            $parts[] = 'set the position';
        } elseif ($has === 0 && $had > 0) {
            $parts[] = 'clear the position';
        }
        if ($want->rating !== $now->rating) {
            $parts[] = $want->rating === null ? 'clear the rating' : 'set the rating';
        }

        return $parts === [] ? 'Put back' : ucfirst(implode(', ', $parts));
    }

    private static function position(WatchState $state): int
    {
        return $state->positionMs >= self::MIN_POSITION_MS ? $state->positionMs : 0;
    }

    private static function time(int $milliseconds): string
    {
        $seconds = intdiv($milliseconds, 1000);
        $hours = intdiv($seconds, 3600);

        return $hours > 0
            ? sprintf('%d:%02d:%02d', $hours, intdiv($seconds, 60) % 60, $seconds % 60)
            : sprintf('%d:%02d', intdiv($seconds, 60), $seconds % 60);
    }

    private static function rating(float $rating): string
    {
        return rtrim(rtrim(number_format($rating, 1, '.', ''), '0'), '.');
    }
}
