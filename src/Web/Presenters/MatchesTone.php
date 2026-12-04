<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * How a count of Metadata Matches reads: one that waits for the person, in the accent, one that is
 * something to worry about, a media server that shows files as the wrong episode, in the warning
 * color, or one that needs nothing, muted.
 */
enum MatchesTone: string
{
    case Wait = 'wait';
    case Worry = 'worry';
    case Quiet = '';

    /** Whether the count waits for the person, which counts it in its step's waiting count. */
    public function waits(): bool
    {
        return $this !== self::Quiet;
    }

    /** The class that colors a count of this tone, or '' for a quiet one. */
    public function stateClass(): string
    {
        return $this === self::Quiet ? '' : 'is-' . $this->value;
    }
}
