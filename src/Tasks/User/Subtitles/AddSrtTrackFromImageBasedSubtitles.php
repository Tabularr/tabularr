<?php

declare(strict_types=1);

namespace App\Tasks\User\Subtitles;

use App\Config\Cli\FinishedOutput;
use App\Config\Config;
use App\Core\Database\BuiltQuery;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Files\FileTransfer;
use App\Core\Files\TransferOptions;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\ExternalTool;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ResultHandler;
use App\Core\ValueCatalog;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Subtitles\Conversion\AddedSrtTrackName;
use App\MediaProcessing\Subtitles\Embedding\EmbeddedTrackRewriter;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerFormat;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\TrackRewrite;
use App\MediaProcessing\Subtitles\Embedding\SubtitleTrackAddition;
use App\MediaProcessing\Subtitles\Extraction\PictureSubtitleExtractor;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\Ocr\PictureSubtitleOcr;
use App\MediaProcessing\Subtitles\SubtitleHelper;
use App\MediaProcessing\Subtitles\SubtitlesWorkflow;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\SubtitleOutput;
use App\Tasks\Batch\Results\SubtitleOutputName;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\StagedAdjustment;
use App\Tasks\Contracts\StagedAdjustmentKind;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\ToolFiles;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Facts\LiveFileQuery;
use App\Tools\Provisioning\OcrModel;

/**
 * Reads each image-based subtitle track inside a video, a Blu-ray's PGS, a DVD's VobSub, or a
 * television recording's DVB, with Tesseract, as Convert Embedded Image-Based Subtitles to SRT
 * Files does through {@see ImageBasedTrackReader}, and adds what it read as an SRT track right
 * after the track it was read from, which stays as it was, with its flags.
 *
 * Tesseract misreads some cues, so the new video always waits in Staged Files for a person,
 * whatever Finished Output says: the tracks are added to a new copy of the video, the original is
 * untouched until a person accepts the copy, and a rejected copy goes as Staged Files rejects any.
 * The copy takes the video's disk space a second time while it waits.
 *
 * The new track takes the source track's language and flags, a title from
 * {@see AddedSrtTrackName}, and no Default flag, so a player shows what it showed before. A track
 * whose SRT track an earlier run added, found by that title and the language, is left with a line
 * that says so.
 */
#[Task(
    key             : '2cb5ac23',
    label           : 'Add SRT Track from Image-Based Subtitles',
    writesFiles     : true,
    schedulable     : Schedulable::Yes,
    triggerable     : Triggerable::Yes,
    stagesOutput    : true,
    stagedAdjustment: new StagedAdjustment(StagedAdjustmentKind::None, [
        'reason' => 'It reads each image-based track as text with the model of its language and keeps every track of the video, so its options hold every choice a person could change.',
    ]),
    description     : 'The PGS, VobSub, and DVB subtitle tracks inside a video are read as text and added to it as SRT tracks, and the image-based tracks are kept as they are. The video waits in Staged Files for a person to check the new tracks.',
    changeVerb      : 'edited',
    icon            : 'fa-glasses',
    category        : 'subtitles',
    defaults        : [
        'include_extensions' => ContainerFormat::EXTENSIONS,
        'languages'          => ConvertEmbeddedPictureSubtitlesToSrtFiles::DEFAULT_LANGUAGES,
        // Every video waits for a person whatever the run says, as Split Multi-Episode Files declares.
        FinishedOutput::OPTION => 'always-wait',
    ],
    optionsSchema   : [
        [
            'key'         => 'languages',
            'type'        => 'tag-input',
            'suggest'     => ValueCatalog::SubtitleLanguage,
            'label'       => 'Track Languages to Convert',
            'description' => 'Only image-based subtitle tracks in these languages get an SRT track. Leave it blank to read every language Tabularr has a model for.',
            'heading'     => 'Tracks',
        ],
    ],
    mutatesFiles    : true,
    leavesDiscTreesWhole: true,
    notice          : [
        'message' => 'The video waits in Staged Files until you accept it, and it takes the video\'s disk space a second time until then.',
        'type' => 'info',
    ],
    requiredTools   : [ExternalTool::Tesseract],
    toolsFor        : [
        ToolFiles::MKV => [ExternalTool::MkvMerge, ExternalTool::MkvExtract],
        ToolFiles::OTHER_FILE => [ExternalTool::Ffprobe, ExternalTool::Ffmpeg],
        ConvertEmbeddedPictureSubtitlesToSrtFiles::VOBSUB_OUTSIDE_MKV => [ExternalTool::Ffmpeg, ExternalTool::MkvExtract],
        ConvertEmbeddedPictureSubtitlesToSrtFiles::DVB_TRACK => [ExternalTool::Ffmpeg],
    ],
)]
class AddSrtTrackFromImageBasedSubtitles extends AbstractBatchProcessor
{
    use SkipsStaleMediaInfo;

    /** Why every video waits, which the Staged Files page shows on its row. */
    public const string WAITS = 'Tesseract read the text from image-based subtitles and misreads some cues, so the video waits for you to check its new SRT tracks.';

    #[SkipReason(when: 'The video has no image-based subtitle track, a PGS, VobSub, or DVB track.')]
    private const string NO_IMAGE_BASED = 'The video has no image-based subtitle track';

    #[SkipReason(when: 'No image-based subtitle track of the video can be read: its language has no installed model, it is tagged undetermined, *Track Languages to Convert* leaves it out, Tesseract read no text in it, or the video already holds the SRT track an earlier run added beside it. A line for each track says which.', blocked: true)]
    private const string NONE_READABLE = 'No image-based subtitle track of the video can be read';

    public function __construct(
        Config $config,
        LoggerInterface $logger,
        ResultHandler $resultHandler,
        private readonly ImageBasedTrackReader $reader,
        private readonly SubtitleHelper $subtitleHelper,
        private readonly PictureSubtitleExtractor $extractor,
        private readonly PictureSubtitleOcr $ocr,
        private readonly EmbeddedTrackRewriter $trackRewriter,
        private readonly SubtitlesWorkflow $subtitlesWorkflow,
        private readonly FileTransfer $transfer,
        private readonly LiveFileQuery $liveFileQuery,
        private readonly TaskRunOptions $taskRunOptions,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    /** A run reads only the videos whose MediaInfo lists a PGS, VobSub, or DVB track. */
    #[\Override]
    public function getDefaultSearchMode(): string
    {
        return SearchMode::QUERY;
    }

    #[\Override]
    public function getSearchQuery(): ?BuiltQuery
    {
        return $this->liveFileQuery->select(
            $this->liveFileQuery->hasTrack('mediainfo_text_tracks', 'mt', SqlFragment::raw("mt.format IN ('PGS', 'VobSub', 'DVB Subtitle')")),
            new SqlPlaceholderAllocator(),
        );
    }

    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $tracksResult = $this->reader->tracks($taskRunFile);
        $stale = $this->staleMediaInfoSkip($tracksResult, $taskRunFile->getRealPath(), LogCategory::forClass(self::class));
        if ($stale !== null) {
            return $stale;
        }
        if ($tracksResult->isFailure()) {
            return Result::parsingFailure('Could not read the subtitle tracks')->withCause($tracksResult);
        }
        $tracks = $tracksResult->getValue();
        $images = ImageBasedTrackReader::imageBased($tracks);
        if ($images->isEmpty()) {
            return ItemResult::unchanged(TaskSkip::of(self::NO_IMAGE_BASED));
        }

        $chosen = $this->taskRunOptions->getList('languages', ConvertEmbeddedPictureSubtitlesToSrtFiles::DEFAULT_LANGUAGES);
        /** @var list<array{track: SubtitleTrack, model: OcrModel, name: string}> $planned */
        $planned = [];
        $notes = [];
        foreach ($images as $track) {
            $model = $this->reader->modelFor($taskRunFile, $track, $chosen);
            if (is_string($model)) {
                $notes[] = $model;
                continue;
            }
            $format = self::formatOf($track);
            $name = AddedSrtTrackName::of($track->getTitle(), $format);
            if (AddedSrtTrackName::alreadyIn($track, $format, $tracks)) {
                $notes[] = ImageBasedTrackReader::trackName($track) . ' already has the SRT track ' . $name . ', which an earlier run added.';
                continue;
            }
            $planned[] = ['track' => $track, 'model' => $model, 'name' => $name];
        }
        if ($planned === []) {
            return ItemResult::skipped(self::noneReadable($notes), 'No image-based subtitle track was read.');
        }
        if ($this->runOptions->isDryRun()) {
            return Result::successWithObject((new ProcessOutcomeBuilder())->markWouldChange()->report(self::report($planned, [], $notes, true))->build());
        }

        $chosenTracks = new SubtitleTrackCollection(array_map(static fn(array $entry): SubtitleTrack => $entry['track'], $planned));
        $taskRunFile->setItemDataValue('tracks', $chosenTracks);
        $claim = $this->claimFileForMutation($taskRunFile);
        if ($claim->isFailureOrNoOp()) {
            return $claim;
        }
        $extracted = $this->extractor->extract($taskRunFile, $chosenTracks);
        if ($extracted->isFailure()) {
            return Result::dependencyFailure('Could not extract the image-based subtitles')->withCause($extracted);
        }

        $isMkv = strtolower($taskRunFile->getExtension()) === 'mkv';
        $additions = [];
        $read = [];
        foreach ($planned as $entry) {
            $track = $entry['track'];
            $this->logger->verbose('Reading ' . ImageBasedTrackReader::trackName($track) . ' with the ' . $entry['model']->language . ' model...', LogCategory::forClass(self::class));
            $text = $this->ocr->read($track->getSubtitleFile()->getRealPath(), $entry['model'], video: $taskRunFile->getRealPath())->log($this->resultHandler, __METHOD__);
            if ($text->isFailure()) {
                return Result::commandFailure("Could not read an image-based subtitle\n" . ImageBasedTrackReader::trackName($track))->withCause($text);
            }
            $cues = $text->getValue();
            if ($cues['cues'] === []) {
                $notes[] = ImageBasedTrackReader::trackName($track) . ' holds no text Tesseract could read, so no SRT track was added for it.';
                continue;
            }
            $srtPath = $track->getSubtitleFile()->getRealPath() . '.srt';
            $written = $this->transfer->writeFile($srtPath, PictureSubtitleOcr::srt($cues['cues']), TransferOptions::labeled('write-ocr-subtitle-track'))->log($this->resultHandler, __METHOD__);
            if ($written->isFailure()) {
                return Result::fileSystemFailure("Could not write the SRT text read from an image-based subtitle\n" . ImageBasedTrackReader::trackName($track))->withCause($written);
            }
            $this->subtitleHelper->addTempFile($srtPath);
            $additions[] = new SubtitleTrackAddition(
                $isMkv ? TrackRewrite::atStreamIndex($track->getId(), $track->getUid()) : TrackRewrite::atSubtitleOrdinal($track->getId()),
                $srtPath,
                $entry['name'],
            );
            $read[] = ['track' => $track, 'name' => $entry['name'], 'cues' => count($cues['cues']), 'unread' => $cues['unread']];
        }
        if ($additions === []) {
            return ItemResult::skipped(self::noneReadable($notes), 'No image-based subtitle track was read.');
        }

        // Every output waits for a person, whatever Finished Output says, so the installer holds it.
        $taskRunFile->setHoldsOutput(true);
        $added = $this->trackRewriter->addBeside($taskRunFile, $additions)->log($this->resultHandler, __METHOD__);
        if ($added->isFailure()) {
            return Result::commandFailure('Could not add the SRT tracks')->withCause($added);
        }
        $held = $this->subtitlesWorkflow->finalize($taskRunFile, $chosenTracks, $added->getValue()->path)->log($this->resultHandler, __METHOD__);
        if ($held->isFailure()) {
            return Result::fileSystemFailure('Could not hold the new video in Staged Files')->withCause($held);
        }
        // A track read from pictures has no text before it, so it names no track to compare with.
        $outputs = [];
        foreach ($added->getValue()->placements as $index => $placement) {
            $outputs[] = new SubtitleOutput($placement['ordinal'], SubtitleOutputName::of($placement['ordinal'], $additions[$index]->name));
        }

        return Result::successWithObject(
            (new ProcessOutcomeBuilder())->markChanged()->report(self::report($planned, $read, $notes, false)->withSubtitleOutputs($outputs))->build()->needingALook(self::WAITS),
        );
    }

    #[\Override]
    public function processItemCleanup(TaskRunFile $taskRunFile): void
    {
        /** @var SubtitleTrackCollection|null $tracks */
        $tracks = $taskRunFile->getItemDataValue('tracks');
        $this->subtitleHelper->deleteTempFiles($taskRunFile, $tracks);
        if ($tracks !== null) {
            $this->extractor->release($tracks);
        }
    }

    /** The track's format as a person names it, which the new track's title names. */
    private static function formatOf(SubtitleTrack $track): string
    {
        return PictureSubtitleExtractor::isDvb($track) ? SubtitleFormat::Dvb->label() : SubtitleFormat::fromExtension($track->getExtension())->label();
    }

    /** @param list<string> $notes */
    private static function noneReadable(array $notes): TaskSkip
    {
        $skip = TaskSkip::of(self::NONE_READABLE);
        foreach ($notes as $note) {
            $skip = $skip->withDetail(FileReportDetail::text($note));
        }

        return $skip;
    }

    /**
     * What the run added or would add: a line for each new SRT track with its cues, and a line for
     * each track it left as it is.
     *
     * @param list<array{track: SubtitleTrack, model: OcrModel, name: string}> $planned
     * @param list<array{track: SubtitleTrack, name: string, cues: int, unread: int}> $read
     * @param list<string> $notes
     */
    private static function report(array $planned, array $read, array $notes, bool $dryRun): FileReport
    {
        $noun = static fn(int $count): string => CountFormatter::withNoun($count, 'SRT track', 'SRT tracks') . ' read from ' . ($count === 1 ? 'an image-based subtitle' : 'image-based subtitles');
        if ($dryRun) {
            $report = FileReport::summary('Would add ' . $noun(count($planned)));
            foreach ($planned as $entry) {
                $report = $report->withDetail(FileReportDetail::text(ImageBasedTrackReader::trackName($entry['track']) . ' would become the SRT track ' . $entry['name'] . ', read with the ' . $entry['model']->language . ' model.'));
            }
        } else {
            $report = FileReport::summary('Added ' . $noun(count($read)));
            foreach ($read as $entry) {
                $report = $report->withDetail(FileReportDetail::text(ImageBasedTrackReader::trackName($entry['track']) . ' became the SRT track ' . $entry['name'] . ', which holds ' . CountFormatter::withNoun($entry['cues'], 'cue', 'cues') . '.'
                    . ($entry['unread'] > 0 ? ' Tesseract read no text in ' . CountFormatter::withNoun($entry['unread'], 'cue, which is', 'cues, which are') . ' left out.' : '')));
            }
        }
        foreach ($notes as $note) {
            $report = $report->withDetail(FileReportDetail::text($note));
        }

        return $report;
    }
}
