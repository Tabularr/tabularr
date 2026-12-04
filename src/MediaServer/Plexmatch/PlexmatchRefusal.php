<?php

declare(strict_types=1);

namespace App\MediaServer\Plexmatch;

/** Why a series gets no `.plexmatch`, or keeps the one it has. */
enum PlexmatchRefusal: string
{
    case NotSeries = 'not_series';
    case NotInPlex = 'not_in_plex';
    case ReadsNfo = 'reads_nfo';
    case OrderFits = 'order_fits';
    case AnotherOrderFits = 'another_order_fits';
    case NotTmdbOrder = 'not_tmdb_order';
    case OrdersDiffer = 'orders_differ';
    case OrdersUnread = 'orders_unread';
    case NoLines = 'no_lines';
    case SomeoneElses = 'someone_elses';
    case WatchHistoryNotAllowed = 'watch_history_not_allowed';
    case Busy = 'busy';
    case Current = 'current';
    case NoneWritten = 'none_written';
    case WaitsForARefresh = 'waits_for_a_refresh';

    /** Whether the series is as it should be, rather than one the task cannot serve. */
    public function isDone(): bool
    {
        return $this === self::OrderFits || $this === self::Current || $this === self::NoneWritten;
    }
}
