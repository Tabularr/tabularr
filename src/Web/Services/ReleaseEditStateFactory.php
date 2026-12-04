<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Library\Release\ReleaseFacts;
use App\MediaManager\Models\MediaManagerReleaseSelection;

/** Builds release edit state from request-local values. */
final class ReleaseEditStateFactory
{
    /** @param array<int, string> $paths
     * @param array<int, array{facts: ReleaseFacts, parsed_from: string}> $local
     */
    public function create(array $paths, array $local, MediaManagerReleaseSelection $remote): ReleaseEditState
    {
        return new ReleaseEditState($paths, $local, $remote);
    }
}
