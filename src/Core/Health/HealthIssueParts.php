<?php

declare(strict_types=1);

namespace App\Core\Health;

/**
 * The things one {@see HealthIssue} names, each with the occurrence of its own fault, such as the
 * connections the row of the unavailable connections names, each with the time it became unavailable.
 *
 * A row that names several things stays one row under one key, so a Health Alert of it reads this
 * to tell which of them no alert has named yet.
 */
final readonly class HealthIssueParts
{
    /**
     * @param array<string, string> $occurrences What tells the occurrence of each part, such as the
     *                              time it began, by a key that stays the same when the part is renamed.
     * @param \Closure(non-empty-list<string>): HealthIssue $naming The same issue, naming only these parts.
     */
    public function __construct(
        public array     $occurrences,
        private \Closure $naming,
    ) {}

    /** @param non-empty-list<string> $keys */
    public function issueNaming(array $keys): HealthIssue
    {
        return ($this->naming)($keys);
    }
}
