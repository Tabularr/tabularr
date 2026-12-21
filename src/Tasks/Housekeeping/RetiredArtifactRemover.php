<?php

declare(strict_types=1);

namespace App\Tasks\Housekeeping;

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DirectoryTools;
use Closure;

/**
 * Removes files and directories left behind by components this app no longer has.
 *
 * `bin/scheduler.php` and `bin/library-watcher.php` were merged into the single
 * `bin/background-runner.php` process. Their output locations were not cleaned up by that
 * change and nothing else revisits them. Those are the raw stdout redirect directories
 * `runtime/scheduler/` and `runtime/watcher/`, and the per-script logs `logs/scheduler.log`
 * and `logs/library-watcher.log`.
 *
 * The rest of the housekeeping does not reliably remove the two log files. {@see LogFilePruner}
 * expires a live `.log` name only when its first line is in the app's own format and it sat
 * idle past the retention, and {@see \App\Core\Logging\FileLogSink} rotates only a file it is
 * writing, which nothing is. They were 38 MB and 6.2 MB on a production server, frozen.
 *
 * This ships as code rather than a one-off deletion because every install upgraded across
 * that merge carries them, not just the developer's. A cleanup that ran on one machine
 * would leave the same dead weight on every other one, and no other mechanism would notice.
 *
 * The list holds exact names and never a pattern. A glob over `logs/*.log` for files
 * nothing writes any more cannot distinguish a retired component's log from the log of a
 * task that has not run this month.
 *
 * It owns no cadence. The Clean Up Tabularr Data schedule triggers {@see run()}.
 */
class RetiredArtifactRemover
{
    /** Directories under the runtime root that belonged to retired processes. */
    private const array RETIRED_RUNTIME_DIRS = [AppDataRoot::RETIRED_SCHEDULER_FOLDER, AppDataRoot::RETIRED_WATCHER_FOLDER];

    /** Per-script logs of retired processes, relative to the log directory. */
    private const array RETIRED_LOGS = AppDataRoot::RETIRED_LOGS;

    /** @var Closure(): int */
    private readonly Closure $now;

    /**
     * The clock is optional so a test can hold "now" still across the file it ages and the
     * sweep that judges it. PHP-DI leaves an optional parameter at its default.
     *
     * @param (callable(): int)|null $now Wall-clock seconds since the epoch.
     */
    public function __construct(
        private readonly Config          $config,
        private readonly DirectoryTools  $directoryTools,
        private readonly LoggerInterface $logger,
        ?callable $now = null,
    ) {
        $this->now = $now !== null ? Closure::fromCallable($now) : static fn(): int => time();
    }

    /**
     * @return Result<int> entries removed
     */
    public function run(): Result
    {
        $cutoff = ($this->now)() - SettingsRegistry::RETIRED_ARTIFACT_MIN_AGE_SECONDS;
        $removed = 0;

        $runtime = AppDataRoot::runtimeDir();
        foreach (self::RETIRED_RUNTIME_DIRS as $name) {
            $path = $runtime . DIRECTORY_SEPARATOR . $name;
            if (!is_dir($path)) {
                continue;
            }

            $newest = $this->directoryTools->newestMtime($path);
            if ($newest !== null && $newest >= $cutoff) {
                $this->logger->debug('Still recently written, leaving: ' . LogText::path($path), LogCategory::forClass(self::class));
                continue;
            }

            if ($this->directoryTools->deleteTree($path)['removed']) {
                $removed++;
                $this->logger->info('Removed retired runtime folder: ' . LogText::path($path), LogCategory::forClass(self::class));
                continue;
            }

            $this->logger->warning('Could not fully remove: ' . LogText::path($path), LogCategory::forClass(self::class));
        }

        $logDir = rtrim($this->config->getLogDir(), '/');
        if ($logDir !== '' && is_dir($logDir)) {
            foreach (self::RETIRED_LOGS as $name) {
                $path = $logDir . DIRECTORY_SEPARATOR . $name;
                if (!is_file($path)) {
                    continue;
                }

                $mtime = @filemtime($path);
                if ($mtime !== false && $mtime >= $cutoff) {
                    $this->logger->debug('Still recently written, leaving: ' . LogText::path($path), LogCategory::forClass(self::class));
                    continue;
                }

                if (@unlink($path)) {
                    $removed++;
                    $this->logger->info('Removed retired log: ' . LogText::path($path), LogCategory::forClass(self::class));
                    continue;
                }

                $this->logger->warning('Could not remove retired log: ' . LogText::path($path), LogCategory::forClass(self::class));
            }
        }

        return Result::successWithInt($removed, sprintf(
            'Removed %s.',
            CountFormatter::withNoun($removed, 'retired artifact', 'retired artifacts'),
        ), $removed > 0 ? LogLevel::Info : LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
