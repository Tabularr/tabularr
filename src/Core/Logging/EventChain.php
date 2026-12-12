<?php

declare(strict_types=1);

namespace App\Core\Logging;

/**
 * Ties the Events row of a logged Result to the rows its causes already made, so one cause chain
 * is one row on the Events page while every layer keeps its own log line.
 *
 * {@see \App\Core\Utils\ResultHandler} gives each Result it logs at warning or error a key, and
 * a Result whose causes were logged that way first names their keys as `$folds`.
 * {@see \App\Core\Events\EventBuffer} then puts this line's row in the place of theirs.
 */
final readonly class EventChain
{
    /**
     * @param string $key The key of the row this line makes.
     * @param list<string> $folds The keys of the rows its causes made, which this row replaces.
     */
    public function __construct(
        public string $key,
        public array $folds = [],
    ) {}
}
