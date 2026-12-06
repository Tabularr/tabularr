<?php

declare(strict_types=1);

namespace App\Tasks\User\Fix;

use App\Config\Config;
use App\Core\Database\BuiltQuery;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Process\ExternalTool;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Utils\RemuxProcessorResolver;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\ToolFiles;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Facts\LiveFileQuery;
use DI\DependencyException;
use DI\NotFoundException;

/** @return Result<null> */
#[Task(
    key          : '03f0ea67',
    label        : 'Fix IsStreamable',
    writesFiles  : true,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    stagesOutput : true,
    description  : 'Files MediaInfo reports as not streamable are remuxed in their own container. An MP4\'s index or an MKV\'s track list moves to the start, so a player can begin sooner.',
    icon         : 'fa-circle-check',
    category     : 'fix',
    defaults     : [
        'include_extensions' => ['avi', 'divx', 'flv', 'm2ts', 'm4v', 'mkv', 'mov', 'mp4', 'mpeg', 'mpg', 'mts', 'ts', 'webm', 'wmv'],
    ],
    optionsSchema: [],
    mutatesFiles : true,
    leavesDiscTreesWhole: true,
    toolsFor: [
        ToolFiles::MKV => [ExternalTool::MkvMerge],
        ToolFiles::OTHER_FILE => [ExternalTool::Ffmpeg],
        'Every file it remuxes' => [ExternalTool::MediaInfo],
        ToolFiles::UNREAD => [ExternalTool::MediaInfo],
        ToolFiles::NO_MEDIAINFO_TRACKS => [ExternalTool::Ffprobe],
    ],
)]
class FixIsStreamable extends AbstractBatchProcessor
{
    #[SkipReason(when: 'The run picked its own files or targets, and the MediaInfo the library holds says the file is already streamable.')]
    private const string ALREADY_STREAMABLE = 'The file is already streamable';

    #[SkipReason(when: 'The run picked its own files or targets, and MediaInfo reports no IsStreamable for the container of the file, such as MPEG-TS, MPEG-PS, or Windows Media. A remux keeps the container, so the check after it could never pass.')]
    private const string NO_STREAMABLE_FLAG = 'MediaInfo reports no IsStreamable for {container}';

    public function __construct(
        Config                 $config,
        LoggerInterface        $logger,
        ResultHandler          $resultHandler,
        private readonly MediaInfoService       $mediainfoService,
        private readonly RemuxProcessorResolver $remuxProcessorResolver,
        private readonly TaskRunFileFactory       $taskRunFileFactory,
        private readonly LiveFileQuery          $liveFileQuery,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    #[\Override]
    public function getDefaultSearchMode(): string
    {
        return SearchMode::QUERY;
    }

    #[\Override]
    public function getSearchQuery(): ?BuiltQuery
    {
        return $this->liveFileQuery->select(SqlFragment::raw(<<<SQL
            EXISTS (
                SELECT 1 FROM mediainfo_general_tracks mg
                WHERE mg.media_file_id = mf.id AND mg.is_streamable != 1
            )
            SQL), new SqlPlaceholderAllocator());
    }

    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $this->logger->debug('processItem: ' . LogText::path($taskRunFile->getRealPath()), LogCategory::forClass(self::class));
        $originalPath = $taskRunFile->getRealPath();
        if (!$this->shouldSkipFiltering()) {
            $getMediaInfoResult = $this->mediainfoService->getMediaInfo($taskRunFile)
                ->log($this->resultHandler, __METHOD__);
            if ($getMediaInfoResult->isFailure()) {
                return Result::runtimeFailure('Could not read the MediaInfo')->withCause($getMediaInfoResult);
            }
            /** @var MediaInfoRecord $mediainfo */
            $mediainfo = $getMediaInfoResult->getValue();

            if ($this->isStreamable($mediainfo)) {
                return ItemResult::unchanged(TaskSkip::of(self::ALREADY_STREAMABLE), 'File isStreamable.');
            }
            // MediaInfo holds the flag only for a container with an index it can place, such as
            // MP4 or MKV. A remux keeps the container, so the output would fail the check too.
            $general = $mediainfo->general;
            if ($general !== null && $general->isStreamable === null) {
                return $this->skippedItem(
                    TaskSkip::of(self::NO_STREAMABLE_FLAG, container: $general->format ?? 'this container'),
                    LogCategory::forClass(self::class),
                );
            }
        }

        if ($this->runOptions->isDryRun()) {
            return Result::successWithObject(
                (new ProcessOutcomeBuilder())
                    ->markWouldChange()
                    ->report(FileReport::summary('Would move ' . self::movedPart($taskRunFile) . ' to the start of the file'))
                    ->build(),
            );
        }

        // The file is about to be remuxed, so it is claimed for the whole remux and
        // install.
        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }

        $moved = self::movedPart($taskRunFile);
        $remuxProcessor = $this->remuxProcessorResolver->resolvePrimaryProcessor($taskRunFile);
        $remuxProcessor->setIsDryRun($this->runOptions->isDryRun());
        $remuxProcessor->setIsIgnoreErrors($this->runOptions->isIgnoreErrors());
        $remuxProcessor->setFinalize(false);

        $remuxResult = $remuxProcessor->remux($taskRunFile)->log($this->resultHandler, __METHOD__);
        if ($remuxResult->isFailure()) {
            return Result::runtimeFailure('Could not remux the file')->withCause($remuxResult);
        }

        $tempFile = $this->remuxProcessorResolver->resolveTempFile($remuxProcessor);
        try {
            $tempTaskRunFile = $this->taskRunFileFactory->createTaskRunFile($tempFile);
        } catch (DependencyException|NotFoundException $e) {
            return Result::dependencyFailure("Could not read the output file\n" . $e->getMessage());
        }

        $getTempMediaInfoResult = $this->mediainfoService->getMediaInfo($tempTaskRunFile)
            ->log($this->resultHandler, __METHOD__);
        if ($getTempMediaInfoResult->isFailure()) {
            $getTempMediaInfoResult = $this->mediainfoService->getMediaInfoForPathInMemory($tempFile)
                ->log($this->resultHandler, __METHOD__);
            if ($getTempMediaInfoResult->isFailure()) {
                return Result::runtimeFailure('Could not read the output file')->withCause($getTempMediaInfoResult);
            }
        }
        /** @var MediaInfoRecord $tempMediaInfo */
        $tempMediaInfo = $getTempMediaInfoResult->getValue();

        if (!$this->isStreamable($tempMediaInfo)) {
            return Result::commandFailure('The output is still not streamable');
        }

        $finalizeResult = $remuxProcessor->finalize($taskRunFile)->log($this->resultHandler, __METHOD__);
        if ($finalizeResult->isFailure()) {
            return Result::runtimeFailure('Could not install the fixed file')->withCause($finalizeResult);
        }

        $this->logger->info('File is now Streamable.');

        // The install choke point recorded the replacement on the item, and the reconciler
        // derives the lineage from it. The task declares no path.
        return Result::successWithObject(
            (new ProcessOutcomeBuilder())
                ->markChanged()
                ->markNeedsUpdate()
                ->report(FileReport::summary('Moved ' . $moved . ' to the start of the file'))
                ->build(),
        );
    }

    #[\Override]
    public function processItemCleanup(TaskRunFile $taskRunFile): void
    {
        $this->remuxProcessorResolver->cleanupAll();
    }

    /**
     * What the remux moves. MediaInfo reads a Matroska file as streamable when its track list
     * comes before its first cluster, wherever its index is, and any other by its index.
     */
    private static function movedPart(TaskRunFile $taskRunFile): string
    {
        return in_array(strtolower($taskRunFile->getExtension()), ['mkv', 'webm'], true) ? 'the track list' : 'the index';
    }

    private function isStreamable(MediaInfoRecord $mediainfo): bool
    {
        return $mediainfo->general?->isStreamable === true;
    }
}
