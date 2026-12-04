<?php

declare(strict_types=1);

namespace App\Realtime\Mercure\Presence;

/**
 * The three states an active-subscription presence lookup can resolve to.
 *
 * `Present` and `Absent` are authoritative answers from the Mercure subscriptions API.
 * `Unknown` means the query could not be answered, through an unreachable hub, an
 * authorization failure, a malformed response, or presence detection not being configured,
 * and the caller falls back to its declared {@see PresencePolicy}.
 */
enum PresenceState
{
    case Present;
    case Absent;
    case Unknown;
}
