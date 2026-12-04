<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Library\Models\ScanStats;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanStart;

class LibraryScanRunner
{
    public function __construct(
        private readonly LibraryScanner                  $libraryScanner,
        private readonly MediaManagerQuickSyncRunner       $mediaManagerQuickSyncRunner,
        private readonly LoggerInterface                 $logger,
    ) {}

    /**
     * The scan's failure is passed up rather than logged and dropped, and on success the
     * stats it produced ride along.
     *
     * A caller that only saw a logged error would finalize its job as `completed` and exit
     * 0. A scan of a path that does not exist is that case, and the CLI would
     * report a clean run over a library it never opened.
     *
     * The stats ride along for the same reason. A caller without them finalizes its job
     * with nothing to say, and a run that refused every file it walked closes as an
     * unremarkable success. See {@see \App\Library\Scanner\ScanOutcomeSentence}.
     *
     * The failure is the scan's own, unlogged, so the caller can tell a scope with nothing
     * to open from a fault and log each at its own level.
     *
     * @return Result<ScanStats|null>
     */
    public function run(ScanGates $gates, ?string $directoryPrefix = null): Result
    {
        $this->logger->debug('run: directoryPrefix=' . ($directoryPrefix ?? 'ALL'), LogCategory::forClass(self::class));

        // Only a command line runs this, and whoever typed the command asked for the scan.
        $scanResult = $this->libraryScanner->scan($gates, ScanStart::Person);
        if ($scanResult->isFailure()) {
            return $scanResult;
        }
        $stats = $scanResult->getValue();
        \assert($stats instanceof ScanStats);

        $this->logger->debug('Library scan complete.');
        // The unreadable and path-too-long counts ride along with the rest for the same
        // reason the task engine's summary line carries them. This is the one place a CLI
        // run's numbers are written down, and a file the walk found but could not open is
        // otherwise visible only as the gap between Scanned and what the library gained.
        $this->logger->info(sprintf(
            'Library scan complete. Scanned %d files, reused %d unchanged files, checked %d files in detail, '
            . 'added %d, renamed %d, moved %d, changed %d, found %d missing, %d outside the libraries, '
            . '%d unreadable and %d with paths that are too long.',
            $stats->getTotalScanned(),
            $stats->getFastPathHits(),
            $stats->getSlowPathChecks(),
            $stats->getNewFiles(),
            $stats->getRenamed(),
            $stats->getMoved(),
            $stats->getChanged(),
            $stats->getMissing(),
            $stats->getUnownedFiles(),
            $stats->getUnreadableFiles(),
            $stats->getPathTooLongFiles(),
        ));

        // LibraryScanner already runs a scoped force sync. Quick sync is kept for an
        // explicit single-prefix caller alone, to avoid an extra full-library pass.
        if ($directoryPrefix !== null && trim($directoryPrefix) !== '') {
            $this->mediaManagerQuickSyncRunner->run($directoryPrefix);
        }

        return Result::successWithObject($stats, 'Scan complete.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
