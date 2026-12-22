<?php

declare(strict_types=1);

namespace App\Tasks\TrackRemoval;

use App\Config\Config;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\MessageAudience;
use App\Core\Models\Result;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Formats\VideoContainers;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\MediaProcessing\Pipeline\Services\TrackRemovalWriter;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Execution\TaskOptionRequirements;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Plans\TaskPlanRegistry;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackFileSnapshot;
use App\Tasks\TrackEdit\TrackSnapshotService;
use App\Tasks\TrackSelection\TrackTaskOption;

/** Applies a configured selection while preserving original stream orders for the writer. */
abstract class AbstractTrackRemovalTask extends AbstractBatchProcessor
{
    #[SkipReason(when: 'The file has no track of the kind the task removes.')]
    private const string NO_TRACKS = 'The file has no {kind} tracks';

    #[SkipReason(when: 'No track matches the options, and the report says why each track stays.')]
    private const string NO_MATCH = 'No {kind} track matches these options';

    #[SkipReason(when: 'Every track the options would remove is one a person chose to keep in Keep Tracks on the staged output of an earlier run.')]
    private const string EVERY_REMOVAL_KEPT = 'Every {kind} track these options would remove is one you chose to keep';

    #[SkipReason(when: 'The file is in a container the task cannot rewrite, such as AVI or WebM.', blocked: true)]
    private const string OTHER_CONTAINER = '{tracks} are removed from MKV, MP4, M4V, and MOV files only. Convert this video to MKV first';

    #[SkipReason(when: 'The languages to keep name `original`, and the title has no original language, so the task cannot tell which track to keep. Every track stays.', blocked: true)]
    private const string NO_ORIGINAL_TO_KEEP = '{option} names original, and the title has no original language';

    /**
     * Whether $options remove tracks by their position and by no other rule, which a schedule
     * refuses, because the track after a removed one moves into its position and the next run
     * removes it too, until the file holds no more of them.
     *
     * @param array<string, mixed> $options
     * @param list<string> $otherRules The option keys of every rule but the positions.
     */
    protected static function removesByPositionAlone(array $options, array $otherRules): bool
    {
        if (!TaskOptionRequirements::isSet($options[TrackTaskOption::POSITIONS] ?? null)) {
            return false;
        }

        return !array_any($otherRules, static fn(string $key): bool => TaskOptionRequirements::isSet($options[$key] ?? null));
    }

    public function __construct(
        Config $config,
        LoggerInterface $logger,
        ResultHandler $resultHandler,
        private readonly MediaInfoService $mediaInfo,
        private readonly TrackSnapshotService $snapshots,
        private readonly MediaFileRepository $files,
        private readonly TrackRemovalWriter $writer,
        private readonly FileInstaller $installer,
        private readonly LanguageUtils $languageUtils,
        protected readonly TaskRunOptions $taskRunOptions,
        protected readonly AudioTrackRemovalSelector $audioSelector,
        protected readonly SubtitleTrackRemovalSelector $subtitleSelector,
        private readonly TaskPlanRegistry $taskPlans,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    abstract protected function streamKind(): StreamKind;

    abstract protected function select(TrackFileSnapshot $snapshot): TrackRemovalSelection;

    /** @return Result<ProcessOutcome> */
    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $this->logger->debug('processItem: ' . LogText::path($taskRunFile->getRealPath()), LogCategory::forClass(static::class));
        $read = $this->mediaInfo->getMediaInfoWithInMemoryFallback($taskRunFile)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return Result::dependencyFailure('Could not read the MediaInfo')->withCause($read);
        }
        $kind = $this->streamKind() === StreamKind::Audio ? 'audio' : 'subtitle';
        $record = $read->getValue();
        $tracks = $kind === 'audio' ? $record->audioTracks : $record->textTracks;
        if ($tracks === []) {
            return ItemResult::unchanged(TaskSkip::of(self::NO_TRACKS, kind: $kind));
        }
        $id = $taskRunFile->getMediaFileId();
        // A file the database did not answer about fails rather than reading as one whose title has
        // no original language, which would skip it for the wrong reason.
        $file = $id !== null ? $this->files->findFileById($id)->log($this->resultHandler, __METHOD__) : null;
        if ($file?->isFailure() === true) {
            return Result::databaseFailure('The database did not answer about this file, so its tracks were left as they are.')
                ->withFailureReason(MessageAudience::Reader)->withCause($file)->withCategory(LogCategory::forClass(static::class));
        }
        $original = $file?->getValue()?->originalLanguage;
        $built = $this->snapshots->fromMediaInfo($record, $id ?? 0, $taskRunFile->getRealPath(), $taskRunFile->getExtension(), $original ?? 'und')
            ->log($this->resultHandler, __METHOD__);
        if ($built->isFailure()) {
            return Result::invalidMetadataFailure('Could not read the tracks')->withCause($built);
        }
        $selection = $this->select($built->getValue());
        // A keep list that leans on `original` keeps nothing when the title has no original
        // language, so every tagged track would go. Nothing is removed on a guess.
        if ($selection->keepNeedsMissingOriginal) {
            // Every track stays, so they are listed as kept rather than as selected for removal.
            return ItemResult::skipped(
                TaskSkip::of(self::NO_ORIGINAL_TO_KEEP, option: ucfirst($kind) . ' Languages to Keep')
                    ->withDetail(TrackRemovalReport::keptAll($this->languageUtils, array_values($tracks), [])),
            );
        }
        if ($selection->removed === []) {
            return ItemResult::unchanged($this->skipWithNotice(TaskSkip::of(self::NO_MATCH, kind: $kind), $selection));
        }
        if (!VideoContainers::has(VideoContainers::REWRITE_TRACKS, $taskRunFile->getExtension())) {
            return ItemResult::skipped(TaskSkip::of(self::OTHER_CONTAINER, tracks: ucfirst($kind) . ' tracks'));
        }
        $sources = [];
        foreach ($tracks as $index => $track) {
            $sources[$track->streamKindOrder ?? $index] = $track;
        }
        $removed = [];
        $orders = [];
        $reasons = [];
        $becauses = [];
        $keptByPerson = [];
        foreach ($selection->removed as $match) {
            $source = $sources[$match->track->streamKindOrder] ?? null;
            if ($source === null) {
                return Result::invalidMetadataFailure('Could not identify a track to remove');
            }
            // A track the person kept in Keep Tracks on an earlier output stays, whatever the
            // options say, because the person chose it by name.
            if (ChosenTracks::kept($this->taskPlans, $taskRunFile->getRealPath(), $source)) {
                $keptByPerson[] = $source;
                continue;
            }
            $removed[] = $source;
            $orders[] = $source->streamOrder;
            $reasons[] = $match->reason;
            $becauses[] = $match->because;
        }
        if ($removed === []) {
            return ItemResult::unchanged(TaskSkip::of(self::EVERY_REMOVAL_KEPT, kind: $kind));
        }
        $refusal = count($removed) === count($tracks) ? $this->everyTrackRemoved($reasons) : null;
        if ($refusal !== null) {
            // The file keeps every track, so its result lists them as kept, with the rule that
            // would have removed each, and never as removed.
            $lines = array_map(
                static fn(TrackRemovalMatch $match): FileReportDetail => FileReportDetail::text('Tabularr would remove ' . $match->name . ', because ' . $match->because . '.'),
                $selection->removed,
            );
            $refusal = self::withDetails($refusal, [TrackRemovalReport::keptAll($this->languageUtils, $removed, $reasons), ...$lines]);

            return ItemResult::skipped($selection->notice === null ? $refusal : $refusal->withDetail(FileReportDetail::text($selection->notice)));
        }
        $report = $this->withNotice(TrackRemovalReport::build($this->languageUtils, $removed, $this->runOptions->isDryRun(), $kind, $reasons), $selection);
        $report = ChosenTracks::reportOf($this->languageUtils, $report, $removed, $becauses, $keptByPerson);
        if (!TrackRemovalWriter::hasValidOrders($orders)) {
            return Result::invalidMetadataFailure(
                'Could not remove the ' . $kind . " tracks\nMediaInfo reports no stream order for a " . $kind . ' track to remove, so the file was left unchanged.',
            )->withCategory(LogCategory::forClass(static::class));
        }
        // A new name the Long Name Handling mode refuses skips the file in the batch processor, which
        // finds the refusal in the cause. A shortened name another file holds fails it.
        $planned = $this->installer->planNewVersionPath($taskRunFile)->log($this->resultHandler, __METHOD__);
        if ($planned->isFailure()) {
            return Result::fileSystemFailure('Could not name the edited file')->withCause($planned);
        }
        if ($this->runOptions->isDryRun()) {
            // A MOV whose copy would lose a language is skipped with the reason, as the real run skips it.
            $checked = $this->writer->checkInADryRun($taskRunFile, $kind, $orders)->log($this->resultHandler, __METHOD__);
            if ($checked->isFailure()) {
                return Result::commandFailure('Could not remove the ' . $kind . ' tracks', $checked->getLogLevel())->withCause($checked);
            }

            return Result::successWithObject((new ProcessOutcomeBuilder())->markWouldChange()->report($report)->build());
        }
        $claim = $this->claimFileForMutation($taskRunFile)->log($this->resultHandler, __METHOD__);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }
        $written = $this->writer->remove($taskRunFile, $kind, $orders)->log($this->resultHandler, __METHOD__);
        if ($written->isFailureOrNoOp()) {
            return Result::commandFailure('Could not remove the ' . $kind . ' tracks')->withCause($written);
        }
        return Result::successWithObject((new ProcessOutcomeBuilder())->markChanged()->markNeedsUpdate()->report($report)->build());
    }

    /**
     * The reason the file keeps its tracks when the options would remove every track of
     * the kind, or null when the task removes them all.
     *
     * @param list<string> $reasons the reason each track would go
     */
    protected function everyTrackRemoved(array $reasons): ?TaskSkip
    {
        return null;
    }

    /** @param list<FileReportDetail> $details */
    protected static function withDetails(TaskSkip $skip, array $details): TaskSkip
    {
        foreach ($details as $detail) {
            $skip = $skip->withDetail($detail);
        }

        return $skip;
    }

    private function skipWithNotice(TaskSkip $skip, TrackRemovalSelection $selection): TaskSkip
    {
        $skip = self::withDetails($skip, $selection->details);

        return $selection->notice === null ? $skip : $skip->withDetail(FileReportDetail::text($selection->notice));
    }

    private function withNotice(FileReport $report, TrackRemovalSelection $selection): FileReport
    {
        $report = $report->withDetails([...$report->details, ...$selection->details]);
        return $selection->notice === null ? $report : $report->withDetail(FileReportDetail::text($selection->notice));
    }

    #[\Override]
    public function processItemCleanup(TaskRunFile $taskRunFile): void
    {
        $this->writer->cleanup();
    }
}
