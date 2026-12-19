<?php

declare(strict_types=1);

namespace App\Tasks\Staging;

use App\Config\Config;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;

/**
 * The staged outputs a run replaces, and the step that removes one once the run's new output for
 * the same file exists: the rows a run of {@see StagedRerun} names, and the row of the same task
 * whose original another program changed, which any run of that task replaces.
 *
 * The run names the rows it replaces in its options, {@see \App\Tasks\Jobs\TaskJob::REPLACES_STAGED_OPTION},
 * so the staging skip lets those files through. When the run has a new output for such a file,
 * whether it waits in Staged Files or is installed at once, the old row is rejected as Reject
 * does it, without Skip on Later Runs, so its outputs go to the trash, and the staging run's row
 * says a later run replaced the output. A run that fails, is
 * stopped, or skips the file never reaches this step, so the old output and its row stay as they
 * were.
 *
 * A row is the file's by the original's file ID, or by the original's path once that row has
 * ended, because another program, such as Sonarr upgrading the file or a person's mkvpropedit, may
 * change the original while its output waits, and the next scan then ends the original's row and
 * gives the file at its path a new one. Without the path the rerun would stage a second output
 * beside the old one, which Accept refuses because its original changed. A run from the Tasks page
 * or a schedule names no row, and the skip of a file whose output waits knows the file by its new
 * row, so it works the file, and it replaces the task's row at the file's path whose original's
 * row ended as a rerun does, so one row waits for the file.
 */
class StagedReplacement
{
    public function __construct(
        private readonly Config                 $config,
        private readonly StagedOutputRepository $stagedOutputs,
        private readonly StagedOutputDecisions  $decisions,
        private readonly ResultHandler          $resultHandler,
        private readonly MediaFileRepository    $mediaFiles,
    ) {}

    /**
     * Whether this run may replace a staged output: it names rows, or an output of the task waits
     * for some file. A failed read says no, so the waiting rows stay as they were.
     */
    public function replacesAny(string $taskKey): bool
    {
        if ($this->config->runOptions()->getReplacedStagedIds() !== []) {
            return true;
        }
        $waiting = $this->stagedOutputs->hasWaiting($taskKey)->log($this->resultHandler, __METHOD__);

        return $waiting->isSuccess() && $waiting->getValue() === 1;
    }

    /**
     * The staged row of `$taskKey` this run replaces for the file, or null when it replaces none
     * for it or the row is gone already. `$sourcePath` is where the file is, which finds a row
     * whose original's row has ended at that path, among the rows a rerun names and then among the
     * task's other rows.
     */
    public function replacedFor(string $taskKey, ?int $mediaFileId, ?string $sourcePath = null): ?StagedOutput
    {
        if ($mediaFileId === null || $mediaFileId < 1) {
            return null;
        }
        $ids = $this->config->runOptions()->getReplacedStagedIds();
        $named = $ids === [] ? null : $this->namedFor($ids, $taskKey, $mediaFileId, $sourcePath);

        return $named ?? ($sourcePath === null ? null : $this->changedOriginalAt($taskKey, $mediaFileId, $sourcePath));
    }

    /**
     * The task's row at the file's path whose original's row has ended, which the run replaces
     * whether or not it names it. A row of this very file is the output that waits for it, which
     * the run's skip passes over, and a failed read takes none.
     */
    private function changedOriginalAt(string $taskKey, int $mediaFileId, string $sourcePath): ?StagedOutput
    {
        $rows = $this->stagedOutputs->findWaitingAt($taskKey, $sourcePath)->log($this->resultHandler, __METHOD__);
        if ($rows->isFailure()) {
            return null;
        }
        $others = array_values(array_filter($rows->getValue(), static fn(StagedOutput $row): bool => $row->mediaFileId !== $mediaFileId));

        return $others === [] ? null : $this->withEndedOriginal($others);
    }

    /**
     * The row among those a rerun names that is the file's, by its file ID or by its path.
     *
     * @param list<int> $ids
     */
    private function namedFor(array $ids, string $taskKey, int $mediaFileId, ?string $sourcePath): ?StagedOutput
    {
        $rows = $this->stagedOutputs->findMany($ids)->log($this->resultHandler, __METHOD__);
        if ($rows->isFailure()) {
            return null;
        }
        $atPath = [];
        foreach ($rows->getValue() as $row) {
            if ($row->taskKey !== $taskKey) {
                continue;
            }
            if ($row->mediaFileId === $mediaFileId) {
                return $row;
            }
            if ($sourcePath !== null && PathNormalizer::onDiskKey($row->sourcePath) === PathNormalizer::onDiskKey($sourcePath)) {
                $atPath[] = $row;
            }
        }

        return $atPath === [] ? null : $this->withEndedOriginal($atPath);
    }

    /**
     * The first of these rows whose original's row has ended, because a row whose original still
     * has a live row elsewhere belongs to that file, and a failed read takes none.
     *
     * @param non-empty-list<StagedOutput> $rows
     */
    private function withEndedOriginal(array $rows): ?StagedOutput
    {
        $live = $this->mediaFiles->findLiveFilePathsByIds(array_map(static fn(StagedOutput $row): int => $row->mediaFileId, $rows))
            ->log($this->resultHandler, __METHOD__);
        if ($live->isFailure()) {
            return null;
        }
        foreach ($rows as $row) {
            if (!isset($live->getValue()[$row->mediaFileId])) {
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
                NameMark::fromStars('The output of %s that waited in *Staged Files* could not be replaced: %s'),
                LogText::name(basename($row->sourcePath)),
                ReaderMessage::of($rejected),
            ))->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Replaced the staged output of ' . LogText::name(basename($row->sourcePath)) . '.', LogLevel::Info)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
