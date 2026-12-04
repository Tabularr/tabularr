<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Utils\ResultHandler;
use App\Library\ValueObjects\ScanGates;

/**
 * Queues one Get Latest from a metadata provider over every library, when a connection to it is
 * added. The run waits in the task queue, where the user may cancel it.
 */
class MetadataProviderBackfill
{
    public function __construct(
        private readonly LibraryScanService $libraryScanService,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** The queued task's name, or '' when nothing was queued. */
    public function queue(string $type): string
    {
        $launched = $this->libraryScanService->launchForLibraries(null, ScanGates::forcePopulateMetadataProvider($type), null, 'auto')
            ->log($this->resultHandler, __METHOD__);

        return $launched->isSuccess() ? $launched->getValue()->taskName : '';
    }
}
