<?php

declare(strict_types=1);

namespace App\Tasks\Housekeeping;

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Core\Diagnostics\DirectorySizeReport;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DirectoryTools;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;
use App\Library\Cleanup\TrashLocations;

/**
 * Measures the app's data directories and stores the result for Settings, Status and the
 * trash-size health check.
 *
 * It runs last in Clean Up Tabularr Data, so the numbers describe what is left after the
 * sweeps rather than the high-water mark before them.
 *
 * The measuring happens here rather than where it is displayed. The trash directory sits on
 * the media filesystem, is user-controlled, and can hold an entire library's worth of
 * files. The reference one is measured in terabytes. Walking that on a page render, or
 * inside a {@see \App\Core\Health\HealthCheck} behind the topbar badge, would hang the app.
 * A scheduled task is the only place the walk belongs, and everything else reads
 * {@see DirectorySizeReport}.
 *
 * Trash is measured in full, including directories this app did not create.
 * `Trash/Sonarr` and `Trash/Radarr` are somebody else's files, and
 * {@see TrashRetentionSweeper} is forbidden from touching them. They are still counted
 * here, deliberately. The question this answers is how much disk the trash directory is
 * using, which is a question about the directory rather than about ownership. A number that
 * excluded most of the tree without saying so would be worse than no number, because the
 * user would compare it against their disk usage and conclude the app was lying.
 */
class DirectorySizeMeter
{
    public function __construct(
        private readonly Config              $config,
        private readonly DirectoryTools      $directoryTools,
        private readonly DirectorySizeReport $report,
        private readonly LoggerInterface     $logger,
        private readonly TrashLocations      $trashLocations,
    ) {}

    /**
     * @return Result<int> directories measured
     */
    public function run(): Result
    {
        $measured = [];

        foreach ($this->targets() as $key => $target) {
            [$label, $path] = $target;
            if ($key !== 'trash' && ($path === '' || !is_dir($path))) {
                continue;
            }

            $paths = $key === 'trash' ? $this->trashLocations->measuredRoots() : [$path];
            $stats = ['bytes' => 0, 'files' => 0, 'complete' => true];
            $missing = [];
            foreach ($paths as $measuredPath) {
                if (!is_dir($measuredPath)) {
                    $stats['complete'] = false;
                    $missing[] = $measuredPath;
                    continue;
                }
                $part = $this->directoryTools->measure($measuredPath);
                $stats['bytes'] += $part['bytes'];
                $stats['files'] += $part['files'];
                $stats['complete'] = $stats['complete'] && $part['complete'];
            }
            $measured[] = [
                'key'      => $key,
                'label'    => $label,
                'path'     => $path,
                'bytes'    => $stats['bytes'],
                'files'    => $stats['files'],
                'complete' => $stats['complete'],
            ];

            if ($missing !== []) {
                $this->logger->warning(sprintf(
                    '%s could not be measured, because the folder is not there. Reconnect its drive or share, '
                    . 'or change the folder under ' . NameMark::of(SettingsPath::Trash->value) . '.',
                    ListWords::firstAndMore($missing),
                ), LogCategory::forClass(self::class));
            } elseif (!$stats['complete']) {
                $this->logger->warning(sprintf(
                    'The size of %s is at least what ' . NameMark::of(SettingsPath::Status->value) . ' shows, because it holds too many files to measure in full.',
                    ListWords::firstAndMore($paths),
                ), LogCategory::forClass(self::class));
            }
        }

        $written = $this->report->write($measured, time());
        if ($written->isFailure()) {
            return $written;
        }

        return Result::successWithInt(count($measured), sprintf(
            'Measured %s.',
            CountFormatter::withNoun(count($measured), 'data folder', 'data folders'),
        ), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class))->withCause($written);
    }

    /**
     * The directories worth reporting, keyed by a stable slug the views and the health
     * check reference.
     *
     * `databases` is included even though nothing here sweeps it. The panel answers where
     * the disk is going, and a 5.7 GB library database is usually the answer people are
     * looking for.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    private function targets(): array
    {
        $root = AppDataRoot::resolve();

        return [
            'databases' => ['Databases', $this->config->getDbDir()],
            'logs'      => ['Logs', $this->config->getLogDir()],
            'backups'   => ['Backups', $this->config->getDbBackupDir()],
            'runtime'   => ['Runtime', AppDataRoot::runtimeDir()],
            // The app's own scratch, which is all this directory holds. A media output temp
            // lives beside the file it replaces under the default placement, so there is no
            // one directory to measure for it. Settings, Status reports the outstanding
            // output temps from the ledger instead.
            'temp'      => ['Temp', $this->config->getTempDir()],
            'transcode' => ['Transcode', $this->config->getTranscodeDir()],
            'cache'     => ['Cache', $root . DIRECTORY_SEPARATOR . 'cache'],
            'trash'     => ['Trash', $this->trashLocations->configuredRoot()],
        ];
    }
}
