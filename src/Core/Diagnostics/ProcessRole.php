<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

/**
 * Which part of the app a measured process is running.
 *
 * It is derived from the `bin/` entry point in the process's cmdline, which is the one thing
 * every app process advertises about itself to the operating system. That is why discovery
 * finds a process nobody recorded a PID for: a hand-run `bin/library-scan.php` consumes
 * memory as a queued job does.
 */
enum ProcessRole: string
{
    /** The FrankenPHP or php-server process serving HTTP, which is always the measuring process. */
    case Web = 'web';

    case TaskWorker = 'task-worker';

    /**
     * The one always-on background process, running scheduling and filesystem watching in a
     * single loop. It covers what the separate `scheduler` and `watcher` roles named, and a
     * memory panel listing those separately would describe processes that do not exist.
     */
    case Background = 'background';

    case MediaInfoWorker = 'mediainfo-worker';
    case LibraryScan = 'library-scan';

    /**
     * One enrichment lane of a running library scan, which is a `bin/scan-enrich.php` child.
     * Its argument is the lane's connection type, which the row shows as that type's name.
     */
    case ScanLane = 'scan-lane';

    /** An app process whose entry point has no case of its own, such as bin/run.php. */
    case Cli = 'cli';

    /**
     * Maps a `bin/` script filename to its role.
     *
     * An unknown script lands on Cli rather than being dropped, because a process running
     * out of this app's bin/ directory is the app's memory whether or not this enum names
     * it.
     */
    public static function fromScript(string $scriptFilename): self
    {
        return match ($scriptFilename) {
            'task-worker.php'        => self::TaskWorker,
            'background-runner.php'  => self::Background,
            'mediainfo-sync.php'     => self::MediaInfoWorker,
            'library-scan.php'       => self::LibraryScan,
            'scan-enrich.php'        => self::ScanLane,
            default                  => self::Cli,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Web             => 'Web server',
            self::TaskWorker      => 'Task worker',
            self::Background      => 'Background runner',
            self::MediaInfoWorker => 'MediaInfo worker',
            self::LibraryScan     => 'Library scan',
            self::ScanLane        => 'Scan lane',
            self::Cli             => 'CLI',
        };
    }

    /**
     * What this process does, in one line, for the memory-widget row tooltip.
     */
    public function description(): string
    {
        return match ($this) {
            self::Web             => 'Pages and API requests are served by the HTTP process.',
            self::TaskWorker      => 'Runs one queued task at a time, a system task such as a library scan or a task a person started, and ends when no queued task is left for it.',
            self::Background      => 'Due schedules run and filesystem events become targeted scans in this always-on process.',
            self::MediaInfoWorker => 'Files are probed with MediaInfo / ffprobe.',
            self::LibraryScan     => 'The filesystem is walked by a running library scan.',
            self::ScanLane        => 'One connection type is read for a running library scan, beside the scan itself.',
            self::Cli             => 'A one-off CLI command runs from Tabularr\'s bin/ folder.',
        };
    }
}
