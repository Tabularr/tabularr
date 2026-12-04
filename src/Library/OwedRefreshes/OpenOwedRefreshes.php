<?php

declare(strict_types=1);

namespace App\Library\OwedRefreshes;

/**
 * Every owed refresh the user has not dismissed, and the ids of every live library.
 *
 * The library ids let a caller tell a refresh owed by every library from one owed by a few.
 */
final readonly class OpenOwedRefreshes
{
    /**
     * @param list<OpenOwedRefresh> $refreshes  in migration step order
     * @param list<int>             $libraryIds every live library with a path
     */
    public function __construct(
        public array $refreshes,
        public array $libraryIds,
    ) {}

    public function isEmpty(): bool
    {
        return $this->refreshes === [];
    }
}
