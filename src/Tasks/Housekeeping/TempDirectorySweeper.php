<?php

declare(strict_types=1);

namespace App\Tasks\Housekeeping;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Files\FilesystemLink;
use App\Core\Files\FileTransfer;
use App\Core\Files\FolderListing;
use App\Core\Files\HeldOutputTemps;
use App\Core\Files\TempDirectoryNames;
use App\Core\Files\TempFileRegistry;
use App\Core\Files\TransferOptions;
use App\Core\Files\WritePolicy;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\DbClock;
use App\Core\Utils\DirectoryTools;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ProcessUtils;
use App\Core\Utils\ResultHandler;

/**
 * Removes scratch space that its owner never cleaned up.
 *
 * {@see \App\Core\Utils\TempPathProvider::getProcessTempDir()} creates
 * `{temp_dir}/scratch-{pid}` on demand, so two workers processing the same media file cannot
 * clobber each other's temp files. Every task worker is a fresh process with a fresh PID, so
 * without this the directory gains an entry per worker for the life of the install. The pool
 * directory `scan-enrich-lanes-{pid}.*` cleans up after itself on a normal exit, so the ones
 * this finds are strays from a killed process, or a running scan's, which its pid keeps.
 *
 * `temp_dir` can be a shared scratch volume, a folder inside a library, or a library's own
 * folder. Every entry this deletes is therefore a folder whose name
 * {@see TempDirectoryNames::isScratchDirectoryName()} knows, or a file the ledger records. A
 * file directly in it, a dot file and a title folder named `1917` among them, is never one.
 *
 * Age alone is not enough, because a scan can run for over a day and deleting the scratch
 * space of a live worker would corrupt the work in flight. A dead PID and an age past
 * {@see SettingsRegistry::TEMP_SWEEP_MIN_AGE_SECONDS} are both required.
 *
 * {@see ProcessUtils::isAlive()} is the canonical check and errs toward alive. A process
 * this one cannot signal, such as when the web user differs from the CLI user under
 * FrankenPHP, counts as running, which is the correct bias for a deletion.
 *
 * PID reuse cuts the other way, and is why age matters even with the liveness test. An
 * unrelated new process can inherit a dead worker's number. Requiring the directory to also
 * be a day untouched means a reused PID protects a directory rather than exposing one,
 * which is the safe direction.
 *
 * It owns no cadence. The Clean Up Tabularr Data schedule triggers {@see run()}.
 */
class TempDirectorySweeper
{
    public function __construct(
        private readonly Config           $config,
        private readonly DirectoryTools   $directoryTools,
        private readonly TempFileRegistry $tempFiles,
        private readonly HeldOutputTemps  $heldOutputTemps,
        private readonly WritePolicy      $writePolicy,
        private readonly ResultHandler    $resultHandler,
        private readonly LoggerInterface  $logger,
        private readonly FileTransfer     $fileTransfer,
    ) {}

    /**
     * @return Result<int> directories and files removed
     */
    public function run(): Result
    {
        // There are two halves, because there are two kinds of leftover and they are found
        // in different ways. The ledger half comes first. It is the only one that can see a
        // media output temp, which no longer lives anywhere this method could scan.
        $registrySwept = $this->sweepRegisteredOutputTemps();

        $tempDir = rtrim($this->config->getTempDir(), '/\\');
        if ($tempDir === '' || !is_dir($tempDir)) {
            return Result::successWithInt(0, 'No temp folder to sweep: ' . LogText::path($tempDir), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $entries = @FolderListing::scan($tempDir);
        if ($entries === false) {
            return Result::successWithInt(0, 'Could not read the temp folder: ' . LogText::path($tempDir), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $cutoff = time() - SettingsRegistry::TEMP_SWEEP_MIN_AGE_SECONDS;
        $removedDirs = 0;
        $removedFiles = 0;
        $liveSkipped = 0;

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $tempDir . '/' . $entry;

            // A link of such a name leads to a folder this app did not make there.
            if (!is_dir($path) || FilesystemLink::isLink($path)) {
                continue;
            }
            $verdict = $this->classifyDirectory($entry, $path, $cutoff);
            if ($verdict === 'live') {
                $liveSkipped++;
                continue;
            }
            if ($verdict !== 'sweep') {
                continue;
            }

            $removedFiles += $this->directoryTools->deleteTree($path)['files'];
            $removedDirs++;
            $this->logger->debug('Removed abandoned temp folder: ' . LogText::path($path), LogCategory::forClass(self::class));
        }

        return Result::successWithInt($removedDirs + $removedFiles + $registrySwept, sprintf(
            'Removed %d abandoned temp folder(s), %d scratch file(s) and %d abandoned '
            . 'output temp file(s); %d folder(s) still belong to a live process.',
            $removedDirs,
            $removedFiles,
            $registrySwept,
            $liveSkipped,
        ), $removedDirs + $removedFiles + $registrySwept > 0 ? LogLevel::Info : LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Delete the media-output temp files whose owner never came back.
     *
     * The two conditions are the same pair the directory sweep uses, for the same reasons.
     * The PID must be dead, because a live worker's output is work in flight and deleting it
     * corrupts a task that is running now. The age must be past
     * {@see SettingsRegistry::TEMP_SWEEP_MIN_AGE_SECONDS}, because PID numbers are reused
     * and a recycled one must protect a file rather than expose it.
     *
     * Nothing here reads a directory. Under the default placement a media output temp sits
     * in a `.tmp/` folder somewhere inside the library, and the ledger is what knows where,
     * which is why it exists. The empty `.tmp/` is removed after its last file goes, so
     * library folders do not accumulate them. An `rmdir` that fails because another worker
     * just wrote into it is not an error and is not reported.
     *
     * A staged output's run has ended, so its row looks abandoned. {@see HeldOutputTemps}
     * names those files and they stay, and a sweep that cannot read it deletes nothing.
     *
     * One kind of row names no temp file: the source that a finished move set aside under a
     * `.move-finishing` name and never removed. It is a whole copy of a person's file, so
     * {@see settleSetAsideSource()} decides about it and it is never deleted by its row alone.
     */
    private function sweepRegisteredOutputTemps(): int
    {
        $heldResult = $this->heldOutputTemps->heldPathKeys()->log($this->resultHandler, __METHOD__);
        if ($heldResult->isFailure()) {
            return 0;
        }
        $held = $heldResult->getValue();

        $cutoff = DbClock::fromTimestamp(time() - SettingsRegistry::TEMP_SWEEP_MIN_AGE_SECONDS);
        $listResult = $this->tempFiles->abandonedBefore($cutoff)->log($this->resultHandler, __METHOD__);
        if ($listResult->isFailure()) {
            return 0;
        }

        $removed = 0;
        foreach ($listResult->getValue() as $path => $pid) {
            if ($pid > 0 && ProcessUtils::isAlive($pid)) {
                continue;
            }

            if (isset($held[PathNormalizer::onDiskKey($path)])) {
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
                $removed += $this->settleSetAsideSource($path);
                continue;
            }

            if (is_file($phpPath) && !@unlink($phpPath)) {
                $this->logger->warning('Could not remove an abandoned temp file: ' . LogText::path($path), LogCategory::forClass(self::class));
                continue;
            }

            $this->tempFiles->forget($path)->log($this->resultHandler, __METHOD__);
            $directory = dirname($path);
            if (TempDirectoryNames::isOutputTempDirectory($directory)) {
                @rmdir(WindowsLongPath::forPhp($directory));
            }
            $removed++;
            $this->logger->debug('Removed abandoned output temp file: ' . LogText::path($path), LogCategory::forClass(self::class));
        }

        return $removed;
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

    /**
     * `sweep`, `live`, or `keep` for one directory entry.
     *
     * `keep` covers everything this app must not delete: a foreign directory in a shared
     * temp volume, or one of its own that is not old enough yet.
     */
    private function classifyDirectory(string $entry, string $path, int $cutoff): string
    {
        if (!TempDirectoryNames::isScratchDirectoryName($entry)) {
            return 'keep';
        }
        // Age alone takes a running process's scratch when the clock is set forward.
        $owner = TempDirectoryNames::scratchDirectoryProcess($entry);
        if ($owner !== null && ProcessUtils::isAlive($owner)) {
            return 'live';
        }
        $newest = $this->directoryTools->newestMtime($path);

        return $newest !== null && $newest < $cutoff ? 'sweep' : 'keep';
    }
}
