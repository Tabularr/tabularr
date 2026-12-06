<?php

declare(strict_types=1);

namespace App\Tasks\Execution\Support;

use App\Config\Cli\RunOptions;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Core\Files\FileTransfer;
use App\Core\Files\TransferOptions;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\Cast;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashFolder;
use App\Library\Cleanup\TrashPathProvider;
use App\Library\Files\DeleteReason;
use App\Library\Files\MediaFileEventRepository;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Models\MediaFile;
use App\Library\TitleTags\TitleTagPolicyService;
use App\MediaInfo\History\MediaInfoHistory;
use App\MediaManager\MediaManagerFileReaders;
use App\MediaManager\Repositories\UpgradeReplacementRepository;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\JobFileEffect;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Tasks\System\CleanUpAfterUpgradesSystemTask;

/** Trashes recorded task outputs that a media manager upgrade replaced under their previous names. */
class WebhookUpgradeCleanup
{
    public function __construct(
        private readonly UpgradeReplacementRepository $replacements,
        private readonly MediaManagerFileReaders $readers,
        private readonly TrashPathProvider $trash,
        private readonly FileTransfer $transfer,
        private readonly MediaFileLifecycleRepository $files,
        private readonly MediaFileEventRepository $events,
        private readonly MediaWriteTransaction $transaction,
        private readonly TaskJobLifecycleRepository $jobs,
        private readonly TaskQueueRepository $queue,
        private readonly RunOptions $options,
        private readonly LoggerInterface $logger,
        private readonly ResultHandler $resultHandler,
        private readonly MediaInfoHistory $mediaInfoHistory,
        private readonly TitleTagPolicyService $titleTagPolicies,
    ) {}

    /**
     * @param array<mixed> $upgrades The translated replacement facts saved by the webhook boundary.
     * @param TrashFolder $trashFolder The folder of the task that cleans up, which takes every file
     *     an upgrade replaced.
     * @return Result<int>
     */
    public function clean(array $upgrades, int $jobId, string $taskKey, TrashFolder $trashFolder): Result
    {
        if ($this->options->isDryRun()) {
            return Result::successWithInt(0);
        }
        $count = 0;
        foreach ($upgrades as $upgrade) {
            if (!is_array($upgrade)) {
                continue;
            }
            $type = Cast::toString($upgrade['type'] ?? null);
            $old = Cast::toString($upgrade['file'] ?? null);
            $title = Cast::toString($upgrade['title'] ?? null);
            $new = Cast::toString($upgrade['upgrade'] ?? null);
            $deletedId = Cast::toString($upgrade['id'] ?? null);
            $result = $this->cleanOne($type, $old, $title, $new, $deletedId, $jobId, $taskKey, $trashFolder)->log($this->resultHandler, __METHOD__);
            if ($result->isFailure()) {
                return $result;
            }
            $count += $result->getValue() ? 1 : 0;
        }
        return Result::successWithInt($count);
    }

    /** @return Result<bool> */
    private function cleanOne(string $type, string $old, string $title, string $new, string $deletedId, int $jobId, string $taskKey, TrashFolder $trashFolder): Result
    {
        $reader = $this->readers->forType($type);
        clearstatcache();
        if ($reader === null || $old === '' || $title === '' || $new === '' || $jobId < 1
            || file_exists(WindowsLongPath::forPhp($old))
            || !$this->insideTitle($old, $title, true) || !$this->insideTitle($new, $title, true)) {
            return Result::successWithBool(false);
        }
        $found = $this->replacements->findCandidate($old, $title, $type, $deletedId)->log($this->resultHandler, __METHOD__);
        if ($found->isFailure()) {
            return $found;
        }
        $file = $found->getValue();
        if ($file === null || !$this->matchesDisk($file, $title) || PathNormalizer::equalsOnDisk($file->filePath, $new)) {
            return Result::successWithBool(false);
        }
        $known = $reader->knownFilePaths($title)->log($this->resultHandler, __METHOD__);
        if ($known->isFailure() || $known->isNoOp()) {
            return Result::successWithBool(false);
        }
        foreach ($known->getValue() as $path) {
            $absolute = PathNormalizer::isAbsolute($path) ? $path : $title . '/' . $path;
            if (PathNormalizer::equalsOnDisk($absolute, $file->filePath)) {
                return Result::successWithBool(false);
            }
        }
        $protection = $this->titleTagPolicies->protectionFromReplacement($file->filePath)->log($this->resultHandler, __METHOD__);
        if ($protection->isFailure()) {
            return Result::databaseFailure('Could not read the safety policies.')->withCause($protection);
        }
        $named = $protection->getValue();
        $seeded = $this->jobs->seedJobFiles($jobId, [['mediaFileId' => $file->id, 'path' => $file->filePath]])->log($this->resultHandler, __METHOD__);
        if ($seeded->isFailure()) {
            return $seeded;
        }
        if ($named !== null) {
            $this->jobs->updateJobFileStatus($jobId, $file->id, 'skipped', reportJson: FileReport::protectedBy($named->policyName)->toJson())
                ->log($this->resultHandler, __METHOD__);
            return Result::successWithBool(false);
        }
        $claim = $this->queue->tryClaimFileForProcessing($jobId, $file->id, $file->filePath)->log($this->resultHandler, __METHOD__);
        if ($claim->isFailure()) {
            return $claim;
        }
        if (!$claim->getValue()) {
            $this->jobs->updateJobFileStatus(
                $jobId,
                $file->id,
                'skipped',
                reportJson: FileReport::summary(CleanUpAfterUpgradesSystemTask::ANOTHER_TASK_HAS_IT)->toJson(),
            )
                ->log($this->resultHandler, __METHOD__);
            return Result::successWithBool(false);
        }
        $changed = false;
        $failed = false;
        try {
            $again = $this->replacements->findCandidate($old, $title, $type, $deletedId)->log($this->resultHandler, __METHOD__);
            if ($again->isFailure()) {
                $failed = true;
                return $again;
            }
            if ($again->getValue()?->id !== $file->id || file_exists(WindowsLongPath::forPhp($old)) || !$this->matchesDisk($file, $title)) {
                return Result::successWithBool(false);
            }
            $result = $this->move($file, $new, $type, $jobId, $taskKey, $trashFolder)->log($this->resultHandler, __METHOD__);
            $failed = $result->isFailure();
            $changed = !$failed && $result->getValue();
            return $result;
        } finally {
            $this->queue->releaseFileClaim($jobId, $file->id, $file->filePath)->log($this->resultHandler, __METHOD__);
            $this->jobs->updateJobFileStatus(
                $jobId,
                $file->id,
                $failed ? 'errored' : ($changed ? 'completed' : 'skipped'),
                effect: $changed ? JobFileEffect::Changed : null,
                reportJson: FileReport::summary($changed ? 'Moved to trash by a media manager upgrade' : CleanUpAfterUpgradesSystemTask::LEFT_IN_PLACE)->toJson(),
            )
                ->log($this->resultHandler, __METHOD__);
        }
    }

    /** Resolves the existing parent for a missing path so a symlink cannot leave the title folder. */
    private function insideTitle(string $path, string $title, bool $missing = false): bool
    {
        $root = PathNormalizer::landingPath($title);
        $actual = PathNormalizer::landingPath($missing ? dirname($path) : $path);
        return $root !== false && $actual !== false
            && PathNormalizer::isAncestorOrEqualOnDisk($title, $path)
            && PathNormalizer::isAncestorOrEqualOnDisk($root, $actual);
    }

    /**
     * Refuses a replacement path whose current size no longer matches the installed row. Size
     * alone, not mtime, because a network mount's reported mtime can still be settling after
     * the write that installed the row. The live media manager check right after this one is
     * what confirms the path is no longer tracked.
     * @phpstan-impure
     */
    private function matchesDisk(MediaFile $file, string $title): bool
    {
        clearstatcache(true, WindowsLongPath::forPhp($file->filePath));
        $stat = @stat(WindowsLongPath::forPhp($file->filePath));
        return $stat !== false && is_file(WindowsLongPath::forPhp($file->filePath))
            && $stat['size'] === $file->fileSize
            && $this->insideTitle($file->filePath, $title);
    }

    /** @return Result<bool> */
    private function move(MediaFile $file, string $upgrade, string $type, int $jobId, string $taskKey, TrashFolder $trashFolder): Result
    {
        $target = $this->trash->getTrashFile($file->filePath, $trashFolder)->log($this->resultHandler, __METHOD__);
        if ($target->isFailure()) {
            return $target;
        }
        $destination = $target->getValue();
        $reason = ConnectionTypeCatalog::label($type) . ' upgrade ' . $upgrade . ' replaced ' . $file->filePath . '.';
        $detailsJson = Json::encodeStored(['reason' => $reason, 'upgrade_path' => $upgrade, 'trashed_path' => $destination]);
        if ($detailsJson === null) {
            return Result::invalidJsonFailure('Could not encode the upgrade replacement record.');
        }
        $moved = $this->transfer->move($file->filePath, $destination, TransferOptions::labeled('upgrade trash'))
            ->log($this->resultHandler, __METHOD__);
        if ($moved->isFailure()) {
            return $moved;
        }
        $recorded = $this->transaction->run(function () use ($file, $destination, $jobId, $taskKey, $detailsJson): Result {
            $deleted = $this->files->softDeleteFile($file->id, DbClock::now(), DeleteReason::MEDIA_MANAGER_UPGRADED, $destination)
                ->log($this->resultHandler, __METHOD__);
            if ($deleted->isFailure()) {
                return $deleted;
            }
            if ($deleted->getValue() !== 1) {
                return Result::databaseFailure('The file changed before its upgrade replacement could be recorded.');
            }
            return $this->events->record($file->id, null, $jobId, $taskKey, 'changed', $detailsJson)
                ->log($this->resultHandler, __METHOD__);
        });
        if ($recorded === null || $recorded->isFailure()) {
            $this->transfer->move($destination, $file->filePath, TransferOptions::labeled('upgrade trash rollback'))
                ->log($this->resultHandler, __METHOD__);
            return Result::databaseFailure('Could not record the file replaced by the upgrade.');
        }
        // The replaced version keeps its MediaInfo for a compare, because the next scan of
        // its folder deletes the MediaInfo of every retired version there.
        $this->mediaInfoHistory->keepReplaced($file->id)->log($this->resultHandler, __METHOD__);
        $this->logger->info('Moved ' . LogText::path($file->filePath) . ' to trash because ' . $reason, LogCategory::forClass(self::class));
        return Result::successWithBool(true);
    }
}
