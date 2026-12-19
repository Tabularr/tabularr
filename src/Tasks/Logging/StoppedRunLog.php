<?php

declare(strict_types=1);

namespace App\Tasks\Logging;

use App\Config\SettingsRegistry;
use App\Core\Logging\JobChildLog;
use App\Core\Logging\LiveLogSink;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\NameMark;

/**
 * Keeps the log of a run whose worker is gone, from the live log every process of the run
 * wrote, because the worker held its own lines in memory and died with them.
 *
 * Stop ends a running job's worker and the processes it started, and a worker can die on its
 * own, so nothing of the run saves its log. The live log holds the same records at
 * `task_log_level`, from the worker and its children alike, plus any debug lines a viewer
 * asked for. Its last {@see SettingsRegistry::STOPPED_RUN_LOG_MAX_BYTES} are kept, with a
 * first line saying where the earlier ones are. After the copy the live log and
 * the children's file are removed.
 */
final class StoppedRunLog
{
    /** The first line of a kept log that lost its beginning to the size limit. */
    public const string CUT_LINE = '[TaskLogCapture] Earlier lines of this run are left out of this log, because they passed its size limit. The task\'s log file keeps them, unless ' . NameMark::OPEN . 'Write to Log File' . NameMark::CLOSE . ' was off for the run.';

    /** @param int $maxBytes The most of the live log kept, which a test lowers. */
    public function __construct(
        private readonly LiveLogSink $liveLogSink,
        private readonly JobChildLog $jobChildLog,
        private readonly TaskLogRepository $taskLogRepository,
        private readonly LoggerInterface $logger,
        private readonly int $maxBytes = SettingsRegistry::STOPPED_RUN_LOG_MAX_BYTES,
    ) {}

    /** Saves the run's live log as its log, and ends the live log. */
    public function keep(int $jobId): void
    {
        if ($jobId <= 0) {
            return;
        }
        $file = $this->liveLogSink->logFile($jobId);
        [$text, $cut] = $this->tail([$file . '.1', $file]);
        $text = rtrim(str_replace("\r\n", "\n", $text), "\n");
        if ($cut && $text !== '') {
            $text = self::CUT_LINE . "\n" . $text;
        }

        try {
            $this->taskLogRepository->appendJobLog($jobId, $text);
        } catch (\Throwable $e) {
            // Adapter boundary: a log that cannot be saved must not keep the stop from finishing.
            $this->logger->warning('Failed to keep the log of stopped run #' . $jobId . ': ' . $e->getMessage(), LogCategory::forClass(self::class));
        }
        $this->jobChildLog->discard($jobId);
        $this->liveLogSink->end($jobId);
    }

    /**
     * The files read as one, oldest first, keeping at most {@see $maxBytes} from the end and
     * starting at a whole line, and whether anything was left out.
     *
     * @param list<string> $paths
     * @return array{0: string, 1: bool}
     */
    private function tail(array $paths): array
    {
        $parts = [];
        $room = $this->maxBytes;
        $cut = false;
        foreach (array_reverse($paths) as $path) {
            clearstatcache(true, $path);
            $size = is_file($path) ? @filesize($path) : false;
            if ($size === false || $size === 0) {
                continue;
            }
            if ($room <= 0) {
                $cut = true;
                continue;
            }
            $start = max(0, $size - $room);
            $read = @file_get_contents($path, false, null, $start);
            if (!is_string($read)) {
                continue;
            }
            if ($start > 0) {
                $cut = true;
                $lineEnd = strpos($read, "\n");
                $read = $lineEnd === false ? '' : substr($read, $lineEnd + 1);
            }
            array_unshift($parts, $read);
            $room -= $size - $start;
        }

        return [implode('', $parts), $cut];
    }
}
