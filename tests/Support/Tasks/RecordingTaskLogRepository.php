<?php

declare(strict_types=1);

namespace Tests\Support\Tasks;

use App\Tasks\Logging\TaskLogRepository;

/** A task log repository that records each log appended to it and stores nothing. */
final class RecordingTaskLogRepository extends TaskLogRepository
{
    /** @var list<array{int, string}> Each append, as job id and log text. */
    public array $appended = [];

    /** @noinspection PhpMissingParentConstructorInspection A real repository opens a database. */
    public function __construct() {}

    #[\Override]
    public function appendJobLog(int $jobId, string $rawOutput): void
    {
        $this->appended[] = [$jobId, $rawOutput];
    }
}
