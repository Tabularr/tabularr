<?php

declare(strict_types=1);

/**
 * How long a landing still takes, from how long the last ones took for the steps that are ahead.
 *
 * A landing runs through four steps. It prepares the merge, runs the checks, runs what failed again
 * and asks the target branch about it, and moves the target branch. The history keeps the seconds of
 * each step, so the time left is what the middle one of the last landings took for the steps this one
 * has not finished, less what it has spent on them. A landing of an older gate kept no steps, and
 * while no other is there, the time left is that of a landing as a whole.
 */
final class GateProgress
{
    private const string PREPARING = 'preparing';
    private const string CHECKS = 'checks';
    private const string FAILURES = 'failures';
    private const string MOVING = 'moving';
    private const array STEPS = [self::PREPARING, self::CHECKS, self::FAILURES, self::MOVING];
    /** How many of the last landings say how long a step takes. */
    private const int LANDINGS = 10;
    /** A step may be stuck once it took more than this many times what it ever took, and this many seconds more. */
    private const int STUCK_TIMES = 2;
    private const int STUCK_SECONDS = 300;

    /**
     * The step a landing is in while it does what a phase names. What it prepares once the checks
     * have begun, it prepares for a failure that runs again.
     *
     * @param array<array-key,mixed> $spent the seconds of each step so far
     */
    public static function stepOf(string $phase, array $spent): string
    {
        return match (true) {
            $phase === 'checks' => self::CHECKS,
            str_starts_with($phase, 'moving ') => self::MOVING,
            str_starts_with($phase, 'running '), str_starts_with($phase, 'asking '), isset($spent[self::CHECKS]) => self::FAILURES,
            default => self::PREPARING,
        };
    }

    /**
     * What a landing says of itself with the seconds of its phase added to its step.
     *
     * @param array<array-key,mixed> $run
     * @return array<string,float>
     */
    public static function spent(array $run, float $now): array
    {
        $spent = [];
        foreach (self::STEPS as $step) {
            if (is_numeric($run['steps'][$step] ?? null)) {
                $spent[$step] = (float) $run['steps'][$step];
            }
        }
        if (isset($run['phase'], $run['phase_at'])) {
            $step = self::stepOf((string) $run['phase'], $spent);
            $spent[$step] = ($spent[$step] ?? 0.0) + max(0.0, $now - (float) $run['phase_at']);
        }

        return $spent;
    }

    /**
     * How many seconds a landing still takes, what to say of it, and whether it may be stuck. The
     * seconds are null when no landing is on record or when it may be stuck.
     *
     * @param array<array-key,mixed> $run what the landing says of itself
     * @param list<array<array-key,mixed>> $history the landings on record, the newest last
     * @return array{left: float|null, says: string, stuck: bool}
     */
    public static function of(array $run, array $history, float $now): array
    {
        $spent = self::spent($run, $now);
        $step = self::stepOf((string) ($run['phase'] ?? ''), (array) ($run['steps'] ?? []));
        $landed = array_values(array_filter($history, static fn(array $entry): bool => ($entry['result'] ?? '') === 'landed'));
        $stepped = array_slice(array_values(array_filter($landed, static fn(array $entry): bool => is_array($entry['steps'] ?? null))), -self::LANDINGS);
        if ($stepped === []) {
            $took = max(0.0, $now - (float) ($run['started_at'] ?? $now));
            $usual = self::whole($history);
            $longest = $landed === [] ? 0.0 : max(array_map(static fn(array $entry): float => (float) ($entry['seconds'] ?? 0), $landed));

            return $usual === null ? ['left' => null, 'says' => '', 'stuck' => false] : self::say('this landing', $took, $longest, $usual, max(0.0, $usual - $took));
        }
        $left = 0.0;
        $usual = [];
        foreach (self::STEPS as $index => $name) {
            $usual[$name] = self::middle(array_map(static fn(array $entry): float => (float) ($entry['steps'][$name] ?? 0), $stepped));
            // A failure can run again in the middle of the checks, so only the preparing is known to be over.
            $over = ($name === self::PREPARING && $step !== self::PREPARING) || ($step === self::MOVING && $index < 3);
            $left += $over ? 0.0 : max(0.0, $usual[$name] - ($spent[$name] ?? 0.0));
        }
        // One that was stopped or killed may have been stuck, so it says nothing of how long a step takes.
        $ever = array_map(
            static fn(array $entry): float => in_array($entry['result'] ?? '', ['landed', 'rejected'], true) ? (float) ($entry['steps'][$step] ?? 0) : 0.0,
            $history,
        );

        return self::say('this step', $spent[$step] ?? 0.0, max([0.0, ...$ever]), $usual[$step], $left);
    }

    /**
     * How long a landing takes as a whole, or null when none is on record.
     *
     * @param list<array<array-key,mixed>> $history
     */
    public static function whole(array $history): ?float
    {
        $landed = array_slice(array_values(array_filter($history, static fn(array $entry): bool => ($entry['result'] ?? '') === 'landed')), -self::LANDINGS);

        return $landed === [] ? null : self::middle(array_map(static fn(array $entry): float => (float) ($entry['seconds'] ?? 0), $landed));
    }

    /** A time as a rough one, because it is an estimate. */
    public static function roughly(float $seconds): string
    {
        return $seconds < 60 ? 'less than a minute' : 'about ' . (int) ceil($seconds / 60) . ' min';
    }

    /** @return array{left: float|null, says: string, stuck: bool} */
    private static function say(string $what, float $took, float $longest, float $usual, float $left): array
    {
        if ($longest > 0 && $took > self::STUCK_TIMES * $longest && $took > $longest + self::STUCK_SECONDS) {
            return ['left' => null, 'says' => $what . ' has run for ' . gate_seconds($took) . ', and the longest on record took ' . gate_seconds($longest) . ', so the landing may be stuck', 'stuck' => true];
        }
        $late = $took - $usual;

        return ['left' => $left, 'says' => self::roughly($left) . ' left' . ($late >= 60 ? ', and ' . $what . ' has run ' . gate_seconds($late) . ' longer than it usually does' : ''), 'stuck' => false];
    }

    /** @param non-empty-list<float> $seconds */
    private static function middle(array $seconds): float
    {
        sort($seconds);

        return $seconds[intdiv(count($seconds) - 1, 2)];
    }
}
