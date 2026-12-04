<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Contracts;

use App\Core\Models\Result;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;

interface RemuxProcessorInterface
{
    public function setIsDryRun(bool $isDryRun): void;

    public function setIsIgnoreErrors(bool $ignoreErrors): void;


    public function setFinalize(bool $finalize): void;

    /**
     * Copies the file into a new one. A source that cannot be read whole is a failure. A repair
     * keeps what could be read, and its value says what is missing, or is '' for a whole source.
     *
     * @return Result<string>
     */
    public function remux(TaskRunFile $taskRunFile, bool $isRepair = false): Result;

    /** @return Result<string> */

    public function finalize(TaskRunFile $taskRunFile): Result;

    public function cleanup(): void;
}
