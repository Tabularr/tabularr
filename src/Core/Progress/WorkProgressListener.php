<?php

declare(strict_types=1);

namespace App\Core\Progress;

/**
 * The one contract a long-running service uses to report how far along it is, without
 * knowing anything about the caller that launched it.
 *
 * A service that loops over a countable set of work units such as files, titles or sections
 * is observed by a task runner, a CLI or a test through the same call. Without it each
 * service invents its own `?callable` shape and each caller hand-rolls percent arithmetic.
 *
 * An implementation is cheap and tolerates being called from a hot loop, because
 * `advance()` runs inside one. Throttling, formatting and I/O belong in the listener, as in
 * {@see \App\Library\Scanner\ScanProgressReporter}, rather than in the service doing
 * the work. A service assumes nothing about what the listener does, and
 * {@see NullWorkProgress} is always a valid argument.
 */
interface WorkProgressListener
{
    /**
     * Reports progress through a unit of work.
     *
     * @param int    $done   Units finished so far (monotonic within one phase).
     * @param int    $total  Total units, or 0 when the total is not knowable.
     * @param string $detail Optional short note about the current unit, such as a path, a
     *                       title or a section name. May be ''.
     */
    public function advance(int $done, int $total, string $detail = ''): void;

    /**
     * Describes active work that does not complete one of the parent operation's countable
     * units.
     *
     * It is for a nested API walk, such as resolving one title through hundreds of provider
     * records. The detail proves liveness without advancing the parent's completed-unit
     * count.
     *
     * `$unitFraction`, from 0 to 1, is how far into the current unit that work has got, and
     * it exists because liveness in the text is not a bar that moves. A media-server phase
     * counts libraries, so a music library is one countable unit that takes about 593 paged
     * requests to cross. In one measured scan the description ticked over the whole time
     * while the percent sat still for 31 minutes on Jellyfin and 56 on Emby. Supplying the
     * fraction lets the listener spend the current unit's share of the bar smoothly rather
     * than in one jump at the end.
     *
     * It is an estimate inside one unit and never a completion. A listener treats it as
     * monotone within the unit, and does not let it complete the unit, cross a phase
     * boundary, or stand in for {@see advance()}. The default of 0.0 means the caller has no
     * estimate, which is what a caller proving liveness alone sends.
     *
     * `$count` is the walk's own count inside the current unit, such as the tracks of one music
     * library, for a listener with a count cell, which draws it there and the count's label as
     * the message. `$detail` still holds the whole line, count and all, for a listener that
     * shows only text. A note without a count ends the count of the note before it.
     */
    public function note(string $detail, float $unitFraction = 0.0, ?ProgressCount $count = null): void;
}
