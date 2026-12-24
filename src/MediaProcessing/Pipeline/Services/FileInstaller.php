<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Services;

use App\Config\Cli\RunOptions;
use App\Core\Files\FileExtension;
use App\Core\Files\FileRead;
use App\Core\Files\FileStamp;
use App\Core\Files\FileTransfer;
use App\Core\Files\HardLinkCount;
use App\Core\Files\LongNameFailure;
use App\Core\Files\LongNamePolicy;
use App\Core\Files\OutputRoom;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Files\PhpErrorMessage;
use App\Core\Files\TransferOptions;
use App\Core\Logging\ConsoleLabel;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRedactor;
use App\Core\Process\WindowsLongPath;
use App\Core\ScriptTaskApi;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\UniquePathBuilder;
use App\Library\Cleanup\TrashFailure;
use App\Library\Cleanup\TrashFolder;
use App\Library\Cleanup\TrashPathProvider;
use App\Library\Files\TrashCopyRole;
use App\Library\Files\TrashRecordHint;
use App\Library\Rename\SidecarFiles;
use App\Library\Rename\SidecarMove;
use App\MediaProcessing\Metadata\VersionTagEditor;
use App\MediaProcessing\Metadata\VersionTagStyleFactory;
use App\MediaProcessing\Pipeline\Models\FileReplacement;
use App\MediaProcessing\Pipeline\Models\HeldOutput;
use App\MediaProcessing\Pipeline\Models\PlannedName;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;

/**
 * The single sanctioned choke point for installing a processed output into a library
 * location, or renaming a library file as part of processing. Every file-mutating task
 * funnels through here, so the install and rename transition is captured in one place. It
 * computes the trash and new-version paths, performs the safe swap, renames sidecar files
 * and records a {@see FileReplacement} on the {@see TaskRunFile}. A task that re-derived the
 * output path by hand instead would drift into stale paths, undeclared renames and
 * downstream no-ops.
 *
 * The recorded {@see FileReplacement} is what {@see \App\Tasks\Batch\Processors\OutputFileReconciler}
 * reads to build the database identity transition, so a rename cannot be lost.
 *
 * The PHPStan rule `FileMutationMustUseInstallerRule` enforces it: no other class may call
 * {@see FileTransfer::installNewVersion()} or {@see VersionTagEditor::getNewVersionPath()}.
 * The layer below, every byte that moves, belongs to {@see FileTransfer}, which
 * `FileTransferMustBeUsedRule` guards separately. This class owns the identity transition,
 * and that one owns the ladder, the verification and the retries.
 */
#[ScriptTaskApi('The single way an output replaces or joins a library file.')]
class FileInstaller
{
    /** The first four bytes of every Matroska and WebM file. */
    private const string EBML_SIGNATURE = "\x1A\x45\xDF\xA3";

    /** @var list<string> Extensions whose container is Matroska or its WebM profile. */
    private const array MATROSKA_EXTENSIONS = ['mkv', 'mka', 'mks', 'mk3d', 'webm'];

    public function __construct(
        private readonly SidecarFiles              $sidecarFiles,
        private readonly TrashPathProvider         $trashPathProvider,
        private readonly VersionTagEditor          $versionTagEditor,
        private readonly VersionTagStyleFactory    $versionTagStyleFactory,
        private readonly RunOptions                $runOptions,
        private readonly LoggerInterface           $logger,
        private readonly ResultHandler             $resultHandler,
        private readonly FileTransfer              $fileTransfer,
        private readonly OutputTempPathProvider    $outputTempPathProvider,
        private readonly LongNamePolicy            $longNamePolicy,
        private readonly UniquePathBuilder         $uniquePathBuilder = new UniquePathBuilder(),
    ) {}

    /**
     * The path a new version of the item's file installs under, with a changed name fitted
     * through {@see LongNamePolicy}. A name that keeps its current spelling is exempt, because
     * the file's name does not change. A name the policy refuses is a failure, so a caller
     * that plans before a tool runs skips the item before any work.
     *
     * @param string|null $forcedExtension The extension a container change installs under.
     * @param string|null $namedAfter The path the new version's name is made from, when it is
     *                                not the original's, as a joined file's is not.
     * @return Result<PlannedName>
     */
    public function planNewVersionPath(TaskRunFile $taskRunFile, ?string $forcedExtension = null, ?string $namedAfter = null): Result
    {
        $originalPath = $taskRunFile->getEffectivePath();
        $requestedPath = $this->versionTagEditor->getNewVersionPath(
            $namedAfter ?? $originalPath,
            $this->versionTagStyleFactory->fromConfig($namedAfter ?? $originalPath),
        );
        if ($forcedExtension !== null) {
            $requestedPath = preg_replace('/\.[^.]+$/', '.' . $forcedExtension, $requestedPath) ?? $requestedPath;
        }

        return $this->fitNewVersionPath($originalPath, $requestedPath);
    }

    /**
     * The path a new version asked to be installed as `$requestedPath` takes.
     *
     * @return Result<PlannedName>
     */
    private function fitNewVersionPath(string $originalPath, string $requestedPath): Result
    {
        if ($requestedPath === $originalPath) {
            return Result::successWithObject(new PlannedName($requestedPath, $requestedPath));
        }

        $fitted = $this->longNamePolicy->fit($requestedPath, SidecarFiles::sidecarSuffixes($originalPath))->log($this->resultHandler, __METHOD__);
        if ($fitted->isFailure()) {
            return Result::fileSystemFailure('The new version of ' . LogText::name(basename($originalPath)) . ' was not installed. ' . $fitted->getMessage())
                ->withFailureReason(LongNameFailure::Refused)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $fittedPath = $fitted->getValue();
        // Names that differ only past the cut fit to one name, and the install would find it taken.
        if ($fittedPath !== $requestedPath && file_exists(WindowsLongPath::forPhp($fittedPath))
            && !PathNormalizer::equalsOnDisk($fittedPath, $originalPath)) {
            return Result::fileSystemFailure(sprintf(
                'The new version of %s was not installed. Its shortened name %s belongs to another file.',
                LogText::name(basename($originalPath)),
                LogText::name(basename($fittedPath)),
            ))->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithObject(new PlannedName($fittedPath, $requestedPath));
    }

    /** Logs a shortened name once, at the install, because a processor also plans it before its tool runs. */
    private function logShortened(PlannedName $planned): void
    {
        if ($planned->isShortened()) {
            $this->logger->info('Name shortened to fit ' . LongNamePolicy::SETTINGS_REFERENCE . ': ' . LogText::name(basename($planned->path)), LogCategory::forClass(self::class));
        }
    }

    /**
     * Install a freshly produced temp file as the new version of the item's file. It
     * trashes the current on-disk file, moves the temp output into the computed
     * new-version path with rollback on failure, renames sidecars and records the
     * transition on the item. An item whose run holds output for Staged Files is checked the
     * same way and then held rather than installed; Accept calls this again to install it.
     *
     * @param string      $tempFile        The processed output sitting in the temp dir.
     * @param string|null $forcedExtension When set, such as a container change to 'mp4' or
     *                                      'mkv', the new-version path takes this extension.
     * @return Result<FileReplacement>
     */
    public function installNewVersion(TaskRunFile $taskRunFile, string $tempFile, ?string $forcedExtension = null): Result
    {
        return $this->install($taskRunFile, $tempFile, $this->planNewVersionPath($taskRunFile, $forcedExtension), [], false);
    }

    /**
     * Install an output that waited in Staged Files, as {@see installNewVersion()} does. A
     * failed install leaves the output where it waits, so it can be accepted again.
     *
     * @param list<string> $consumedSidecars The files beside the original that go to the trash after
     *                                       the install, which keep their names when the new version
     *                                       takes another one.
     * @return Result<FileReplacement>
     */
    public function installHeldVersion(TaskRunFile $taskRunFile, string $tempFile, ?string $forcedExtension = null, array $consumedSidecars = []): Result
    {
        return $this->install($taskRunFile, $tempFile, $this->planNewVersionPath($taskRunFile, $forcedExtension), $consumedSidecars, true);
    }

    /**
     * The path a joined file takes, which is the one {@see planNewVersionPath()} asked for when the
     * parts were joined, fitted again and not tagged again.
     *
     * @return Result<string>
     */
    public function joinedPath(TaskRunFile $taskRunFile, string $requestedPath): Result
    {
        $planned = $this->fitNewVersionPath($taskRunFile->getEffectivePath(), $requestedPath);

        return $planned->isFailure() ? $planned : Result::successWithString($planned->getValue()->path, '', LogLevel::Debug);
    }

    /**
     * Places a joined file at its name beside part 1, which stays in the folder until
     * {@see finishJoined()} sends it to the trash, so a run stopped between the two leaves both in
     * the folder and nothing lost. A joined file already at its name, with its temp gone, was placed
     * by an earlier attempt and counts as placed. A failure leaves the joined file at `$tempFile`.
     *
     * @return Result<string> The path the joined file took.
     */
    public function placeJoined(TaskRunFile $taskRunFile, string $tempFile, string $requestedPath): Result
    {
        if ($this->runOptions->isDryRun()) {
            return Result::invalidArgumentFailure('placeJoined called during a dry run.', LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
        }
        $plannedResult = $this->fitNewVersionPath($taskRunFile->getEffectivePath(), $requestedPath);
        if ($plannedResult->isFailure()) {
            return $plannedResult;
        }
        $planned = $plannedResult->getValue();
        $this->fileTransfer->forgetFormerName($tempFile, $planned->path);
        if (!is_file(WindowsLongPath::forPhp($tempFile)) && is_file(WindowsLongPath::forPhp($planned->path))) {
            return Result::successWithString($planned->path, 'Already in place: ' . LogText::path($planned->path), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $unusable = $this->refuseUnusableOutput($tempFile, true);
        if ($unusable !== null) {
            return $unusable;
        }
        $originalPath = $taskRunFile->getEffectivePath();
        $change = is_file(WindowsLongPath::forPhp($originalPath)) ? ($taskRunFile->originalAsRead()?->changeIn(FileStamp::of($originalPath)) ?? '') : '';
        if ($change !== '') {
            return Result::fileSystemFailure(sprintf('%s changed since the task read it: %s. The joined file was not placed and waits at %s.', LogText::name(basename($originalPath)), $change, LogText::path($tempFile)))
                ->withCategory(LogCategory::forClass(self::class));
        }
        $container = $this->checkContainerMatchesExtension($tempFile, $planned->path)->log($this->resultHandler, __METHOD__);
        if ($container->isFailure()) {
            return $container;
        }
        $this->logShortened($planned);

        $placed = $this->fileTransfer->placeNewVersion($originalPath, $tempFile, $planned->path, $taskRunFile->getTransferProgressCallback())
            ->log($this->resultHandler, __METHOD__);
        if ($placed->isFailure()) {
            return Result::fileSystemFailure($placed->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        $this->outputTempPathProvider->release($tempFile);
        $this->logger->info('New file: ' . LogText::path($planned->path), LogCategory::forClass(self::class));

        return Result::successWithString($planned->path, '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The files named after part 1 that take the joined file's name, as {@see renameSidecars()}
     * would rename them when part 1 is replaced. A file the join sends to the trash is held, and
     * one whose new name is taken stays.
     *
     * @param list<string> $held
     * @return Result<list<SidecarMove>>
     */
    public function planJoinedSidecars(string $partOnePath, string $joinedPath, array $held): Result
    {
        $planned = $this->sidecarFiles->plan($partOnePath, basename($joinedPath), SidecarFiles::heldKeys($held))->log($this->resultHandler, __METHOD__);
        if ($planned->isFailure()) {
            return $planned;
        }

        return Result::successWithArray(
            array_values(array_filter($planned->getValue(), fn(SidecarMove $move): bool => !$this->sidecarFiles->isTaken($move))),
            '',
            LogLevel::Debug,
        );
    }

    /**
     * Renames the files named after part 1 to the joined file's name, and returns the moves that
     * landed, which a move an earlier attempt made counts among: its old name holds nothing and its
     * new name holds the file.
     *
     * @param list<SidecarMove> $moves
     * @return list<SidecarMove>
     */
    public function followJoined(array $moves): array
    {
        $landed = [];
        $pending = [];
        foreach ($moves as $move) {
            $there = file_exists(WindowsLongPath::forPhp($move->oldPath));
            if (!$there && file_exists(WindowsLongPath::forPhp($move->newPath))) {
                $landed[] = $move;
            } elseif ($there && !$this->sidecarFiles->isTaken($move)) {
                $pending[] = $move;
            }
        }

        return [...$landed, ...$this->sidecarFiles->move($pending)];
    }

    /**
     * Sends part 1 to `$trashFile` once the joined file is at `$joinedPath`, and records the joined
     * file as part 1's new version, as {@see installNewVersion()} records a replacement. Part 1
     * already at its trash path, with its own path empty, was moved by an earlier attempt, so only
     * the record is left. A copy of part 1 made ahead in a trash on another disk is finished
     * rather than made again.
     *
     * @param FileStamp $partOne Part 1 as it was when the parts were joined.
     * @param list<SidecarMove> $sidecarMoves The files named after part 1 that took the joined name.
     * @return Result<FileReplacement>
     */
    public function finishJoined(TaskRunFile $taskRunFile, string $joinedPath, string $requestedPath, string $trashFile, FileStamp $partOne, bool $copied, array $sidecarMoves): Result
    {
        if ($this->runOptions->isDryRun()) {
            return Result::invalidArgumentFailure('finishJoined called during a dry run.', LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
        }
        $originalPath = $taskRunFile->getEffectivePath();
        if (!is_file(WindowsLongPath::forPhp($joinedPath))) {
            return Result::fileSystemFailure('The joined file is not at ' . LogText::path($joinedPath) . ', so part 1 stays where it is.')->withCategory(LogCategory::forClass(self::class));
        }
        $this->fileTransfer->forgetFormerName($originalPath, $trashFile);
        $linked = false;
        if (is_file(WindowsLongPath::forPhp($originalPath))) {
            // The other names keep the trashed part, so the joined file is the extra copy.
            $linked = HardLinkCount::of($originalPath) > 1;
            $moved = $this->moveFirstPartAside($originalPath, $trashFile, $partOne, $copied, $taskRunFile);
            if ($moved->isFailure()) {
                return $moved;
            }
        } elseif (FileStamp::ofWithoutEdges($trashFile)?->size !== $partOne->size) {
            return Result::fileSystemFailure(LogText::name(basename($originalPath)) . ' is neither in the folder nor at ' . LogText::path($trashFile) . '.')->withCategory(LogCategory::forClass(self::class));
        }
        if ($linked) {
            $taskRunFile->recordBrokenHardLink((int) @filesize(WindowsLongPath::forPhp($joinedPath)));
        }

        $taskRunFile->addTrashFile('original', $this->trashPathProvider->toTrashRelative($trashFile), originalPath: $originalPath);
        $this->logger->verbose(': POSIX shell: ' . CommandRedactor::redact($this->restoreCommand($trashFile, $originalPath, $joinedPath)), ConsoleLabel::TO_RESTORE);

        return $this->record($taskRunFile, FileReplacement::make($originalPath, $joinedPath, $trashFile, $sidecarMoves, $requestedPath));
    }

    /**
     * Moves part 1 of a join to its trash path, dated to the move as an install dates the file it
     * trashes, unless it has other names or is a link.
     *
     * @return Result<null>
     */
    private function moveFirstPartAside(string $originalPath, string $trashFile, FileStamp $partOne, bool $copied, TaskRunFile $taskRunFile): Result
    {
        $change = $partOne->changeIn(FileStamp::of($originalPath));
        if ($change !== '') {
            return Result::fileSystemFailure(sprintf('%s changed since the parts were joined: %s.', LogText::name(basename($originalPath)), $change))->withCategory(LogCategory::forClass(self::class));
        }
        if ($copied) {
            $moved = $this->fileTransfer->finishMove($originalPath, $trashFile, $partOne, $this->transferOptions($taskRunFile, 'trash'))->log($this->resultHandler, __METHOD__);
        } else {
            $folder = $this->fileTransfer->createDirectory(dirname($trashFile))->log($this->resultHandler, __METHOD__);
            if ($folder->isFailure()) {
                return Result::fileSystemFailure('The trash folder ' . LogText::path(dirname($trashFile)) . ' could not be made.')->withCause($folder);
            }
            $linked = HardLinkCount::of($originalPath) > 1 || is_link(WindowsLongPath::forPhp($originalPath));
            $moved = $this->fileTransfer->move($originalPath, $trashFile, $this->transferOptions($taskRunFile, 'trash')->preservingMtime())->log($this->resultHandler, __METHOD__);
            if ($moved->isSuccess() && !$linked) {
                @touch(WindowsLongPath::forPhp($trashFile));
            }
        }
        if ($moved->isFailure()) {
            return Result::fileSystemFailure(LogText::name(basename($originalPath)) . ' could not go to the trash: ' . $moved->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success();
    }

    /**
     * @param Result<PlannedName> $plannedResult
     * @param list<string> $consumedSidecars
     * @param bool $keepOutput Whether a failed install leaves the output at `$tempFile`.
     * @return Result<FileReplacement>
     */
    private function install(TaskRunFile $taskRunFile, string $tempFile, Result $plannedResult, array $consumedSidecars, bool $keepOutput): Result
    {
        if ($this->runOptions->isDryRun()) {
            return Result::invalidArgumentFailure(
                'installNewVersion called during a dry run. The caller must short-circuit first.',
                LogLevel::Error,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $unusable = $this->refuseUnusableOutput($tempFile, $keepOutput);
        if ($unusable !== null) {
            return $unusable;
        }

        $originalPath = $taskRunFile->getEffectivePath();
        if ($plannedResult->isFailure()) {
            return $plannedResult;
        }
        $planned = $plannedResult->getValue();
        $this->logShortened($planned);
        $newVersionPath = $planned->path;

        $change = $taskRunFile->originalAsRead()?->changeIn(FileStamp::of($originalPath)) ?? '';
        if ($change !== '') {
            return $this->refuseChangedOriginal($originalPath, $tempFile, $newVersionPath, $change, $keepOutput);
        }

        $containerResult = $this->checkContainerMatchesExtension($tempFile, $newVersionPath)
            ->log($this->resultHandler, __METHOD__);
        if ($containerResult->isFailure()) {
            return $containerResult;
        }

        // The original is set aside for the new version, so a run that ends before the new
        // version takes its place gets the original back at the next settling.
        $setAside = new TrashRecordHint(role: TrashCopyRole::REPLACED, originalPath: $originalPath, takenBy: $newVersionPath);
        $trashFileResult = $this->trashPathProvider->getTrashFile($originalPath, TrashFolder::ofTheRun(), $setAside)->log($this->resultHandler, __METHOD__);
        if ($trashFileResult->isFailure()) {
            if ($trashFileResult->getFailureReason() === TrashFailure::FolderRefused && !$taskRunFile->holdsOutput() && !$keepOutput) {
                return $this->keepBeside($originalPath, $tempFile, $newVersionPath, $trashFileResult->getMessage());
            }
            // An unavailable trash root refuses the replacement before the original moves.
            return Result::fileSystemFailure($trashFileResult->getMessage());
        }
        $trashFile = $trashFileResult->getValue();

        if ($taskRunFile->holdsOutput()) {
            // The original goes to the trash only when the output is accepted, which plans its own move.
            $this->trashPathProvider->forgetMove($trashFile);

            return $this->hold($taskRunFile, $tempFile, $newVersionPath);
        }

        // The other names keep the trashed original, so the new version is the extra copy.
        $linked = HardLinkCount::of($originalPath) > 1;

        // A new version of another name takes the sidecars along, which are written down first,
        // so a run stopped after the install leaves them for the next run to move.
        $owed = $this->sidecarFiles->writeDown($originalPath, $newVersionPath, held: $consumedSidecars)->log($this->resultHandler, __METHOD__);
        if ($owed->isFailure()) {
            $this->trashPathProvider->forgetMove($trashFile);

            return Result::fileSystemFailure($owed->getMessage());
        }
        try {

            $installResult = $this->fileTransfer->installNewVersion(
                $originalPath,
                $tempFile,
                $trashFile,
                $newVersionPath,
                $taskRunFile->getTransferProgressCallback(),
                $keepOutput,
            )
                ->log($this->resultHandler, __METHOD__);

            // The one place a claimed output temp path is released. It is here rather than in
            // each processor because seven processors issue one and two release it. The engine
            // either installed the temp file or discarded it, so unless it is kept the path is
            // gone from disk and its `runtime.temp_files` row is wrong. The sweeper does not
            // clear that row for a day, because it waits for the issuing PID to die first.
            // Under a long-lived worker those rows accumulate, and `outstandingBytes()` stats
            // every one of them on each render of the trash settings page. Processors keep
            // their own releases for the paths they abandon before reaching here.
            // An output a failed install kept is still the caller's.
            if ($installResult->isSuccess() || !$keepOutput) {
                $this->outputTempPathProvider->release($tempFile);
            }

            if ($installResult->isFailure()) {
                $this->sidecarFiles->settle($owed->getValue());
                // The record of the original's move stays only while the original is in the trash.
                if (!file_exists(WindowsLongPath::forPhp($trashFile))) {
                    $this->trashPathProvider->forgetMove($trashFile);
                }

                return Result::fileSystemFailure($installResult->getMessage());
            }
            if ($linked) {
                $taskRunFile->recordBrokenHardLink((int) @filesize(WindowsLongPath::forPhp($newVersionPath)));
            }

            // A link keeps its own time, because touch() would change the file it leads to, and so
            // does a file with other hard links, because they would take the new time.
            if (!$linked && !is_link(WindowsLongPath::forPhp($trashFile)) && file_exists(WindowsLongPath::forPhp($trashFile))) {
                // Only the file's owner may set its time, and a copy whose time stays is in the trash all the same.
                @touch(WindowsLongPath::forPhp($trashFile));
            }
            // `media_file_trash_entries` records this copy for the superseded version, so the trash
            // copy ledger leaves it out and the file's event keeps it for File History.
            $taskRunFile->addTrashFile('original', $this->trashPathProvider->toTrashRelative($trashFile), originalPath: $originalPath);

            // The file header already names a file that kept its path.
            if ($newVersionPath !== $originalPath) {
                $this->logger->info('New file: ' . LogText::path($newVersionPath), LogCategory::forClass(self::class));
            }
            $restoreCommand = $this->restoreCommand($trashFile, $originalPath, $newVersionPath);
            $this->logger->verbose(': POSIX shell: ' . CommandRedactor::redact($restoreCommand), ConsoleLabel::TO_RESTORE);

            $sidecarMoves = $this->renameSidecars($originalPath, $newVersionPath, $consumedSidecars);
            $this->sidecarFiles->followed($owed->getValue());

            return $this->record($taskRunFile, FileReplacement::make($originalPath, $newVersionPath, $trashFile, $sidecarMoves, $planned->requestedPath));
        } finally {
            // A step that threw leaves no row under this worker, which may go on to other jobs.
            $this->sidecarFiles->release($owed->getValue());
        }
    }

    /**
     * A failure for an output that is missing or empty, which never installs, or null for one
     * that holds something. An empty output goes unless the caller keeps it.
     *
     * @return Result<never>|null
     */
    private function refuseUnusableOutput(string $tempFile, bool $keepOutput): ?Result
    {
        $size = @filesize(WindowsLongPath::forPhp($tempFile));
        if (!is_file(WindowsLongPath::forPhp($tempFile)) || $size === false) {
            return Result::fileSystemFailure('Output file was not created: ' . LogText::path($tempFile))->withCategory(LogCategory::forClass(self::class));
        }
        if ($size > 0) {
            return null;
        }
        if (!$keepOutput && (@unlink(WindowsLongPath::forPhp($tempFile)) || !is_file(WindowsLongPath::forPhp($tempFile)))) {
            $this->outputTempPathProvider->release($tempFile);
        }

        return Result::fileSystemFailure('The output is empty, so nothing was installed: ' . LogText::path($tempFile))->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Refuses an install whose original is no longer the file the task's tool read, as when a
     * media manager put an upgrade under the same name or a restore put back another copy. The
     * original stays, and the output is kept: at its temp path when the caller keeps it, else
     * beside the original, or deleted when the original is gone and there is nothing to keep it
     * beside.
     *
     * @return Result<FileReplacement>
     */
    private function refuseChangedOriginal(string $originalPath, string $tempFile, string $newVersionPath, string $change, bool $keepOutput): Result
    {
        $why = sprintf('%s changed since the task read it: %s.', basename($originalPath), $change);
        if ($keepOutput) {
            return Result::fileSystemFailure($why . ' The new file was not installed and waits at ' . LogText::path($tempFile) . '.')
                ->withCategory(LogCategory::forClass(self::class));
        }
        if (!is_file(WindowsLongPath::forPhp($originalPath))) {
            if (@unlink(WindowsLongPath::forPhp($tempFile)) || !is_file(WindowsLongPath::forPhp($tempFile))) {
                $this->outputTempPathProvider->release($tempFile);
            }

            return Result::fileSystemFailure($why . ' The new file was not installed.')->withCategory(LogCategory::forClass(self::class));
        }

        return $this->keepBeside($originalPath, $tempFile, $newVersionPath, $why . ' The new file was not installed.');
    }

    /**
     * Keeps an output whose original has no trash folder to go to, beside the original under the
     * new version's name, or a numbered one when that name is taken.
     *
     * The original is untouched and nothing records a replacement, so the item fails with both
     * paths named. Only a refused folder under a reachable trash root comes here, because an
     * unavailable root would leave a second copy of every file in a run.
     *
     * @return Result<FileReplacement>
     */
    private function keepBeside(string $originalPath, string $tempFile, string $newVersionPath, string $why): Result
    {
        $keptPath = $this->uniquePathBuilder->buildUniquePathWithSuffix($newVersionPath, '');
        // move(), because a Temp Directory on another disk makes the hop a copy.
        $kept = $this->fileTransfer->move($tempFile, $keptPath, TransferOptions::labeled('keep-beside'))->log($this->resultHandler, __METHOD__);
        if ($kept->isFailure()) {
            return Result::fileSystemFailure($why . ' The new file could not be kept beside the original: ' . $kept->getMessage())
                ->withCategory(LogCategory::forClass(self::class));
        }
        $this->outputTempPathProvider->release($tempFile);

        return Result::fileSystemFailure(
            $why . ' The original stays at ' . LogText::path($originalPath) . ', and the new file was kept beside it as ' . LogText::path($keptPath) . '.',
        )->withCategory(LogCategory::forClass(self::class));
    }

    /** Returns a POSIX restore instruction that removes only a distinct replacement after the restore succeeds. */
    private function restoreCommand(string $trashFile, string $originalPath, string $newVersionPath): string
    {
        $commands = [CommandLine::create('mv')->with('--', $trashFile, $originalPath)];
        if ($newVersionPath !== $originalPath) {
            $commands[] = CommandLine::create('rm')->with('--', $newVersionPath);
        }

        $rendered = [];
        foreach ($commands as $command) {
            $rendered[] = implode(' ', array_map(
                static fn(string $argument): string => CommandLine::quoteFor($argument, false),
                $command->argv(),
            ));
        }

        return implode(' && ', $rendered);
    }

    /**
     * Hold a verified output for Staged Files instead of installing it. The output moves to
     * a held name in its own `.tmp/`, because the processor that wrote it deletes its temp
     * by name, and the item records it for the batch processor to stage. The original, its
     * sidecars and the trash are untouched, and nothing records a replacement.
     *
     * The returned transition names where the output waits, not an install.
     *
     * @return Result<FileReplacement>
     */
    private function hold(TaskRunFile $taskRunFile, string $tempFile, string $newVersionPath): Result
    {
        $originalPath = $taskRunFile->getEffectivePath();
        $heldPath = $this->outputTempPathProvider->heldPathFor($tempFile, $originalPath);
        $renamed = $this->fileTransfer->rename($tempFile, $heldPath)->log($this->resultHandler, __METHOD__);
        if ($renamed->isFailure()) {
            $this->outputTempPathProvider->release($heldPath);
            return Result::fileSystemFailure(NameMark::fromStars('The output could not be held for *Staged Files*: ') . $renamed->getMessage())
                ->withCategory(LogCategory::forClass(self::class));
        }
        $this->outputTempPathProvider->release($tempFile);

        $heldResult = $taskRunFile->holdOutput(new HeldOutput($heldPath, $newVersionPath))->log($this->resultHandler, __METHOD__);
        if ($heldResult->isFailure()) {
            if (is_file(WindowsLongPath::forPhp($heldPath)) && !@unlink(WindowsLongPath::forPhp($heldPath))) {
                $this->logger->warning('Could not remove an output that was not held: ' . LogText::path($heldPath), LogCategory::forClass(self::class));
            }
            $this->outputTempPathProvider->release($heldPath);
            return $heldResult;
        }

        $this->logger->info(NameMark::fromStars('*New file* waiting in *Staged Files*: ') . LogText::path($newVersionPath), LogCategory::forClass(self::class));

        return Result::successWithObject(FileReplacement::make($originalPath, $heldPath, null));
    }

    /**
     * Record an in-place edit followed by a version-tag bump-rename, which is the
     * mkvpropedit shape: the file was mutated in place, then renamed to the new-version
     * path. No trash is involved, because the edited file is the file. When renaming is off
     * the path is unchanged, but the transition is still recorded so mediainfo repopulates
     * the file, whose content did change.
     *
     * @return Result<FileReplacement>
     */
    public function renameInPlace(TaskRunFile $taskRunFile): Result
    {
        if ($this->runOptions->isDryRun()) {
            return Result::invalidArgumentFailure(
                'renameInPlace called during a dry run. The caller must short-circuit first.',
                LogLevel::Error,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $originalPath = $taskRunFile->getEffectivePath();
        if (!file_exists(WindowsLongPath::forPhp($originalPath))) {
            return Result::fileSystemFailure('File does not exist: ' . LogText::path($originalPath))->withCategory(LogCategory::forClass(self::class));
        }

        $plannedResult = $this->planNewVersionPath($taskRunFile);
        if ($plannedResult->isFailure()) {
            return $plannedResult;
        }
        $planned = $plannedResult->getValue();
        $this->logShortened($planned);
        $newVersionPath = $planned->path;

        $sidecarMoves = [];
        if ($newVersionPath !== $originalPath) {
            // Written down before the file moves, so a run stopped in between leaves the
            // sidecars for the next run to move rather than at a name no video has.
            $owed = $this->sidecarFiles->writeDown($originalPath, $newVersionPath)->log($this->resultHandler, __METHOD__);
            if ($owed->isFailure()) {
                return Result::fileSystemFailure('Failed to rename ' . LogText::path($originalPath) . ' -> ' . LogText::path($newVersionPath) . ': ' . $owed->getMessage())
                    ->withCategory(LogCategory::forClass(self::class));
            }
            try {
                // rename(), not move(): the version-tag bump renames a file to a sibling name in
                // its own folder, so a cross-device answer here means the path was computed
                // somewhere the caller never intended. That is a failure, not a slower copy.
                $renamed = $this->fileTransfer->rename($originalPath, $newVersionPath)
                    ->log($this->resultHandler, __METHOD__);
                if ($renamed->isFailure()) {
                    $this->sidecarFiles->settle($owed->getValue());

                    return Result::fileSystemFailure(sprintf(
                        'Failed to rename %s -> %s: %s',
                        LogText::path($originalPath),
                        LogText::path($newVersionPath),
                        $renamed->getMessage(),
                    ))->withCategory(LogCategory::forClass(self::class));
                }
                $this->logger->info('New file: ' . LogText::path($newVersionPath), LogCategory::forClass(self::class));
                $sidecarMoves = $this->renameSidecars($originalPath, $newVersionPath);
                $this->sidecarFiles->followed($owed->getValue());
            } finally {
                // A step that threw leaves no row under this worker, which may go on to other jobs.
                $this->sidecarFiles->release($owed->getValue());
            }
        }

        return $this->record($taskRunFile, FileReplacement::make($originalPath, $newVersionPath, null, $sidecarMoves, $planned->requestedPath));
    }

    /**
     * Give the item's file a name of its own before a tool edits it where it stands, so its
     * other hard links keep the original bytes.
     *
     * The file is copied through {@see FileTransfer} to an output temp path and moved over
     * its own name. The path stays the same and the bytes are unchanged, so nothing is
     * recorded but the copy's size. A failure leaves the file and its links as they were.
     *
     * @return Result<null>
     */
    public function breakHardLink(TaskRunFile $taskRunFile): Result
    {
        if ($this->runOptions->isDryRun()) {
            return Result::invalidArgumentFailure('breakHardLink called during a dry run.', LogLevel::Error)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $path = $taskRunFile->getRealPath();
        $tempResult = $this->outputTempPathProvider->forSource($path)->log($this->resultHandler, __METHOD__);
        if ($tempResult->isFailure()) {
            return Result::fileSystemFailure('Could not copy the hard-linked file: ' . $tempResult->getMessage())
                ->withCategory(LogCategory::forClass(self::class));
        }
        $tempFile = $tempResult->getValue();

        $copied = $this->fileTransfer->copy($path, $tempFile, $this->transferOptions($taskRunFile, 'hard-link-copy'))
            ->log($this->resultHandler, __METHOD__);
        $installed = $copied->isFailure()
            ? $copied
            : $this->fileTransfer->move($tempFile, $path, $this->transferOptions($taskRunFile, 'hard-link-install')->overwriting())
                ->log($this->resultHandler, __METHOD__);
        if ($installed->isFailure()) {
            if (is_file(WindowsLongPath::forPhp($tempFile)) && !@unlink(WindowsLongPath::forPhp($tempFile))) {
                $this->logger->warning('Could not remove a copy that was not installed: ' . LogText::path($tempFile), LogCategory::forClass(self::class));
            }
            $this->outputTempPathProvider->release($tempFile);
            return Result::fileSystemFailure('Could not copy the hard-linked file: ' . $installed->getMessage())
                ->withCategory(LogCategory::forClass(self::class));
        }
        $this->outputTempPathProvider->release($tempFile);

        $taskRunFile->recordBrokenHardLink((int) @filesize(WindowsLongPath::forPhp($path)));
        $taskRunFile->noteOwnChange();
        $this->logger->info('Copied the hard-linked file, so its other names keep the original: ' . LogText::name(basename($path)), LogCategory::forClass(self::class));

        return Result::success();
    }

    /**
     * Record a pure in-place content edit: the file was rewritten where it stands and keeps
     * its name. Unlike {@see renameInPlace()} no version-tag bump is attempted.
     *
     * This is the sidecar shape. A subtitle cleaned in place is not a new version of
     * anything. A `.srt` is named after the video it belongs to, so stamping `[CMv1]` into
     * it would break the pairing the library is indexed by, and a subtitle carries no
     * version identity of its own to bump. The video keeps its tag and the sidecar keeps
     * its name.
     *
     * The transition is still recorded, because that is the fact
     * {@see \App\Tasks\Batch\Processors\OutputFileReconciler} reads. Without it a task that
     * rewrote a sidecar reports `changed` with no evidence, and the reconciler marks the
     * item errored.
     *
     * $backupPath is the pre-edit copy the caller kept in the trash, and it plays the part
     * the trashed original plays for {@see installNewVersion()}. The reconciler records it on
     * the superseded row, and that record is how
     * {@see \App\Library\Restore\FileRestoreService} finds a copy whose name,
     * `<name>.ORIGINAL.srt`, differs from the file's. It is null when no copy was kept.
     *
     * @return Result<FileReplacement>
     */
    public function recordInPlaceEdit(TaskRunFile $taskRunFile, ?string $backupPath): Result
    {
        if ($this->runOptions->isDryRun()) {
            return Result::invalidArgumentFailure(
                'recordInPlaceEdit called during a dry run. The caller must short-circuit first.',
                LogLevel::Error,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $path = $taskRunFile->getEffectivePath();
        if (!file_exists(WindowsLongPath::forPhp($path))) {
            return Result::fileSystemFailure('File does not exist: ' . LogText::path($path))->withCategory(LogCategory::forClass(self::class));
        }

        return $this->record($taskRunFile, FileReplacement::make($path, $path, $backupPath));
    }

    /**
     * Install a staged rewrite at the original path and keep a trash copy for restore.
     *
     * @return Result<FileReplacement>
     */
    public function installInPlaceEdit(TaskRunFile $taskRunFile, string $tempFile): Result
    {
        if ($this->runOptions->isDryRun()) {
            return Result::invalidArgumentFailure('installInPlaceEdit called during a dry run.', LogLevel::Error)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $path = $taskRunFile->getEffectivePath();
        if (!is_file(WindowsLongPath::forPhp($path)) || !is_file(WindowsLongPath::forPhp($tempFile)) || ($size = @filesize(WindowsLongPath::forPhp($tempFile))) === false || $size === 0) {
            return Result::fileNotFoundFailure('Original or staged output is missing.')
                ->withCategory(LogCategory::forClass(self::class));
        }

        $change = $taskRunFile->originalAsRead()?->changeIn(FileStamp::of($path)) ?? '';
        if ($change !== '') {
            return Result::fileSystemFailure(sprintf('%s changed since the task read it: %s. The new file was not installed and waits at %s.', LogText::name(basename($path)), $change, LogText::path($tempFile)))
                ->withCategory(LogCategory::forClass(self::class));
        }

        // Each refusal of the trash says so with its reason, so Accept says that the trash refused.
        // The trash disk is asked for the copy's room before a folder is made for it.
        $trashResult = $this->trashPathProvider->getTrashVariantFile($path, $path, 'ORIGINAL', TrashFolder::ofTheRun(), copy: OutputRoom::trashCopyOf($path))
            ->log($this->resultHandler, __METHOD__);
        if ($trashResult->isFailure()) {
            return $trashResult->getFailureReason() === TrashFailure::NoRoom
                ? Result::fileSystemFailure('Could not archive the original: ' . $trashResult->getMessage())->withFailureReason(TrashFailure::CopyRefused)
                : $trashResult->withFailureReason(TrashFailure::CopyRefused);
        }
        $trashPath = $trashResult->getValue();

        $archived = $this->fileTransfer->copy($path, $trashPath, $this->transferOptions($taskRunFile, 'trash-original-subtitle'))
            ->log($this->resultHandler, __METHOD__);
        if ($archived->isFailure()) {
            return Result::fileSystemFailure('Could not archive the original: ' . $archived->getMessage())->withFailureReason(TrashFailure::CopyRefused);
        }

        $installed = $this->fileTransfer->move($tempFile, $path, $this->transferOptions($taskRunFile, 'install-in-place')->overwriting())
            ->log($this->resultHandler, __METHOD__);
        if ($installed->isFailure()) {
            return Result::fileSystemFailure('Could not install the staged subtitle: ' . $installed->getMessage());
        }

        $taskRunFile->addTrashFile('original_subtitle', $this->trashPathProvider->toTrashRelative($trashPath), originalPath: $path);
        $this->outputTempPathProvider->release($tempFile);

        return $this->recordInPlaceEdit($taskRunFile, $trashPath);
    }

    /**
     * Install a new file beside the item's file, such as a cover script beside its subtitle.
     * The value is where the file it replaced went in the trash, or '' when the name was free.
     *
     * The item's own file stays as it is, so nothing records a replacement on it, and the
     * caller declares the new file as an output. A file already at `$destination` moves to
     * the trash in the swap {@see installNewVersion()} makes, and the item records it as a
     * trash file so a restore finds it.
     *
     * An output that waits in Staged Files is kept at `$tempFile` when its install fails, as
     * {@see installHeldVersion()} keeps its own, because its row names it and a person may have
     * corrected its text there, so the next Accept places it.
     *
     * @param bool $keepOutput Whether a failed install leaves the output at `$tempFile`.
     * @return Result<string>
     */
    public function installBeside(TaskRunFile $taskRunFile, string $tempFile, string $destination, bool $keepOutput = false): Result
    {
        if ($this->runOptions->isDryRun()) {
            return Result::invalidArgumentFailure('installBeside called during a dry run.', LogLevel::Error)
                ->withCategory(LogCategory::forClass(self::class));
        }
        if (!is_file(WindowsLongPath::forPhp($tempFile))) {
            return Result::fileNotFoundFailure('Output file was not created: ' . LogText::path($tempFile))->withCategory(LogCategory::forClass(self::class));
        }
        $unusable = $this->refuseUnusableOutput($tempFile, $keepOutput);
        if ($unusable !== null) {
            return $unusable;
        }
        if (PathNormalizer::equalsOnDisk($destination, $taskRunFile->getEffectivePath())) {
            return Result::invalidArgumentFailure('A file installed beside another cannot take its name: ' . $destination, LogLevel::Error)
                ->withCategory(LogCategory::forClass(self::class));
        }

        if (!file_exists(WindowsLongPath::forPhp($destination))) {
            $placed = $this->fileTransfer->move($tempFile, $destination, $this->transferOptions($taskRunFile, 'install-beside'))
                ->log($this->resultHandler, __METHOD__);
            if ($placed->isFailure()) {
                return Result::fileSystemFailure('Could not install ' . basename($destination) . ': ' . $placed->getMessage());
            }
            $this->outputTempPathProvider->release($tempFile);
            $this->logger->info('New file: ' . $destination, LogCategory::forClass(self::class));

            return Result::successWithString('');
        }

        $trashResult = $this->trashPathProvider->getTrashFile($destination, TrashFolder::ofTheRun(), new TrashRecordHint(role: TrashCopyRole::REPLACED, originalPath: $destination, takenBy: $destination))
            ->log($this->resultHandler, __METHOD__);
        if ($trashResult->isFailure()) {
            return Result::fileSystemFailure($trashResult->getMessage());
        }
        $trashFile = $trashResult->getValue();

        $installed = $this->fileTransfer->installNewVersion(
            $destination,
            $tempFile,
            $trashFile,
            $destination,
            $taskRunFile->getTransferProgressCallback(),
            $keepOutput,
        )->log($this->resultHandler, __METHOD__);
        // An output a failed install kept is still the caller's, and its record keeps the sweep of
        // unrecorded temps away from it.
        if ($installed->isSuccess() || !$keepOutput) {
            $this->outputTempPathProvider->release($tempFile);
        }
        if ($installed->isFailure()) {
            return Result::fileSystemFailure('Could not replace ' . basename($destination) . ': ' . $installed->getMessage());
        }

        $taskRunFile->addTrashFile('replaced', $this->trashPathProvider->toTrashRelative($trashFile), originalPath: $destination);
        $this->logger->info('Replaced: ' . $destination, LogCategory::forClass(self::class));

        return Result::successWithString($trashFile);
    }

    /**
     * Move the item's own file to `$trashPath`, which a staged output chose when it was staged, and
     * record it as the original subtitle, so a restore finds it, for an output that goes beside the
     * file and leaves the file itself out, as a cover with Keep Original Subtitle off does.
     *
     * @return Result<string> The trash path.
     */
    public function trashOriginal(TaskRunFile $taskRunFile, string $trashPath): Result
    {
        if ($this->runOptions->isDryRun()) {
            return Result::invalidArgumentFailure('trashOriginal called during a dry run.', LogLevel::Error)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $path = $taskRunFile->getEffectivePath();
        $moved = $this->fileTransfer->move($path, $trashPath, $this->transferOptions($taskRunFile, 'trash-subtitle'))
            ->log($this->resultHandler, __METHOD__);
        if ($moved->isFailure()) {
            return Result::fileSystemFailure('Could not move ' . LogText::name(basename($path)) . ' to the trash: ' . $moved->getMessage());
        }
        $taskRunFile->addTrashFile('original_subtitle', $this->trashPathProvider->toTrashRelative($trashPath), originalPath: $path);
        $this->logger->info('Moved to the trash: ' . LogText::path($path), LogCategory::forClass(self::class));

        return Result::successWithString($trashPath);
    }

    /** Reports a staged rewrite's transfer with the file's callback and the hop's label. */
    private function transferOptions(TaskRunFile $taskRunFile, string $label): TransferOptions
    {
        $progress = $taskRunFile->getTransferProgressCallback();

        return new TransferOptions(
            progress: $progress === null ? null : static function (int $bytesDone, int $bytesTotal) use ($progress, $label): void {
                $progress($label, $bytesDone, $bytesTotal);
            },
            label: $label,
        );
    }

    /**
     * Refuse to install Matroska bytes under a name that claims another container. The
     * check reads the EBML signature, so it holds whichever processor wrote the file.
     * Installed as `.mp4`, such a file is misread by every player and by the next scan.
     *
     * @return Result<null>
     */
    private function checkContainerMatchesExtension(string $tempFile, string $installPath): Result
    {
        $extension = strtolower(FileExtension::of($installPath));
        if (in_array($extension, self::MATROSKA_EXTENSIONS, true)) {
            return Result::success('The install name matches a Matroska output.', LogLevel::Debug);
        }

        $handle = @fopen(WindowsLongPath::forPhp($tempFile), 'rb');
        if ($handle === false) {
            return Result::success('The output signature could not be read.', LogLevel::Debug);
        }
        $signature = FileRead::bytes($handle, strlen(self::EBML_SIGNATURE));
        $reason = $signature === null ? PhpErrorMessage::last('the system gave no reason') : '';
        fclose($handle);
        if ($signature === null) {
            return Result::fileSystemFailure("The output could not be read\n" . LogText::path($tempFile) . ': ' . $reason)
                ->withCategory(LogCategory::forClass(self::class));
        }

        if ($signature === self::EBML_SIGNATURE) {
            return Result::fileSystemFailure(
                'The output is Matroska but would be installed as .' . $extension . ': ' . LogText::path($installPath),
            )->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('The output is not Matroska.', LogLevel::Debug);
    }

    /**
     * Renames the sidecars of the file that moved to `$newVersionPath` and returns the moves
     * that landed, so the replacement records them. One `$held` names stays.
     *
     * @param list<string> $held
     * @return list<SidecarMove>
     */
    private function renameSidecars(string $originalPath, string $newVersionPath, array $held = []): array
    {
        $renamed = $this->sidecarFiles->renameWith($originalPath, $newVersionPath, held: $held)->log($this->resultHandler, __METHOD__);

        return $renamed->isSuccess() ? $renamed->getValue() : [];
    }

    /**
     * Record the transition on the item, translating a write-once conflict into a loud
     * failure. Such a conflict is two uncoordinated installs of the same file, which the
     * per-file mutex exists to prevent.
     *
     * @return Result<FileReplacement>
     */
    private function record(TaskRunFile $taskRunFile, FileReplacement $replacement): Result
    {
        $recordResult = $taskRunFile->recordReplacement($replacement)->log($this->resultHandler, __METHOD__);
        if ($recordResult->isFailure()) {
            return $recordResult;
        }
        // The installed file is the one a second pass of the same item reads next.
        $taskRunFile->noteOwnChange();

        return Result::successWithObject($replacement);
    }
}
