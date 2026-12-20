<?php

declare(strict_types=1);

namespace App\Connections\Registry;

/**
 * A change of which connections the monitor holds unavailable, which Settings → Status names, as
 * the persisted ledger finds it. Only Lost and Restored are events, because events describe
 * changes Tabularr saw and it never had a connection that never answered.
 */
enum ConnectionHealthTransition
{
    /** Nothing changed. */
    case None;

    /** A connection that had answered is held unavailable. */
    case Lost;

    /** A connection the monitor had lost answers again. */
    case Restored;

    /** A connection that has never answered is held unavailable. */
    case NeverAnswered;

    /** A connection held unavailable because it had never answered answers for the first time. */
    case FirstAnswered;
}
