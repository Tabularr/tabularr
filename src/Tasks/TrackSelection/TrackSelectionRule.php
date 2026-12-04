<?php

declare(strict_types=1);

namespace App\Tasks\TrackSelection;

/** Holds the run-wide role and source-position groups without changing track identities. */
final readonly class TrackSelectionRule
{
    /**
     * @param list<string> $requiredRoles
     * @param list<string> $excludedRoles
     * @param list<string> $positions
     */
    public function __construct(public array $requiredRoles = [], public array $excludedRoles = [], public array $positions = []) {}

    public function isActive(): bool
    {
        return $this->requiredRoles !== [] || $this->excludedRoles !== [] || $this->positions !== [];
    }
}
