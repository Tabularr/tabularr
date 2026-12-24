<?php

declare(strict_types=1);

/**
 * What a landing costs in core-minutes, the minutes of one processor, and whether that grew.
 *
 * The clock says little of it, because a landing waits for processors that others use. Core-minutes
 * rise with a busy computer too, though less, because two programs that share a core each get less
 * done in a second. The landings of three stretches of December 2026, each with one state of the
 * tests, say by how much: it is nothing while up to five eighths of the processors work, and from there
 * each eighth more makes a landing a tenth dearer. A cost is compared only with that taken out.
 */
final class GateCost
{
    public const string FAST = 'fast tests';
    public const string SLOW = 'slow classes';
    /** What a landing does beside its checks: its worktree, Git, what ran again, and what was ended. */
    public const string OTHER = 'the rest';
    /** How many of the last landings say what one usually costs. */
    private const int LANDINGS = 50;
    /** With fewer landings than this on record nothing is usual yet. */
    private const int ENOUGH = 10;
    /** A landing that costs this many times the usual is said to be dearer. */
    private const float DEARER = 1.2;
    private const float ROOMY_SHARE = 0.625;
    private const float DEARER_BY_SHARE = 0.8;

    /**
     * What a landing says of its cost, for the history.
     *
     * @param array{seconds: float, job: float, machine: float, processors: int}|null $used
     * @param list<GateUnit> $units
     * @return array{core_minutes: float, busy: float, parts: array<string,float>}|array{}
     */
    public static function of(?array $used, array $units): array
    {
        if ($used === null || $used['processors'] < 1) {
            return [];
        }
        $total = $used['job'] * $used['seconds'] / 60;
        $parts = [];
        foreach ($units as $unit) {
            if ($unit->processor !== null) {
                $name = !$unit->isTests() || GateTools::runsUnderAnotherPhp($unit->name) ? $unit->name : ($unit->slow ? self::SLOW : self::FAST);
                $parts[$name] = ($parts[$name] ?? 0.0) + $unit->processor / 60;
            }
        }
        if ($parts !== []) {
            arsort($parts);
            $parts[self::OTHER] = max(0.0, $total - array_sum($parts));
        }

        return ['core_minutes' => round($total, 3), 'busy' => round($used['machine'] / $used['processors'], 3), 'parts' => array_map(static fn(float $part): float => round($part, 3), $parts)];
    }

    /**
     * One line when a landing cost more than a fifth more than the usual of the last fifty, with the
     * part that grew most, or an empty text.
     *
     * @param array<array-key,mixed> $entry the landing, as the history keeps it
     * @param list<array<array-key,mixed>> $before the entries before it, the newest last
     */
    public static function says(array $entry, array $before): string
    {
        $cost = self::roomy($entry);
        $landed = array_filter($before, static fn(array $one): bool => ($one['result'] ?? '') === 'landed' && self::roomy($one) !== null);
        $landed = array_slice(array_values($landed), -self::LANDINGS);
        if (($entry['result'] ?? '') !== 'landed' || $cost === null || count($landed) < self::ENOUGH) {
            return '';
        }
        $usual = self::middle(array_map(static fn(array $one): float => (float) self::roomy($one), $landed));
        if ($cost <= $usual * self::DEARER) {
            return '';
        }
        $busy = self::dearerBy((float) (self::costOf($entry)['busy'] ?? 0));
        $grew = ['part' => null, 'from' => 0.0, 'to' => 0.0];
        foreach ((array) (self::costOf($entry)['parts'] ?? []) as $part => $minutes) {
            $then = [];
            foreach ($landed as $one) {
                $parts = self::costOf($one)['parts'] ?? null;
                if (is_array($parts) && $parts !== []) {
                    $then[] = (float) ($parts[$part] ?? 0) / self::dearerBy((float) self::costOf($one)['busy']);
                }
            }
            $from = count($then) < self::ENOUGH ? null : self::middle($then);
            $to = (float) $minutes / $busy;
            if ($from !== null && $to - $from > $grew['to'] - $grew['from']) {
                $grew = ['part' => (string) $part, 'from' => $from, 'to' => $to];
            }
        }

        return sprintf(
            'This landing cost %d core-minutes where the last %d usually cost %d, with what a busy computer adds taken out of both.%s',
            (int) round($cost),
            count($landed),
            (int) round($usual),
            $grew['part'] === null ? '' : sprintf(' What grew most is %s, from %.1f to %.1f.', $grew['part'], $grew['from'], $grew['to']),
        );
    }

    /**
     * What an entry of the history cost, with what a busy computer adds taken out, or null when it does not say.
     *
     * @param array<array-key,mixed> $entry
     */
    private static function roomy(array $entry): ?float
    {
        $cost = self::costOf($entry);

        return isset($cost['core_minutes'], $cost['busy']) ? (float) $cost['core_minutes'] / self::dearerBy((float) $cost['busy']) : null;
    }

    /**
     * The cost an entry holds. One of an earlier gate says it only in the words `status` shows.
     *
     * @param array<array-key,mixed> $entry
     * @return array<array-key,mixed>
     */
    private static function costOf(array $entry): array
    {
        if (is_array($entry['cost'] ?? null)) {
            return $entry['cost'];
        }

        return preg_match('/^([\d.]+) of (\d+) processors where the whole machine used ([\d.]+)$/', (string) ($entry['processors'] ?? ''), $said) === 1 && (int) $said[2] > 0
            ? ['core_minutes' => (float) $said[1] * (float) ($entry['seconds'] ?? 0) / 60, 'busy' => (float) $said[3] / (int) $said[2]]
            : [];
    }

    /** How many times dearer the same work is while this share of the processors works. */
    private static function dearerBy(float $busy): float
    {
        return 1 + self::DEARER_BY_SHARE * max(0.0, $busy - self::ROOMY_SHARE);
    }

    /** @param non-empty-list<float> $values */
    private static function middle(array $values): float
    {
        sort($values);

        return $values[intdiv(count($values) - 1, 2)];
    }
}
