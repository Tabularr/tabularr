<?php

declare(strict_types=1);

namespace App\MediaProcessing\Metadata\Contracts;

use App\Core\Models\Result;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;

interface MetadataProviderInterface
{
    /** @return Result<mixed> */
    public function getMetadataResult(TaskRunFile $taskRunFile): Result;

    public function hasCache(TaskRunFile $taskRunFile): bool;
}
