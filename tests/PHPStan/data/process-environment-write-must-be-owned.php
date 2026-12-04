<?php

declare(strict_types=1);

namespace App\Fixture\ProcessEnvironment;

final class EnvironmentOwner
{
    public function publish(int $jobId): void
    {
        putenv('TASK_JOB_ID=' . $jobId);
    }
}

final class RunStateWriter
{
    public function remember(string $gates): void
    {
        putenv('TASK_SCAN_GATES=' . $gates);
        \putenv('TASK_SCAN_GATES');
    }

    public function read(): string|false
    {
        return getenv('TASK_SCAN_GATES');
    }
}

function helper(): void
{
    PUTENV('LOOSE=1');
}
