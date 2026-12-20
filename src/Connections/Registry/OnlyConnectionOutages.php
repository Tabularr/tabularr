<?php

declare(strict_types=1);

namespace App\Connections\Registry;

/**
 * Says that a run's only problem was connections it could not read, and which of them the
 * connection monitor did not hold unavailable when the run ended.
 *
 * Settings → Status names a connection the monitor holds, so a run with none waiting is no problem
 * of its own. The monitor holds a connection after two failed probes about five minutes apart, so a
 * run can meet an outage before the monitor has found it. Such a run waits for each of these
 * connections, and Status counts it until the monitor has held every one of them unavailable for
 * the outage the run met. docs/HEALTH.md "Failed tasks" states the rule.
 */
final readonly class OnlyConnectionOutages
{
    /** @param list<UnreadConnection> $waiting the connections the monitor did not hold yet */
    public function __construct(public array $waiting = []) {}

    /**
     * Two parts of one run as one, or null when either part met another problem. A connection both
     * name waits from the first time the run met it.
     */
    public static function both(?self $one, ?self $other): ?self
    {
        if ($one === null || $other === null) {
            return null;
        }
        $waiting = [];
        foreach ([...$one->waiting, ...$other->waiting] as $connection) {
            $known = $waiting[$connection->id] ?? null;
            if ($known === null || strcmp($connection->metAt, $known->metAt) < 0) {
                $waiting[$connection->id] = $connection;
            }
        }

        return new self(array_values($waiting));
    }
}
