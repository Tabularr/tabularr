<?php

declare(strict_types=1);

namespace Tests\Support\Tasks;

use App\Core\Logging\JobChildLog;
use App\Core\Logging\LiveLogSink;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\SystemMonotonicClock;
use App\Tasks\Logging\StoppedRunLog;
use App\Tasks\Logging\TaskLogRepository;
use Tests\Support\Logging\SpyLogger;

/** Builds a {@see StoppedRunLog} for a test that constructs what stops or reaps a run. */
final class StoppedRunLogs
{
    /**
     * A log over `$directory`, which saves to `$repository`, or to one that stores nothing when
     * none is given. With no directory it reads a folder that does not exist, so it keeps
     * nothing and creates nothing.
     */
    public static function inDirectory(?string $directory = null, ?TaskLogRepository $repository = null, ?LoggerInterface $logger = null, ?int $maxBytes = null): StoppedRunLog
    {
        $directory ??= sys_get_temp_dir() . '/stopped-run-log-' . bin2hex(random_bytes(6));
        $repository ??= new RecordingTaskLogRepository();

        return $maxBytes === null
            ? new StoppedRunLog(new LiveLogSink(new SystemMonotonicClock(), $directory), new JobChildLog($directory), $repository, $logger ?? new SpyLogger())
            : new StoppedRunLog(new LiveLogSink(new SystemMonotonicClock(), $directory), new JobChildLog($directory), $repository, $logger ?? new SpyLogger(), $maxBytes);
    }
}
