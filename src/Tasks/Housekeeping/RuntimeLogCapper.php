<?php

declare(strict_types=1);

namespace App\Tasks\Housekeeping;

use App\Config\AppDataRoot;
use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DirectoryTools;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextExtractionLauncher;
use App\MediaProcessing\Subtitles\Waveform\WaveformReadLauncher;
use App\Notifications\NotificationSenderLauncher;
use App\Tasks\Execution\WorkerBootstrapLog;
use App\Tasks\Scripts\ScriptTaskProbeLauncher;

/**
 * Caps the raw stdout logs under the runtime directory, and expires Windows' per-job ones.
 *
 * Seven of these files exist, one per detached launcher, and none is a
 * {@see \App\Core\Logging\FileLogSink} file. `runtime/worker-bootstrap.log` holds every
 * task worker's stdout, shared as one file on POSIX.
 * `runtime/background/background-runner.log` holds the always-on background runner's.
 * `runtime/migrate.log` holds the detached migration runner's.
 * `runtime/embedded-text-extract.log` holds the embedded text extraction workers'.
 * `runtime/notification-worker.log` holds the notification sender's.
 * `runtime/script-task-probe.log` holds the script task probe's.
 * `runtime/setup-webhook-job.log` holds the jobs that write the webhooks Setup adds.
 * `runtime/waveform-read.log` holds the reads of the waveforms Edit Subtitles draws.
 *
 * They are shell `>>` redirect targets, so the size cap and rotation that
 * {@see \App\Core\Logging\FileLogSink} applies never runs on them, and
 * {@see LogFilePruner} cannot reach them either, because it sweeps the log directory and
 * matches rotation archive names alone. On a production server, measured 2026-08-23,
 * `worker-bootstrap.log` reached 321 MB and grew until someone deleted it by hand.
 *
 * {@see \App\Core\Logging\ConsoleOutput} stops the flood at the source, so a healthy
 * install writes almost nothing here. This step is the backstop for the day that regresses,
 * and for output from third-party tools the app does not route.
 *
 * On Windows each worker gets its own `runtime/task-worker/worker-<jobId>.log`, because
 * {@see \App\Core\Process\DetachedProcess} hands the child a descriptor it owns and one
 * shared file would mean every concurrent worker holding the same handle. That directory
 * therefore grows by one file per job. Those expire on age. The only reader is
 * {@see \App\Tasks\Jobs\TaskJobLifecycleRepository}, which reads a job's file when it
 * reaps that job, long before the TTL.
 *
 * It owns no cadence. The Clean Up Tabularr Data schedule triggers {@see run()}.
 */
class RuntimeLogCapper
{
    /** The log of the jobs that write the webhooks Setup adds, which their launcher names too. */
    public const string SETUP_WEBHOOK_JOB_LOG = AppDataRoot::SETUP_WEBHOOK_JOB_LOG;

    public function __construct(
        private readonly DirectoryTools  $directoryTools,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Truncate oversized runtime logs, then expire Windows per-job bootstrap logs.
     *
     * @return Result<int> bytes reclaimed
     */
    public function run(): Result
    {
        $reclaimed = 0;
        $truncated = 0;

        foreach ($this->cappedLogs() as $path) {
            $size = @filesize($path);
            if ($size === false || $size <= SettingsRegistry::RUNTIME_LOG_MAX_BYTES) {
                continue;
            }

            $freed = $this->directoryTools->truncate($path);
            if ($freed < 1) {
                $this->logger->warning('Could not truncate runtime log: ' . LogText::path($path), LogCategory::forClass(self::class));
                continue;
            }

            $reclaimed += $freed;
            $truncated++;
            // This is an info line rather than a debug one. A log that needed truncating
            // means something is still writing volume that was meant to be silenced.
            $this->logger->info(sprintf(
                'Truncated the oversized runtime log %s, which had grown to %s bytes against a cap of %s.',
                LogText::path($path),
                CountFormatter::format($freed),
                CountFormatter::format(SettingsRegistry::RUNTIME_LOG_MAX_BYTES),
            ), LogCategory::forClass(self::class));
        }

        $expired = $this->expireWindowsWorkerLogs();

        return Result::successWithInt($reclaimed, sprintf(
            'Truncated %s reclaiming %s; '
            . 'expired %s.',
            CountFormatter::withNoun($truncated, 'oversized runtime log', 'oversized runtime logs'),
            CountFormatter::withNoun($reclaimed, 'byte', 'bytes'),
            CountFormatter::withNoun($expired, 'per-job bootstrap log', 'per-job bootstrap logs'),
        ), $truncated + $expired > 0 ? LogLevel::Info : LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The raw redirect targets, named explicitly.
     *
     * A glob over `runtime/*.log` would be shorter and wrong. The runtime directory also
     * holds state this must never touch, and a future file landing there would be truncated
     * by a rule nobody wrote for it.
     *
     * @return list<string>
     */
    private function cappedLogs(): array
    {
        $runtime = AppDataRoot::runtimeDir();

        return [
            $runtime . '/' . AppDataRoot::WORKER_BOOTSTRAP_LOG,
            $runtime . '/' . AppDataRoot::BACKGROUND_LOGS_FOLDER . '/' . AppDataRoot::BACKGROUND_RUNNER_LOG,
            $runtime . '/' . AppDataRoot::MIGRATE_LOG,
            $runtime . '/' . EmbeddedTextExtractionLauncher::LOG_FILE,
            $runtime . '/' . NotificationSenderLauncher::LOG_FILE,
            $runtime . '/' . ScriptTaskProbeLauncher::LOG_FILE,
            $runtime . '/' . WaveformReadLauncher::LOG_FILE,
            // App\Web\Setup\SetupWebhookJobLauncher::LOG_FILE, named here because a task names
            // nothing of the web layer, and RuntimeLogCapperTest holds the two to the same name.
            $runtime . '/' . self::SETUP_WEBHOOK_JOB_LOG,
        ];
    }

    /**
     * Delete Windows per-job bootstrap logs past their TTL, and the output files past it beside
     * every log here.
     *
     * On Windows a child writes to a `.part` file of its own beside its log, which the `cmd.exe`
     * that started it appends to the log when the child ends, as
     * {@see \App\Core\Process\NonInheritingSpawn} says. Canceling a task ends that `cmd.exe`
     * with the rest of the task's tree, so its file stays until it expires here.
     *
     * @return int how many
     */
    private function expireWindowsWorkerLogs(): int
    {
        $directory = WorkerBootstrapLog::windowsDirectory();
        $paths = [
            ...(array) glob($directory . DIRECTORY_SEPARATOR . 'worker-*.log'),
            ...(array) glob($directory . DIRECTORY_SEPARATOR . 'worker-*.log.*.part'),
        ];
        foreach ($this->cappedLogs() as $log) {
            array_push($paths, ...(array) glob($log . '.*.part'));
        }

        $cutoff = time() - SettingsRegistry::WORKER_BOOTSTRAP_LOG_TTL_SECONDS;
        $deleted = 0;

        foreach ($paths as $path) {
            if (!is_string($path) || !is_file($path)) {
                continue;
            }
            $mtime = @filemtime($path);
            if ($mtime === false || $mtime >= $cutoff) {
                continue;
            }
            if (@unlink($path)) {
                $deleted++;
                continue;
            }
            $this->logger->debug('Could not delete expired worker log: ' . LogText::path($path), LogCategory::forClass(self::class));
        }

        if ($deleted > 0) {
            $this->logger->debug('Expired ' . CountFormatter::withNoun($deleted, 'per-job bootstrap log', 'per-job bootstrap logs') . '.', LogCategory::forClass(self::class));
        }

        return $deleted;
    }
}
