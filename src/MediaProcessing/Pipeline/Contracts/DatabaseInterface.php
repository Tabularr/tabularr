<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Contracts;

use App\Core\Models\Result;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;

interface DatabaseInterface
{
    /** @return Result<int> the inserted or updated row id */
    public function add(TaskRunFile $taskRunFile, string $json): Result;

    /** @return Result<bool> whether a matching row exists */
    public function exists(TaskRunFile $taskRunFile): Result;

    /**
     * @param array<string, mixed> $data
     * @return Result<null>
     */
    public function update(TaskRunFile $taskRunFile, array $data): Result;

    /** @return Result<null> */
    public function delete(TaskRunFile $taskRunFile): Result;

    /** @return Result<null> */
    public function optimize(): Result;
}
