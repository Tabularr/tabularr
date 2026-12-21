<?php

declare(strict_types=1);

namespace App\Tasks\Staging;

use App\Core\Files\FileStamp;
use App\Core\Files\FileTransfer;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Files\TransferOptions;
use App\Core\Files\WritePolicy;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\DirectoryTools;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashLocations;
use App\Library\Files\TrashCopy;
use App\Library\Files\TrashCopyRepository;
use App\Tasks\Batch\Results\JobFileEffect;
use App\Tasks\Jobs\TaskJobLifecycleRepository;

/**
 * Brings a rejected staged output back from the trash to wait in Staged Files, so it can be
 * accepted without running the task again. It never touches the live file.
 *
 * A rejection keeps the row's columns in `staged_output_rejections`, and each output it moved has
 * a `task_trash_copies` row with the same run and file. An output with several files returns
 * whole, because a partial output cannot be accepted. A purged source file does not refuse it,
 * because a staged output finds its original by path.
 */
class StagedOutputReturner
{
    public function __construct(
        private readonly StagedOutputRepository $stagedOutputs,
        private readonly TrashCopyRepository $copies,
        private readonly TrashLocations $locations,
        private readonly FileTransfer $fileTransfer,
        private readonly OutputTempPathProvider $outputTemps,
        private readonly WritePolicy $writePolicy,
        private readonly DirectoryTools $directoryTools,
        private readonly TaskJobLifecycleRepository $jobLifecycle,
        private readonly StagedOutputNotifier $notifier,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
    ) {}

    /** Why this output cannot return, or '' when it can. The page asks once per rendered row. */
    public function refusal(TrashCopy $copy): string
    {
        $loaded = $this->load($copy);
        if ($loaded->isFailure()) {
            return ReaderMessage::of($loaded);
        }

        return '';
    }

    /**
     * Moves every file of the output into a fresh output temp file and writes its row back. A
     * move or a write that fails puts back the files already moved.
     *
     * @return Result<string> The source path of the output that returned.
     */
    public function returnToStaged(TrashCopy $copy): Result
    {
        $loaded = $this->load($copy);
        if ($loaded->isFailure()) {
            return $loaded;
        }
        /** @var array{output: StagedOutput, copies: array<string, TrashCopy>} $state */
        $state = $loaded->getValue();
        $output = $state['output'];

        /** @var array<string, string> $moved */
        $moved = [];
        $files = [];
        foreach ($output->files as $file) {
            if (!$file->role->holdsTemp()) {
                $files[] = $file;
                continue;
            }
            $trashCopy = $state['copies'][PathNormalizer::onDiskKey($file->finalPath)];
            $source = $this->locations->resolveEntry($trashCopy->trashPath);
            $temp = $this->outputTemps->forDestination($file->finalPath, $output->sourcePath)->log($this->resultHandler, __METHOD__);
            if ($source === null || $temp->isFailure()) {
                $this->putBack($moved);

                return Result::fileSystemFailure('Could not prepare a temp file for ' . LogText::name(basename($file->finalPath)) . '.')
                    ->withCategory(LogCategory::forClass(self::class));
            }
            $move = $this->fileTransfer->move($source, $temp->getValue(), new TransferOptions(preserveMtime: true, label: 'staged-return'))
                ->log($this->resultHandler, __METHOD__);
            if ($move->isFailure()) {
                $this->outputTemps->release($temp->getValue());
                $this->putBack($moved);

                return Result::fileSystemFailure('Could not move ' . LogText::name(basename($file->finalPath)) . ' out of the trash: ' . ReaderMessage::of($move))->withCause($move)
                    ->withCategory(LogCategory::forClass(self::class));
            }
            $moved[$temp->getValue()] = $source;
            $files[] = $file->withTempPath($temp->getValue());
        }

        $staged = $this->stagedOutputs->stage(
            $output->jobId,
            $output->taskKey,
            $output->mediaFileId,
            $output->sourcePath,
            $output->sourceSize,
            $output->sourceMtime,
            $files,
            $output->report,
            $output->bytes,
            $output->reviewReason,
        )->log($this->resultHandler, __METHOD__);
        if ($staged->isFailure()) {
            $this->putBack($moved);

            return $staged;
        }

        $copyIds = array_values(array_map(static fn(TrashCopy $row): int => $row->id, $state['copies']));
        $deleted = $this->copies->delete($copyIds)->log($this->resultHandler, __METHOD__);
        if ($deleted->isFailure()) {
            return $deleted;
        }
        $this->stagedOutputs->deleteRejectedOutput($output->jobId, $output->mediaFileId)->log($this->resultHandler, __METHOD__);
        $this->stagedOutputs->allowAgain($output->taskKey, $output->mediaFileId)->log($this->resultHandler, __METHOD__);
        $this->jobLifecycle->updateJobFileStatus(
            $output->jobId,
            $output->mediaFileId,
            'evaluated',
            null,
            JobFileEffect::Staged,
            $output->report?->toJson(),
        )->log($this->resultHandler, __METHOD__);

        foreach ($moved as $source) {
            $root = $this->locations->rootOf($source);
            if ($root !== null) {
                $this->directoryTools->pruneEmptyParents($source, $root);
            }
        }
        $this->notifier->changed([$staged->getValue()]);
        $this->notifier->skipChanged($output->taskKey, $output->mediaFileId, [$output->jobId]);
        $this->logger->info('Returned the rejected output of ' . LogText::path($output->sourcePath) . NameMark::fromStars(' to *Staged Files*.'), LogCategory::forClass(self::class));

        return Result::successWithString($output->sourcePath, 'Rejected output returned.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The output and its copies by final path, or a failure whose message is the refusal.
     *
     * @return Result<array{output: StagedOutput, copies: array<string, TrashCopy>}>
     */
    private function load(TrashCopy $copy): Result
    {
        $found = $this->stagedOutputs->findRejectedOutput($copy->jobId, $copy->mediaFileId)->log($this->resultHandler, __METHOD__);
        if ($found->isFailure()) {
            return $found;
        }
        $output = $found->getValue();
        if (!$output instanceof StagedOutput) {
            return Result::logicFailure(NameMark::fromStars('This rejected output kept no review record, so it cannot return to *Staged Files*.'), LogLevel::Debug);
        }

        $waiting = $this->stagedOutputs->isWaiting($output->taskKey, $output->mediaFileId, $output->sourcePath)->log($this->resultHandler, __METHOD__);
        if ($waiting->isFailure()) {
            return $waiting;
        }
        if ($waiting->getValue() === 1) {
            return Result::logicFailure(NameMark::fromStars('Another output of this file waits in *Staged Files*. Accept or reject it first.'), LogLevel::Debug);
        }

        if (!$output->sourceStamp()->matches(FileStamp::of($output->sourcePath))) {
            return Result::logicFailure('The original file changed after this output was made, so the output belongs to a version that is gone.', LogLevel::Debug);
        }

        $rows = $this->copies->rejectedOutput($output->jobId, $output->mediaFileId)->log($this->resultHandler, __METHOD__);
        if ($rows->isFailure()) {
            return $rows;
        }
        /** @var array<string, TrashCopy> $byFinalPath */
        $byFinalPath = [];
        foreach ($rows->getValue() as $row) {
            $byFinalPath[PathNormalizer::onDiskKey($row->originalPath ?? '')] = $row;
        }
        foreach ($output->files as $file) {
            if (!$file->role->holdsTemp()) {
                continue;
            }
            $row = $byFinalPath[PathNormalizer::onDiskKey($file->finalPath)] ?? null;
            if ($row === null || $this->locations->resolveEntry($row->trashPath) === null) {
                return Result::logicFailure(LogText::name(basename($file->finalPath)) . ' is no longer in the trash, and an output cannot return in part.', LogLevel::Debug);
            }
            $verdict = $this->writePolicy->verdictFor($file->finalPath);
            if ($verdict->isRefused()) {
                return Result::logicFailure('This output cannot return: ' . $verdict->message, LogLevel::Debug);
            }
        }

        return Result::successWithArray(['output' => $output, 'copies' => $byFinalPath], '', LogLevel::Debug);
    }

    /**
     * Returns files to the trash after a failed return, and logs any that could not go back.
     *
     * @param array<string, string> $moved Each temp path and the trash path it came from.
     */
    private function putBack(array $moved): void
    {
        foreach ($moved as $temp => $source) {
            $back = $this->fileTransfer->move($temp, $source, new TransferOptions(preserveMtime: true, label: 'staged-return-undo'))
                ->log($this->resultHandler, __METHOD__);
            if ($back->isFailure()) {
                $this->logger->error('A returned output could not go back to the trash and is at ' . $temp, LogCategory::forClass(self::class));
                continue;
            }
            $this->outputTemps->release($temp);
        }
    }
}
