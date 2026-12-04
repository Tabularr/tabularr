<?php

declare(strict_types=1);

namespace App\MediaProcessing\Metadata\Contracts;

use App\Core\Models\Result;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;

interface MetadataProviderInterface
{
    /** @return Result<mixed> */
    public function getMetadataResult(TaskRunFile $taskRunFile): Result;

    /** @return array<string, mixed> */
    public function getMetadata(TaskRunFile $taskRunFile): array;

    public function hasCache(TaskRunFile $taskRunFile): bool;
}
