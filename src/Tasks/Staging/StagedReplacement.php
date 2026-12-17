<?php

declare(strict_types=1);

namespace App\Tasks\Staging;

use App\Config\Config;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;

/**
 * The staged outputs a run of {@see StagedRerun} replaces, and the step that removes one once the
 * run's new output for the same file exists.
 *
 * The run names the rows it replaces in its options, {@see \App\Tasks\Jobs\TaskJob::REPLACES_STAGED_OPTION},
 * so the staging skip lets those files through. When the run has a new output for such a file,
 * whether it waits in Staged Files or is installed at once, the old row is rejected as Reject
 * does it, without Skip on Later Runs, so its outputs go to the trash, and the staging run's row
 * says a later run replaced the output. A run that fails, is
 * stopped, or skips the file never reaches this step, so the old output and its row stay as they
 * were.
 */
class StagedReplacement
{
    public function __construct(
        private readonly Config                 $config,
        private readonly StagedOutputRepository $stagedOutputs,
        private readonly StagedOutputDecisions  $decisions,
        private readonly ResultHandler          $resultHandler,
    ) {}

    /** Whether this run replaces any staged output. */
    public function replacesAny(): bool
    {
        return $this->config->runOptions()->getReplacedStagedIds() !== [];
    }

    /**
     * The staged row of `$taskKey` this run replaces for the file, or null when it replaces none
     * for it or the row is gone already.
     */
    public function replacedFor(string $taskKey, ?int $mediaFileId): ?StagedOutput
    {
        $ids = $this->config->runOptions()->getReplacedStagedIds();
        if ($ids === [] || $mediaFileId === null || $mediaFileId < 1) {
            return null;
        }
        $rows = $this->stagedOutputs->findMany($ids)->log($this->resultHandler, __METHOD__);
        if ($rows->isFailure()) {
            return null;
        }
        foreach ($rows->getValue() as $row) {
            if ($row->taskKey === $taskKey && $row->mediaFileId === $mediaFileId) {
                return $row;
            }
        }

        return null;
    }

    /**
     * Rejects the replaced row, so its outputs go to the trash and the new output takes its place.
     * A row that could not be rejected stays, and the failure says why.
     *
     * @return Result<null>
     */
    public function retire(StagedOutput $row): Result
    {
        $rejected = $this->decisions->reject([$row->id], false, replaced: true)->log($this->resultHandler, __METHOD__);
        if ($rejected->isFailure()) {
            return Result::fileSystemFailure(sprintf(
                'The output of %s that waited in Staged Files could not be replaced: %s',
                LogText::name(basename($row->sourcePath)),
                ReaderMessage::of($rejected),
            ))->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Replaced the staged output of ' . LogText::name(basename($row->sourcePath)) . '.', LogLevel::Info)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
