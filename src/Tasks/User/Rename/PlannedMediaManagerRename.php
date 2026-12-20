<?php

declare(strict_types=1);

namespace App\Tasks\User\Rename;

use App\Core\Models\Result;
use App\MediaManager\Models\MediaManagerFileRename;
use App\Tasks\Batch\Results\TaskSkip;

/**
 * What a run of {@see AbstractMediaManagerRename} does with one file its media manager suggests a name
 * for: the name the file gets once it is fitted, the name that was suggested, and whether the app
 * writes it. A file that keeps its name carries why.
 */
final readonly class PlannedMediaManagerRename
{
    /** @param Result<string>|null $fitted The answer of the fit, or null when the task fits no names. */
    public function __construct(
        public MediaManagerFileRename $rename,
        public string $requestedName,
        public bool $byApp,
        public ?TaskSkip $kept = null,
        public ?Result $fitted = null,
    ) {}

    /** Whether the run gives the file another name, so its own name becomes free. */
    public function isMade(): bool
    {
        return $this->kept === null && $this->rename->skipReason === null && $this->fitted?->isFailure() !== true && $this->rename->newPath !== $this->rename->oldPath;
    }
}
