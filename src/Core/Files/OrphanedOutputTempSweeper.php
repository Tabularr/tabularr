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
 * A name is the other guard, because a person can keep a file in a `.tmp/` too, named with eight
 * hex characters the way Tabularr names its outputs, such as `Show - S01E02.7be41a0c.mp4`. A file
 * is taken only when its name is the output name of a file in the folder that holds the `.tmp/`,
 * which every output Tabularr leaves beside its source is, and every other file stays.
 *
 * A browser upload's staging files are named by {@see UploadStaging} rather than after a file
 * beside the `.tmp/`, so they are taken by that name, and only once every file of the same upload
 * has been left unwritten for a day and the upload's task has ended, which a crash ends at the
 * next start. A running upload writes to one of its files at least once in
 * {@see SettingsRegistry::UPLOAD_IDLE_TIMEOUT_SECONDS} or gives up, but the browser sends every
 * byte while the task still waits in the queue, so an upload that fully arrived can wait unwritten
 * for longer than a day, and {@see UnfinishedUploads} names those.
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
        private readonly UnfinishedUploads $unfinishedUploads,
        private readonly WritePolicy      $writePolicy,
        private readonly FileTransfer     $fileTransfer,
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
                    'Left ' . LogText::path($directory) . ' alone: ' . $verdict->message,
                    LogCategory::forClass(self::class),
                );
                continue;
            }

            $removed += $this->sweepOne($directory, $cutoff, $held);
            // This removes only a directory that holds nothing but its `.ignore` file, so a
            // worker that just staged into it keeps it. That is not an error and is not reported.
            // A directory that stays gets its `.ignore` file, which one an older version made lacks.
            if (!$this->fileTransfer->removeEmptyWaitingFolder($directory)) {
                $this->fileTransfer->markWaitingFolder($directory);
            }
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

        // The folder that holds the `.tmp/` holds the files Tabularr names its outputs after, read
        // once and only when a name could be an output, so a folder that cannot be read keeps
        // every file.
        $beside = null;

        $removed = 0;
        // The files of each browser upload, by staging id, with the newest time any of them was written.
        $uploads = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $directory . DIRECTORY_SEPARATOR . $entry;
            // The scan names the directory by the path it stores, and Windows opens a share path
            // past MAX_PATH only in the spelling forPhp() gives it, which every file call takes.
            $phpPath = WindowsLongPath::forPhp($path);
            if (!is_file($phpPath)) {
                continue;
            }

            $stagingId = UploadStaging::stagingIdOf($entry);
            if ($stagingId !== null) {
                $mtime = @filemtime($phpPath);
                $uploads[$stagingId]['paths'][] = $path;
                // A time that cannot be read counts as now, so the upload is kept.
                $uploads[$stagingId]['newest'] = max($uploads[$stagingId]['newest'] ?? 0, $mtime === false ? PHP_INT_MAX : $mtime);
                continue;
            }

            // A person can keep a folder of this name too, so only a name the app gives is its own.
            if (!TempDirectoryNames::isAppOutputName($entry)) {
                continue;
            }

            // A person's file can hold eight hex characters too, so a file is Tabularr's output
            // only when a file beside the `.tmp/` has the name Tabularr would have made it from.
            $beside ??= self::namesBeside($directory);
            if (!self::isOutputOfAFileBeside($directory, $entry, $beside)) {
                continue;
            }

            $mtime = @filemtime($phpPath);
            if ($mtime === false || $mtime >= $cutoff) {
                continue;
            }

            if ($this->removeUnclaimed($path, $held)) {
                $removed++;
            }
        }

        // The queue is read only when the folder holds an upload's files, and a read that fails
        // keeps every upload, because a finished upload whose task still waits cannot be told
        // apart from one a crash left.
        $unfinished = [];
        if ($uploads !== []) {
            $read = $this->unfinishedUploads->stagingIds()->log($this->resultHandler, __METHOD__);
            $unfinished = $read->isFailure() ? null : $read->getValue();
        }

        foreach ($uploads as $stagingId => $upload) {
            if ($unfinished === null || isset($unfinished[$stagingId]) || $upload['newest'] >= $cutoff) {
                continue;
            }
            foreach ($upload['paths'] as $path) {
                if ($this->removeUnclaimed($path, $held)) {
                    $removed++;
                }
            }
        }

        return $removed;
    }

    /**
     * Delete a day-old file nothing holds or records, and say whether it went.
     *
     * @param array<string, true> $held
     */
    private function removeUnclaimed(string $path, array $held): bool
    {
        if (isset($held[PathNormalizer::onDiskKey($path)])) {
            return false;
        }

        // A recorded file belongs to the sweeper that can check whether its process is
        // still alive. Taking it here would delete the output of a task that has been
        // running for over a day, which a long remux over a slow share can be.
        $recorded = $this->registry->isRecorded($path)->log($this->resultHandler, __METHOD__);
        if ($recorded->isFailure() || $recorded->getValue() === true) {
            return false;
        }

        if (!@unlink(WindowsLongPath::forPhp($path))) {
            return false;
        }

        $this->logger->debug(
            'Removed an unrecorded output temp file: ' . LogText::path($path),
            LogCategory::forClass(self::class),
        );

        return true;
    }

    /**
     * The names in the folder that holds this `.tmp/`, or an empty list when it cannot be read.
     *
     * @return list<string>
     */
    private static function namesBeside(string $directory): array
    {
        $entries = @FolderListing::scan(WindowsLongPath::forPhp(dirname($directory)));

        return $entries === false ? [] : array_values(array_filter($entries, static fn(string $name): bool => $name !== '.' && $name !== '..' && $name !== TempDirectoryNames::OUTPUT));
    }

    /**
     * Whether `$entry` is named as the output of a file in the folder that holds `$directory`,
     * which a folder of that name is not.
     *
     * @param list<string> $beside
     */
    private static function isOutputOfAFileBeside(string $directory, string $entry, array $beside): bool
    {
        $folder = dirname($directory);
        foreach (TempDirectoryNames::sourcesOfAppOutput($entry, $beside) as $source) {
            if (is_file(WindowsLongPath::forPhp($folder . DIRECTORY_SEPARATOR . $source))) {
                return true;
            }
        }

        return false;
    }
}
