<?php

declare(strict_types=1);

namespace App\Tasks\Staging;

use App\Core\Files\FileStamp;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\ReaderMessage;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Subtitles\Inventory\EmbeddedTrackFacts;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\ProcessOutcome;

/**
 * Holds a staged outcome's outputs for Accept or Reject: records them in `staged_outputs`
 * with the original's size and modified time, probes each one, and tells open pages. It
 * also turns an output `FileInstaller` held into that staged outcome.
 *
 * An output that cannot be recorded is deleted and the file fails, because an output
 * nothing points at would wait in `.tmp/` for a decision nobody can make. The archive entry
 * names the original, which is never deleted.
 *
 * A run that replaces a staged output, as Run Again with Other Options and Adjust Cuts start
 * one, has the old row rejected through {@see StagedReplacement} only here, once its new output
 * exists, so a run that fails, is stopped, or skips the file leaves the old output as it was.
 */
class StagedOutputHolder
{
    public function __construct(
        private readonly StagedOutputRepository $stagedOutputs,
        private readonly StagedOutputProber     $prober,
        private readonly StagedOutputNotifier   $notifier,
        private readonly ResultHandler          $resultHandler,
        private readonly LoggerInterface        $logger,
        private readonly OutputTempPathProvider $outputTemps,
        private readonly StagedReplacement      $replacement,
    ) {}

    /**
     * The staged outcome for an item whose output `FileInstaller` held, or null when it held
     * none. A successful item becomes a staged replacement carrying the task's report. Any
     * other outcome deletes the held output, because nothing would ever stage it.
     */
    public function settle(TaskRunFile $taskRunFile, ?ProcessOutcome $outcome): ?ProcessOutcome
    {
        $held = $taskRunFile->takeHeldOutput();
        if ($held === null) {
            return null;
        }

        $outcome ??= ProcessOutcome::evaluated();
        if ($outcome->isEvaluated() && !$outcome->isStaged()) {
            $staged = ProcessOutcome::staged(new StagedFile(
                $held->tempPath,
                $held->finalPath,
                StagedFileRole::Replacement,
                addedSubtitles: EmbeddedTrackFacts::of($taskRunFile)->added,
            ))
                ->withReport($outcome->report);

            return $outcome->reviewReason === null ? $staged : $staged->needingALook($outcome->reviewReason);
        }

        if (is_file(WindowsLongPath::forPhp($held->tempPath)) && !@unlink(WindowsLongPath::forPhp($held->tempPath))) {
            $this->logger->warning('Could not remove a held output: ' . LogText::path($held->tempPath), LogCategory::forClass(self::class));
        }
        $this->outputTemps->release($held->tempPath);
        $this->logger->warning('The held output was deleted, because the file did not finish: ' . LogText::name(basename($held->finalPath)), LogCategory::forClass(self::class));

        return null;
    }

    /** The outcome as staged, or a failed outcome when it could not be recorded. */
    public function hold(ProcessOutcome $outcome, string $sourcePath, ?int $mediaFileId, int $jobId, string $taskKey): ProcessOutcome
    {
        clearstatcache(true, WindowsLongPath::forPhp($sourcePath));
        $sourceSize = @filesize(WindowsLongPath::forPhp($sourcePath));
        $sourceMtime = @filemtime(WindowsLongPath::forPhp($sourcePath));

        $bytes = 0;
        $outputs = 0;
        $files = [];
        foreach ($outcome->stagedFiles as $file) {
            if (!$file->role->holdsTemp()) {
                $files[] = $file;
                continue;
            }
            $outputs++;
            clearstatcache(true, WindowsLongPath::forPhp($file->tempPath));
            $size = @filesize(WindowsLongPath::forPhp($file->tempPath));
            if ($size === false) {
                return $this->discard($outcome, 'The staged output ' . $file->tempPath . ' is missing.');
            }
            $bytes += $size;
            // The Changes panel compares this probe with the original's stored MediaInfo.
            $files[] = in_array($file->role, [StagedFileRole::InPlace, StagedFileRole::Beside, StagedFileRole::JoinedSidecar, StagedFileRole::PartSidecar], true)
                ? $file
                : $file->withProbe($this->prober->probe($file->tempPath));
        }

        if ($mediaFileId === null || $mediaFileId < 1 || $sourceSize === false || $sourceMtime === false) {
            return $this->discard($outcome, 'The original could not be read to record its staged output.');
        }

        // The output this run replaces goes only now, when the new one exists, and stays when it
        // cannot go, because the database holds one staged output per file.
        $replaced = $this->replacement->replacedFor($taskKey, $mediaFileId, $sourcePath);
        if ($replaced !== null) {
            $retired = $this->replacement->retire($replaced);
            if ($retired->isFailure()) {
                return $this->discard($outcome, ReaderMessage::of($retired));
            }
        }

        $stageResult = $this->stagedOutputs->stage(
            $jobId,
            $taskKey,
            $mediaFileId,
            $sourcePath,
            $sourceSize,
            $sourceMtime,
            self::withOriginalEdges($files, $sourcePath),
            $outcome->report,
            $bytes,
            $outcome->reviewReason,
        )->log($this->resultHandler, __METHOD__);
        if ($stageResult->isFailure()) {
            return $this->discard($outcome, ReaderMessage::of($stageResult));
        }

        $this->logger->info(sprintf(
            NameMark::fromStars('Staged %s for %s. Accept or reject %s in *Staged Files*.'),
            CountFormatter::withNoun($outputs, 'output file', 'output files'),
            LogText::name(basename($sourcePath)),
            $outputs === 1 ? 'it' : 'them',
        ), LogCategory::forClass(self::class));
        $this->notifier->changed($replaced === null ? [$stageResult->getValue()] : [$stageResult->getValue(), $replaced->id]);

        return $outcome;
    }

    /**
     * Records the outputs a run installs at once, as Finished Output asks, in `staged_outputs`
     * before the install moves anything, and returns the row's id. A run that is stopped while it
     * installs, or whose install fails after it placed part of the output, then leaves this row in
     * Staged Files, and Accept puts the rest in place, because the installer counts what is
     * already in place as done. Without the row a split stopped after its first part left that
     * part beside the original, and every later run refused the file because a file already had
     * the part's name.
     *
     * Open pages are not told, because the row is normally gone again a moment later, and
     * {@see StagedOutputRepository::idsBeingAccepted()} keeps Accept and Reject off it while its
     * run is still working. A run without a job, a file without a row, a run that replaces a staged
     * output of the file, and a row the database did not take give null, and the run installs
     * without the record, as it did before.
     *
     * @param list<StagedFile> $files
     */
    public function recordBeforeInstall(array $files, TaskRunFile $original, ?FileReport $report): ?int
    {
        $jobId = max(0, (int) getenv('TASK_JOB_ID'));
        $taskKey = trim((string) getenv('TASK_ID'));
        $mediaFileId = $original->getMediaFileId();
        $sourcePath = $original->getRealPath();
        clearstatcache(true, WindowsLongPath::forPhp($sourcePath));
        $sourceSize = @filesize(WindowsLongPath::forPhp($sourcePath));
        $sourceMtime = @filemtime(WindowsLongPath::forPhp($sourcePath));
        if ($jobId < 1 || $taskKey === '' || $mediaFileId === null || $mediaFileId < 1 || $sourceSize === false || $sourceMtime === false) {
            return null;
        }

        $bytes = 0;
        foreach ($files as $file) {
            if ($file->role->holdsTemp()) {
                $bytes += (int) @filesize(WindowsLongPath::forPhp($file->tempPath));
            }
        }
        // A run that replaces a staged output of this file installs without the record, because
        // the database holds one staged output per file and the old one stays until the new one
        // is in place, when {@see replacedByInstall()} retires it. An install that fails then
        // leaves the person's waiting output and its row as they were.
        if ($this->replacement->replacedFor($taskKey, $mediaFileId, $sourcePath) !== null) {
            return null;
        }
        $staged = $this->stagedOutputs->stage(
            $jobId,
            $taskKey,
            $mediaFileId,
            $sourcePath,
            $sourceSize,
            $sourceMtime,
            self::withOriginalEdges($files, $sourcePath),
            $report,
            $bytes,
            StagedOutputRepository::INSTALL_UNFINISHED,
        )->log($this->resultHandler, __METHOD__);

        return $staged->isSuccess() ? $staged->getValue() : null;
    }

    /**
     * The entries with the original's edge hash on those that replace it, where the original's
     * mount numbers no files that last, so Accept tells another file of the same size and time
     * that took the original's name from the original. Elsewhere the stamp reads no edges and the
     * entries stay as they are.
     *
     * @param list<StagedFile> $files
     * @return list<StagedFile>
     */
    private static function withOriginalEdges(array $files, string $sourcePath): array
    {
        $replaces = false;
        foreach ($files as $file) {
            $replaces = $replaces || $file->role->replaces();
        }
        $edges = $replaces ? StagedFile::edgesOf(FileStamp::of($sourcePath)) : null;

        return $edges === null ? $files : array_map(static fn(StagedFile $file): StagedFile => $file->withOriginalEdges($edges), $files);
    }

    /**
     * Whether a file this run installs at once may replace a staged output: the run names rows to
     * replace, or an output of the task waits for some file, whose original another program may
     * have changed. One cheap read, so a run of a task with nothing waiting asks nothing more.
     */
    public function mayReplace(string $taskKey): bool
    {
        return $this->replacement->replacesAny($taskKey);
    }

    /**
     * The outcome of a file a run installed at once, with the staged output the run replaces for
     * that file rejected, because the new version took the place the staged one waited for. A
     * staged output that could not go stays in Staged Files, and the file's row says so.
     */
    public function replacedByInstall(ProcessOutcome $outcome, ?int $mediaFileId, string $taskKey, ?string $sourcePath = null): ProcessOutcome
    {
        if ($outcome->isStaged() || !$outcome->changed) {
            return $outcome;
        }
        $replaced = $this->replacement->replacedFor($taskKey, $mediaFileId, $sourcePath);
        if ($replaced === null) {
            return $outcome;
        }
        $retired = $this->replacement->retire($replaced)->log($this->resultHandler, __METHOD__);
        if ($retired->isSuccess()) {
            return $outcome;
        }
        $report = $outcome->report ?? FileReport::summary('Installed');

        return $outcome->withReport($report->withDetail(FileReportDetail::text(ReaderMessage::of($retired))));
    }

    /** Removes the row {@see recordBeforeInstall()} wrote, once its install finished or placed nothing. */
    public function forget(int $stagedId): void
    {
        $this->stagedOutputs->delete($stagedId)->log($this->resultHandler, __METHOD__);
    }

    /**
     * Keeps the row {@see recordBeforeInstall()} wrote for an install that failed after it placed
     * part of the output, and tells open pages, so the output waits in Staged Files for Accept.
     */
    public function keepUnfinished(int $stagedId): void
    {
        $this->logger->warning(sprintf(
            NameMark::fromStars('The install of staged output %d did not finish, so it waits in *Staged Files*, where *Accept* puts the rest in place.'),
            $stagedId,
        ), LogCategory::forClass(self::class));
        $this->notifier->changed([$stagedId]);
    }

    private function discard(ProcessOutcome $outcome, string $reason): ProcessOutcome
    {
        foreach ($outcome->stagedFiles as $file) {
            if (!$file->role->holdsTemp()) {
                continue;
            }
            if (is_file(WindowsLongPath::forPhp($file->tempPath)) && !@unlink(WindowsLongPath::forPhp($file->tempPath))) {
                $this->logger->warning('Could not remove an unrecorded staged output: ' . LogText::path($file->tempPath), LogCategory::forClass(self::class));
                continue;
            }
            $this->outputTemps->release($file->tempPath);
        }
        $this->logger->error('The output was not staged: ' . $reason, LogCategory::forClass(self::class));

        // The reason names a path, so it is output and the summary groups in the failures box.
        return ProcessOutcome::failed()->withReport(
            FileReport::summary('The output could not be staged')->withDetail(FileReportDetail::output($reason)),
        );
    }
}
