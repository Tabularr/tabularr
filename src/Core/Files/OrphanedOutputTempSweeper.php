<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;

/**
 * The backstop for an output temp file the ledger never heard about.
 *
 * {@see TempFileRegistry} is the normal answer to whether a temp file is abandoned, and
 * {@see \App\Tasks\Housekeeping\TempDirectorySweeper} reaps from it. The row is written after
 * the path is handed out, so a crash in between leaves no row, and `runtime.db` is
 * prunable by contract, so an install that lost it lost every row at once. Either way the
 * file is still on disk inside a `.tmp/` that nothing indexes, taking space and answering
 * to nobody.
 *
 * The library scan's directory walk already visits every folder and already recognizes a
 * `.tmp/` when it prunes one ({@see \App\Library\Scanner\FileSearch}), so noting them and
 * handing them here afterwards costs nothing. The work is bounded by the number of `.tmp/`
 * directories that exist, which is zero on a healthy install and one per file in flight
 * during a run, and never by the size of the library. That bound is what keeps a
 * one-minute scan from becoming a fifty-minute one.
 *
 * Age is the only guard here and it has to be generous, because a recorded file is
 * protected by its process being alive and this sees files with no row and so no process
 * to ask about. {@see SettingsRegistry::TEMP_SWEEP_MIN_AGE_SECONDS} is a day, which leaves
 * the longest conceivable remux safe by an order of magnitude. A file that has a row is
 * left to the sweeper that can see its PID.
 *
 * A staged output has no process and outlives the age guard by design, because it waits for
 * the user. {@see HeldOutputTemps} names those files, and a sweep that cannot read it
 * deletes nothing.
 */
class OrphanedOutputTempSweeper
{
    public function __construct(
        private readonly TempFileRegistry $registry,
        private readonly HeldOutputTemps  $heldOutputTemps,
        private readonly WritePolicy      $writePolicy,
        private readonly ResultHandler    $resultHandler,
        private readonly LoggerInterface  $logger,
    ) {}

    /**
     * Delete the day-old, unrecorded outputs in these `.tmp/` directories, and remove a
     * directory that ends up empty.
     *
     * @param list<string> $directories Output temp directories the walk met.
     * @return int How many files were removed.
     */
    public function sweep(array $directories): int
    {
        $heldResult = $this->heldOutputTemps->heldPathKeys()->log($this->resultHandler, __METHOD__);
        if ($heldResult->isFailure()) {
            return 0;
        }
        $held = $heldResult->getValue();

        $cutoff = time() - SettingsRegistry::TEMP_SWEEP_MIN_AGE_SECONDS;
        $removed = 0;

        foreach ($directories as $directory) {
            // A linked `.tmp/` leads out of the library, so what is behind it is never the app's.
            if (!TempDirectoryNames::isOutputTempDirectory($directory) || !is_dir(WindowsLongPath::forPhp($directory)) || FilesystemLink::isLink($directory)) {
                continue;
            }

            // Library access, asked per directory rather than once, because each `.tmp/`
            // sits beside a different library root and one library may be read only while
            // the rest are not. A refused directory is left whole, its own `rmdir()`
            // included. The line is a notice, because the user chose this state and a
            // choice is not an event.
            $verdict = $this->writePolicy->verdictFor($directory);
            if ($verdict->isRefused()) {
                $this->logger->notice(
                    'Left ' . $directory . ' alone: ' . $verdict->message,
                    LogCategory::forClass(self::class),
                );
                continue;
            }

            $removed += $this->sweepOne($directory, $cutoff, $held);
            // This removes only an empty directory, so a worker that just staged into it
            // keeps it. That is not an error and is not reported.
            @rmdir(WindowsLongPath::forPhp($directory));
        }

        return $removed;
    }

    /**
     * @param array<string, true> $held Staged output temps, keyed by on-disk key.
     */
    private function sweepOne(string $directory, int $cutoff, array $held): int
    {
        $entries = @FolderListing::scan(WindowsLongPath::forPhp($directory));
        if ($entries === false) {
            return 0;
        }

        $removed = 0;
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $directory . DIRECTORY_SEPARATOR . $entry;
            // The scan names the directory by the path it stores, and Windows opens a share path
            // past MAX_PATH only in the spelling forPhp() gives it, which every file call takes.
            $phpPath = WindowsLongPath::forPhp($path);
            // A person can keep a folder of this name too, so only a name the app gives is its own.
            if (!is_file($phpPath) || !TempDirectoryNames::isAppOutputName($entry)) {
                continue;
            }

            $mtime = @filemtime($phpPath);
            if ($mtime === false || $mtime >= $cutoff) {
                continue;
            }

            if (isset($held[PathNormalizer::onDiskKey($path)])) {
                continue;
            }

            // A recorded file belongs to the sweeper that can check whether its process is
            // still alive. Taking it here would delete the output of a task that has been
            // running for over a day, which a long remux over a slow share can be.
            $recorded = $this->registry->isRecorded($path)->log($this->resultHandler, __METHOD__);
            if ($recorded->isFailure() || $recorded->getValue() === true) {
                continue;
            }

            if (!@unlink($phpPath)) {
                continue;
            }

            $removed++;
            $this->logger->debug(
                'Removed an unrecorded output temp file: ' . LogText::path($path),
                LogCategory::forClass(self::class),
            );
        }

        return $removed;
    }
}
