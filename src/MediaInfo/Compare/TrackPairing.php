<?php

declare(strict_types=1);

namespace App\MediaInfo\Compare;

/**
 * Pairs the Before and After tracks of one kind.
 *
 * A Before track takes the first unpaired After track with its identity, so equal tracks keep
 * their order. A leftover Before track and a leftover After track of one language at one
 * place are a re-encode. Every other leftover is removed or added.
 */
final class TrackPairing
{
    /**
     * The pairs in reading order: Before order, with each added track before the first pair
     * that lands after it.
     *
     * @param list<TrackIdentity> $before
     * @param list<TrackIdentity> $after
     * @return list<TrackPair>
     */
    public static function pair(array $before, array $after): array
    {
        $matched = [];
        $taken = [];
        foreach ($before as $i => $track) {
            foreach ($after as $j => $candidate) {
                if (!isset($taken[$j]) && $track->matches($candidate)) {
                    $matched[$i] = $j;
                    $taken[$j] = true;
                    break;
                }
            }
        }

        $replaced = [];
        foreach ($before as $i => $track) {
            if (isset($matched[$i])) {
                continue;
            }
            foreach ($after as $j => $candidate) {
                if (!isset($taken[$j]) && $track->replacedBy($candidate)) {
                    $matched[$i] = $j;
                    $taken[$j] = true;
                    $replaced[$i] = true;
                    break;
                }
            }
        }

        $pairs = [];
        foreach (array_keys($before) as $i) {
            $pairs[] = new TrackPair($i, $matched[$i] ?? null, isset($matched[$i]) && !isset($replaced[$i]));
        }
        foreach (array_keys($after) as $j) {
            if (!isset($taken[$j])) {
                array_splice($pairs, self::insertionPoint($pairs, $j), 0, [new TrackPair(null, $j, false)]);
            }
        }

        return $pairs;
    }

    /** @param list<TrackPair> $pairs */
    private static function insertionPoint(array $pairs, int $after): int
    {
        foreach ($pairs as $index => $pair) {
            if ($pair->after !== null && $pair->after > $after) {
                return $index;
            }
        }

        return count($pairs);
    }
}
