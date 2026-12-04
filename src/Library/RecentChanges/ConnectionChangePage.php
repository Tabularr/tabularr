<?php

declare(strict_types=1);

namespace App\Library\RecentChanges;

/**
 * A connection's answer to one {@see ConnectionChangeQuery}.
 *
 * An answer that is not complete holds the changes read before the read stopped, and its state
 * says where the next read goes on. The cursor then keeps its moment, so the next read asks for
 * the same changes and starts where this one stopped.
 *
 * An answer with `$savedAgain` says the server saved most of what it holds again, so it holds
 * no change, and the run reads those libraries once and moves the cursor to `$through`.
 */
final readonly class ConnectionChangePage
{
    /**
     * @param list<ConnectionChange> $changes
     * @param int|null $through the moment in the service's clock the answer covers, or null to take the newest change's stamp
     * @param array<string, string> $state what the adapter keeps for its next read
     * @param bool $complete whether the answer holds every change since the moment
     * @param SavedLibraries|null $savedAgain the libraries of a server that saved most of what it holds again
     */
    public function __construct(
        public array $changes,
        public ?int $through = null,
        public array $state = [],
        public bool $complete = true,
        public ?SavedLibraries $savedAgain = null,
    ) {}
}
