<?php

declare(strict_types=1);

namespace App\Tasks\Extraction;

use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\TitleTags\TitleTagPolicyService;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaProcessing\Extraction\ExtractedTrackPathPlanner;
use App\MediaProcessing\Extraction\ExtractionPublisher;
use App\MediaProcessing\Extraction\ExtractionTrack;
use App\MediaProcessing\Extraction\VerifiedTrackExtractor;
use App\MediaProcessing\Metadata\MkvMergeIdentifyProblem;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\OutputFile;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackLabel;
use App\Tasks\TrackEdit\TrackSnapshot;
use App\Tasks\TrackEdit\TrackSnapshotService;

/** Coordinates stored track selection, staged verification and publication for both extraction tasks. */
class TrackExtractionProcessor
{
    public const string TAKEN_IN_RUN = 'Name taken by another file in this run';

    public function __construct(
        private readonly MediaInfoRepository $records,
        private readonly TrackSnapshotService $snapshots,
        private readonly TrackExtractionSelection $selection,
        private readonly ExtractionPlacementService $placement,
        private readonly ExtractedTrackPathPlanner $planner,
        private readonly MkvMergeProvider $metadata,
        private readonly VerifiedTrackExtractor $extractor,
        private readonly ExtractionPublisher $publisher,
        private readonly ResultHandler $resultHandler,
        private readonly TitleTagPolicyService $titleTagPolicies,
    ) {}

    /**
     * @param \Closure(ExtractionSkip): TaskSkip $skip words a reason for leaving the file,
     *        as the task declares it
     * @return Result<ProcessOutcome>
     */
    public function process(TaskRunFile $item, ExtractionRequest $request, ExtractionRunLedger $ledger, bool $dryRun, \Closure $skip): Result
    {
        $source = $item->getRealPath();
        $identity = $this->records->findLiveMediaFileByPath($source);
        if ($identity === null) {
            return ItemResult::skipped($skip(ExtractionSkip::NoMediaInfo), 'No MediaInfo. Run a scan first', LogLevel::Verbose);
        }
        $loaded = $this->records->findRecordByMediaFileId($identity['id'])->log($this->resultHandler, __METHOD__);
        if ($loaded->isFailure()) {
            return Result::dependencyFailure('Could not read the MediaInfo')->withCause($loaded);
        }
        $record = $loaded->getValue();
        if ($record === null) {
            return ItemResult::skipped($skip(ExtractionSkip::NoMediaInfo), 'No MediaInfo. Run a scan first', LogLevel::Verbose);
        }
        $built = $this->snapshots->fromMediaInfo($record, $identity['id'], $source, $item->getExtension())->log($this->resultHandler, __METHOD__);
        if ($built->isFailure()) {
            $message = $built->getMessage();
            return ItemResult::skipped($skip(ExtractionSkip::NoStreams), $message !== '' ? $message : null, LogLevel::Verbose);
        }
        $snapshot = $built->getValue();
        $selected = $this->selection->select($snapshot, $request->video, $request->languages, $request->codecs, $request->commentary, $request->tracks);
        $selectionDetails = [];
        if (!$request->video) {
            $audio = array_values(array_filter($snapshot->tracks, static fn(TrackSnapshot $track): bool => $track->streamKind === StreamKind::Audio));
            foreach ($audio as $track) {
                $decision = $this->selection->decision($track, count($audio), $request->languages, $request->codecs, $request->commentary, $request->tracks);
                $selectionDetails[] = FileReportDetail::text($this->selection->note($track, $decision));
            }
        }
        if ($selected === []) {
            $nothing = match (true) {
                $request->video          => 'The file has no video track',
                $selectionDetails === [] => 'The file has no audio track',
                default                  => 'No audio tracks match the extraction filters',
            };

            return Result::successWithObject(ProcessOutcome::evaluated()->withReport(new FileReport($nothing, $selectionDetails)));
        }
        $stat = self::sourceStat($source);
        $probe = $this->metadata->readFresh($source)->log($this->resultHandler, __METHOD__);
        if ($probe->isFailure()) {
            return Result::dependencyFailure('Could not read the source tracks')->withCause($probe);
        }
        // mkvmerge exits with 0 for a locked file, which it reads as no container at all.
        $problem = MkvMergeIdentifyProblem::of($probe->getValue());
        if ($problem !== null) {
            return Result::dependencyFailure("Could not read the source tracks\n" . $problem);
        }
        $confirmed = $this->selection->confirm($snapshot, $selected, $record, $probe->getValue())->log($this->resultHandler, __METHOD__);
        if ($confirmed->isFailure()) {
            $message = $confirmed->getMessage();
            return ItemResult::skipped($skip(ExtractionSkip::TracksDiffer), $message !== '' ? $message : null, LogLevel::Verbose);
        }
        $tracks = $confirmed->getValue();
        $folder = $request->placement->folderFor($source);
        $writable = $this->placement->checkWritable($folder, byWrite: !$dryRun)->log($this->resultHandler, __METHOD__);
        if ($writable->isFailure()) {
            return Result::fileSystemFailure('Could not write to the extraction folder')->withCause($writable);
        }
        $planned = $this->planner->plan($source, $folder, $tracks, $request->video, $request->placement->hidden)->log($this->resultHandler, __METHOD__);
        if ($planned->isFailure()) {
            return Result::invalidArgumentFailure('Could not plan the extraction paths', LogLevel::Error)->withCause($planned);
        }
        $paths = $planned->getValue();
        $pending = [];
        $tags = [];
        $keptTags = [];
        $replacedTags = [];
        $taken = 0;
        foreach ($paths as $index => $path) {
            $outputTracks = $request->video ? $tracks : [$tracks[$index]];
            $label = implode(', ', array_map(static fn(ExtractionTrack $track): string => $track->label, $outputTracks));
            if (PathNormalizer::equalsOnDisk($source, $path)) {
                return Result::invalidArgumentFailure("The extraction path is the source file\n" . LogText::path($path), LogLevel::Error);
            }
            if (!$ledger->claim($path, $source)) {
                $taken++;
                $keptTags[] = ['text' => $label . ', ' . lcfirst(self::TAKEN_IN_RUN), 'title' => basename($path)];
                continue;
            }
            if (!$request->overwrite && (file_exists(WindowsLongPath::forPhp($path)) || is_link(WindowsLongPath::forPhp($path)))) {
                $keptTags[] = ['text' => $label . ', already extracted', 'title' => basename($path)];
                continue;
            }
            if (file_exists(WindowsLongPath::forPhp($path))) {
                $protection = $this->titleTagPolicies->protectionFromReplacement($path)->log($this->resultHandler, __METHOD__);
                if ($protection->isFailure()) {
                    return Result::databaseFailure('Could not read the safety policies')->withCause($protection);
                }
                $named = $protection->getValue();
                if ($named !== null) {
                    return Result::successWithObject(ProcessOutcome::skippedProtected($named->policyName));
                }
                $refusal = $this->publisher->replacementRefusal($path);
                if ($refusal !== '') {
                    return Result::fileSystemFailure("Could not move the replaced file to the trash\n" . $refusal);
                }
                $replacedTags[] = [
                    'text'  => basename($path),
                    'title' => 'The file that held this name ' . ($dryRun ? 'goes' : 'went') . ' to the trash',
                ];
            }
            $pending[] = ['path' => $path, 'tracks' => $outputTracks];
            $tags[] = ['text' => $label, 'title' => $path];
        }
        $count = count($pending);
        $summary = match (true) {
            $count === 0 && $taken > 0 => self::TAKEN_IN_RUN,
            $count === 0 => 'Already extracted',
            $request->video => 'Extracted video',
            default => 'Extracted ' . CountFormatter::withNoun($count, 'audio track', 'audio tracks'),
        };
        if ($dryRun && $count > 0) {
            $summary = $request->video ? 'Would extract video' : 'Would extract ' . CountFormatter::withNoun($count, 'audio track', 'audio tracks');
        }
        $report = FileReport::summary($summary);
        if ($tags !== []) {
            $report = $report->withDetail(FileReportDetail::tags($dryRun ? 'Would extract' : 'Outputs', $tags, FileReportTagTone::Added)->withFormats(TrackLabel::formats($selected)));
        }
        if ($replacedTags !== []) {
            $report = $report->withDetail(FileReportDetail::tags($dryRun ? 'Would replace' : 'Replaced', $replacedTags, FileReportTagTone::Removed));
        }
        if ($keptTags !== []) {
            $report = $report->withDetail(FileReportDetail::tags('Kept', $keptTags, FileReportTagTone::Kept)->withFormats(TrackLabel::formats($selected)));
        }
        $report = new FileReport($report->summary, [...$report->details, ...$selectionDetails]);
        if ($count === 0) {
            $reason = $skip($taken > 0 ? ExtractionSkip::TakenInRun : ExtractionSkip::AlreadyExtracted);
            foreach ($report->details as $detail) {
                $reason = $reason->withDetail($detail);
            }
            return ItemResult::skipped($reason, null);
        }
        if ($dryRun) {
            return Result::successWithObject((new ProcessOutcomeBuilder())->markWouldChange()->report($report)->build(), $summary, LogLevel::Verbose);
        }
        $staged = [];
        try {
            foreach ($pending as $output) {
                $written = $this->extractor->extract($source, $output['path'], $output['tracks'], $request->video, $request->chapters)->log($this->resultHandler, __METHOD__);
                if ($written->isFailure()) {
                    return Result::commandFailure('Could not extract the tracks')->withCause($written);
                }
                $staged[] = ['temp' => $written->getValue(), 'path' => $output['path']];
                $item->setItemDataValue('extraction_temps', array_column($staged, 'temp'));
            }
            $after = $this->metadata->readFresh($source)->log($this->resultHandler, __METHOD__);
            if ($after->isFailure()) {
                return Result::dependencyFailure('Could not reread the source tracks')->withCause($after);
            }
            if ($stat === null || $stat !== self::sourceStat($source) || ($after->getValue()['tracks'] ?? null) !== ($probe->getValue()['tracks'] ?? null)) {
                return Result::invalidMetadataFailure('The source changed during extraction. Rescan the file, then run the task again');
            }
            $published = $this->publisher->publish($item, $staged, $request->overwrite)->log($this->resultHandler, __METHOD__);
            if ($published->isFailure()) {
                return Result::fileSystemFailure('Could not publish the extracted tracks')->withCause($published);
            }
            $builder = (new ProcessOutcomeBuilder())->markChanged()->report($report);
            foreach ($published->getValue() as $path) {
                $builder->withOutput(new OutputFile($path, $request->placement->kind));
            }
            return Result::successWithObject($builder->build(), $summary);
        } finally {
            $this->cleanup($item);
        }
    }

    /** Releases staged outputs still owned by the item after any failure. */
    public function cleanup(TaskRunFile $item): void
    {
        $temps = $item->getItemDataValue('extraction_temps');
        if (!is_array($temps)) {
            return;
        }
        foreach ($temps as $path) {
            if (is_string($path)) {
                $this->extractor->release($path);
            }
        }
        $item->setItemDataValue('extraction_temps', []);
    }

    /** @return array{dev: int, ino: int, size: int, mtime: int, ctime: int}|null */
    private static function sourceStat(string $path): ?array
    {
        $phpPath = WindowsLongPath::forPhp($path);
        clearstatcache(true, $phpPath);
        $stat = @stat($phpPath);
        return $stat === false ? null : ['dev' => $stat['dev'], 'ino' => $stat['ino'], 'size' => $stat['size'], 'mtime' => $stat['mtime'], 'ctime' => $stat['ctime']];
    }
}
