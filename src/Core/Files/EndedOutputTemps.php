<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\DbClock;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ProcessUtils;
use App\Core\Utils\ResultHandler;

/**
 * Removes the output temp files whose process ended before it installed or removed them, which
 * {@see TempFileRegistry} recorded before the file was written.
 *
 * A canceled run is ended by a signal before it cleans up, and a worker that a signal or a crash
 * ends never cleans up, so the run's unfinished output, as large as the file it was to replace,
 * stays in the hidden `.tmp` folder beside that file. This removes it at three points: when Cancel
 * has ended the worker, when the background runner ends a run whose worker is gone, and when the
 * background runner starts, for every process that ended while no runner watched. The daily sweep
 * of {@see \App\Tasks\Housekeeping\TempDirectorySweeper} reaches the rest.
 *
 * Only a file the ledger records is removed, so a file in a `.tmp` folder that Tabularr did not
 * write stays, and the only folder removed is a Tesseract read's recorded folder of the pictures of
 * its cues, with those pictures. A file whose process is alive is that process's work, so it stays, and a recorded
 * process that cannot be signaled counts as alive. A staged output waits for a person, so it
 * stays, and a list of staged outputs that cannot be read removes nothing. A file in a library
 * set to read only stays with its row. The source a finished move set aside is a whole copy of a
 * person's file, so {@see FileTransfer::settleSetAsideSource()} decides about it.
 *
 * Each file is asked about through {@see UnreachableRootGuard} first, as a request asks a share,
 * because the background runner removes them when it ends a run whose worker is gone, and the output
 * of a move into a share that stopped answering is on that share: a read of a hard NFS mount would
 * hold the runner until the share answers. A file whose share gives no answer keeps its row for the
 * next time.
 */
class EndedOutputTemps
{
    public function __construct(
        private readonly TempFileRegistry $tempFiles,
        private readonly HeldOutputTemps  $heldOutputTemps,
        private readonly WritePolicy      $writePolicy,
        private readonly FileTransfer     $fileTransfer,
        private readonly ResultHandler    $resultHandler,
        private readonly LoggerInterface  $logger,
        private readonly UnreachableRootGuard $guard,
    ) {}

    /**
     * Removes the outputs the ended process `$pid` was handed, such as the worker Cancel just
     * ended, and answers how many files and folders of pictures were removed.
     */
    public function removeOutputsOf(int $pid): RemovedOutputs
    {
        if ($pid <= 0) {
            return new RemovedOutputs();
        }
        $rows = $this->tempFiles->recordedBy($pid)->log($this->resultHandler, __METHOD__);

        return $rows->isFailure() ? new RemovedOutputs() : $this->remove($rows->getValue());
    }

    /**
     * Removes the outputs of every recorded process that has ended, as the background runner does
     * when it starts, and answers how many were removed. A row that names no process is left to
     * {@see removeRecordedBefore()}, because nothing says whether its process ended.
     */
    public function removeOutputsOfEndedProcesses(): int
    {
        // Every row, the one recorded this second among them, because whether its process ended
        // decides, and its age does not.
        $rows = $this->tempFiles->abandonedBefore(DbClock::fromTimestamp(time() + 1))->log($this->resultHandler, __METHOD__);
        if ($rows->isFailure()) {
            return 0;
        }

        return $this->remove(array_filter($rows->getValue(), static fn(int $pid): bool => $pid > 0))->count();
    }

    /**
     * Removes the outputs recorded before `$cutoff` whose process has ended, and answers how many
     * were removed. The daily sweep asks for those a day old, because an unrelated process can
     * take an ended process's number, and an old row is the sweep's sign that its own process is gone.
     */
    public function removeRecordedBefore(string $cutoff): int
    {
        $rows = $this->tempFiles->abandonedBefore($cutoff)->log($this->resultHandler, __METHOD__);

        return $rows->isFailure() ? 0 : $this->remove($rows->getValue())->count();
    }

    /**
     * @param array<string, int> $rows The recorded files, as `path => pid`.
     */
    private function remove(array $rows): RemovedOutputs
    {
        if ($rows === []) {
            return new RemovedOutputs();
        }
        $heldResult = $this->heldOutputTemps->heldPathKeys()->log($this->resultHandler, __METHOD__);
        if ($heldResult->isFailure()) {
            return new RemovedOutputs();
        }
        $held = $heldResult->getValue();
        $answered = $this->answeredPaths(array_map('strval', array_keys($rows)));

        $files = 0;
        $pictureFolders = 0;
        foreach ($rows as $path => $pid) {
            if ($pid > 0 && ProcessUtils::isAlive($pid)) {
                continue;
            }

            if (isset($held[PathNormalizer::onDiskKey($path)]) || !isset($answered[$path])) {
                continue;
            }

            // Windows opens a share path past MAX_PATH only in the spelling forPhp() gives it, so
            // every question about the file takes that spelling, and the row keeps its own.
            $phpPath = WindowsLongPath::forPhp($path);

            // A library set to read only keeps the file and its row for a later sweep.
            $verdict = is_file($phpPath) ? $this->writePolicy->verdictFor($path) : null;
            if ($verdict !== null && $verdict->isRefused()) {
                $this->logger->notice('Left ' . LogText::path($path) . ' alone: ' . $verdict->message, LogCategory::forClass(self::class));
                continue;
            }

            if (TempDirectoryNames::isMoveFinishingName(basename($path))) {
                $files += $this->settleSetAsideSource($path);
                continue;
            }

            $isFolder = is_dir($phpPath);
            if ($isFolder) {
                // A folder is removed only when it is a Tesseract read's folder of pictures, with
                // the files it holds, and any other keeps what it holds and its row.
                if (!TempDirectoryNames::isOcrPicturesDirectory($path)) {
                    continue;
                }
                if (!self::removeOcrPicturesDirectory($path)) {
                    $this->logger->warning('Could not remove an abandoned temp folder: ' . LogText::path($path), LogCategory::forClass(self::class));
                    continue;
                }
            } elseif (is_file($phpPath) && !@unlink($phpPath)) {
                $this->logger->warning('Could not remove an abandoned temp file: ' . LogText::path($path), LogCategory::forClass(self::class));
                continue;
            }

            $this->tempFiles->forget($path)->log($this->resultHandler, __METHOD__);
            $directory = dirname($path);
            if (TempDirectoryNames::isOutputTempDirectory($directory)) {
                $this->fileTransfer->removeEmptyWaitingFolder($directory);
            }
            $isFolder ? $pictureFolders++ : $files++;
            $this->logger->debug('Removed abandoned output temp file: ' . LogText::path($path), LogCategory::forClass(self::class));
        }

        return new RemovedOutputs($files, $pictureFolders);
    }

    /**
     * The paths whose disk answered a question about them through the guard, by path, which leaves
     * out each path on a share that gave no answer.
     *
     * @param list<string> $paths
     * @return array<string, true>
     */
    private function answeredPaths(array $paths): array
    {
        $answers = $this->guard->ask(array_map(static fn(string $path): array => [DiskOps::STAT, $path], $paths));
        $answered = [];
        foreach ($paths as $index => $path) {
            if (array_key_exists($index, $answers)) {
                $answered[$path] = true;
            }
        }

        return $answered;
    }

    /**
     * Deletes a Tesseract read's folder of pictures, the files directly in it and then the folder,
     * and answers whether it is gone. A folder of any other name is left as it is, and so is a
     * folder inside it, which keeps the folder too, because a folder of pictures holds none.
     */
    public static function removeOcrPicturesDirectory(string $path): bool
    {
        if (!TempDirectoryNames::isOcrPicturesDirectory($path)) {
            return false;
        }
        $phpPath = WindowsLongPath::forPhp($path);
        foreach (@FolderListing::scan($phpPath) ?: [] as $name) {
            $file = $phpPath . DIRECTORY_SEPARATOR . $name;
            if ($name !== '.' && $name !== '..' && is_file($file)) {
                @unlink($file);
            }
        }

        return @rmdir($phpPath) || !is_dir($phpPath);
    }

    /**
     * Settles the source that a finished move set aside and its process never removed, and
     * returns 1 when the file was removed.
     *
     * The row was recorded for the copy at the destination. {@see FileTransfer::settleSetAsideSource()}
     * removes the file only when that copy is whole, and otherwise gives the file its old name
     * back. A file that can do neither stays with its row, and the failure is logged at each
     * sweep, so that the Events page names it until a person settles it.
     */
    private function settleSetAsideSource(string $path): int
    {
        $copy = $this->tempFiles->sourceOf($path)->log($this->resultHandler, __METHOD__);
        if ($copy->isFailure()) {
            return 0;
        }
        $settled = $this->fileTransfer->settleSetAsideSource($path, $copy->getValue(), TransferOptions::labeled('file-cleanup'))
            ->log($this->resultHandler, __METHOD__);
        if ($settled->isFailure()) {
            return 0;
        }
        $this->tempFiles->forget($path)->log($this->resultHandler, __METHOD__);

        return $settled->getValue() === true ? 1 : 0;
    }
}
