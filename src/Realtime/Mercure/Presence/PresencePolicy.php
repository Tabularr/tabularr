<?php

declare(strict_types=1);

namespace App\Realtime\Mercure\Presence;

/**
 * The caller-selected failure policy applied when presence is unknown.
 *
 * Both policies suppress a publish when a consumer is known to be absent, so a task with no
 * relevant subscriber emits no per-consumer Mercure POSTs. They differ only on the `Unknown`
 * state.
 *
 * `FailOpen` publishes when presence is present or unknown, and skips only when the consumer
 * is known absent. It carries delivery that must not be dropped when the hub cannot be
 * probed: required row mutations and task-monitor outcomes.
 *
 * `FailClosed` publishes only when the consumer is known present, and skips on absent or
 * unknown. It carries optional decoration such as media badges, where a missed query should
 * suppress rather than risk a publish storm.
 */
enum PresencePolicy
{
    case FailOpen;
    case FailClosed;

    /**
     * Whether a publish is permitted for the resolved presence state.
     */
    public function permitsPublish(PresenceState $state): bool
    {
        return match ($this) {
            self::FailOpen   => $state !== PresenceState::Absent,
            self::FailClosed => $state === PresenceState::Present,
        };
    }
}
