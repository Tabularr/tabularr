<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles;

use App\Config\Cli\RunOptions;
use App\Core\Files\FileStamp;
use App\Core\Files\FileTransfer;
use App\Core\Files\OutputRoom;
use App\Core\Files\TransferOptions;
use App\Core\Logging\ConsoleLabel;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\ResultStatus;
use App\Core\Models\ResultSubtype;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashFailure;
use App\Library\Cleanup\TrashFolder;
use App\Library\Cleanup\TrashPathProvider;
use App\Library\Files\TrashCopyRole;
use App\Library\Files\TrashCopyTrack;
use App\Library\Files\TrashRecordHint;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\MediaProcessing\Pipeline\Services\HardLinkGuard;
use App\MediaProcessing\Subtitles\Analysis\AssStyling;
use App\MediaProcessing\Subtitles\Analysis\AssSubtitleAnalyzer;
use App\MediaProcessing\Subtitles\Cleaning\CleanFailure;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaner;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaningOptions;
use App\MediaProcessing\Subtitles\Cleaning\ThresholdRemovalWords;
use App\MediaProcessing\Subtitles\Conversion\AddedSrtTrackName;
use App\MediaProcessing\Subtitles\Conversion\SubtitleConversionOutcome;
use App\MediaProcessing\Subtitles\Conversion\SubtitleConverter;
use App\MediaProcessing\Subtitles\Conversion\SubtitleTrackSummary;
use App\MediaProcessing\Subtitles\Conversion\TrackLeftReason;
use App\MediaProcessing\Subtitles\Embedding\EmbeddedTrackRewriter;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\TrackRewrite;
use App\MediaProcessing\Subtitles\Embedding\SubtitleTrackAddition;
use App\MediaProcessing\Subtitles\Extraction\SubtitleExtractorUsingFfmpeg;
use App\MediaProcessing\Subtitles\Extraction\SubtitleExtractorUsingMkvMerge;
use App\MediaProcessing\Subtitles\Fixing\EmbeddedFixOutcome;
use App\MediaProcessing\Subtitles\Inventory\EmbeddedTrackFacts;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\Trimming\SubtitleTrimmer;
use App\MediaProcessing\Subtitles\Trimming\SubtitleTrimOutcome;

class SubtitlesWorkflow
{
    /** Why the fix pipeline leaves a track that holds no cue, as an empty track of a video does. */
    public const string TRACK_IS_EMPTY = 'The track is empty, so there is nothing to change.';

    /** The reason of a fixed track that came out the same as the track in the video, which needed nothing. */
    public const string SAME_AS_VIDEO = 'The fixed track is the same as in the video';

    public function __construct(
        private readonly RunOptions                     $runOptions,
        private readonly LoggerInterface                $logger,
        private readonly ResultHandler                  $resultHandler,
        private readonly SubtitleHelper                 $subtitleHelper,
        private readonly SubtitleExtractorUsingMkvMerge $subtitleExtractorMkvMerge,
        private readonly SubtitleExtractorUsingFfmpeg   $subtitleExtractorFfmpeg,
        private readonly EmbeddedTrackRewriter $trackRewriter,
        private readonly AssSubtitleAnalyzer            $assSubtitleAnalyzer,
        private readonly SubtitleConverter              $subtitleConverter,
        private readonly SubtitleCleaner                $subtitleCleaner,
        private readonly SubtitleTrimmer                $subtitleTrimmer,
        private readonly FileInstaller                  $fileInstaller,
        private readonly TrashPathProvider     $trashPathProvider,
        private readonly FileTransfer          $fileTransfer,
        private readonly LanguageMatcher       $languageMatcher,
        private readonly HardLinkGuard         $hardLinkGuard,
    ) {}

    /**
     * @param TaskRunFile $taskRunFile
     * @param SubtitleTrackCollection $tracks
     * @param string $convertFrom
     * @param string $convertTo
     * @param string[]|null $extToClean
     * @param string[] $langToClean
     * @param SubtitleCleaningOptions|null $options How aggressively the tracks are cleaned,
     *                                              taking the defaults when omitted.
     * @param bool $clean False converts without cleaning any track.
     * @param bool $convertStyledAss True converts an ASS track even when its styling,
     *                               positioning or animation has no SRT equivalent.
     * @param PlannedTracks|null $planned The tracks a plan names, which replace `$langToClean`.
     * @return Result<SubtitleConversionOutcome> The tracks it converted and cleaned and the
     *                                           ones it left, with why. A dry run succeeds
     *                                           with the tracks a real run would change and
     *                                           embeds nothing. A video it leaves as it was
     *                                           succeeds with an unchanged outcome rather
     *                                           than a no-op, so the caller can say why.
     */
    public function extractConvertCleanEmbed(
        TaskRunFile               $taskRunFile,
        SubtitleTrackCollection $tracks,
        string                  $convertFrom,
        string                  $convertTo,
        ?array                  $extToClean = null,
        array                   $langToClean = ['en', 'enm'],
        ?SubtitleCleaningOptions $options = null,
        bool                    $clean = true,
        bool                    $convertStyledAss = false,
        ?PlannedTracks          $planned = null,
        bool                    $finalize = true,
    ): Result {
        return $this->takingBackCopiesOfNoChange($taskRunFile, fn(): Result => $this->convertCleanEmbed($taskRunFile, $tracks, $convertFrom, $convertTo, $extToClean, $langToClean, $options, $clean, $convertStyledAss, $planned, $finalize));
    }

    /**
     * {@see extractConvertCleanEmbed()}, whose copies in the trash that method takes back when the video stays as it was.
     *
     * @param string[]|null $extToClean
     * @param string[] $langToClean
     * @return Result<SubtitleConversionOutcome>
     */
    private function convertCleanEmbed(
        TaskRunFile               $taskRunFile,
        SubtitleTrackCollection $tracks,
        string                  $convertFrom,
        string                  $convertTo,
        ?array                  $extToClean,
        array                   $langToClean,
        ?SubtitleCleaningOptions $options,
        bool                    $clean,
        bool                    $convertStyledAss,
        ?PlannedTracks          $planned,
        bool                    $finalize,
    ): Result {
        $extToClean ??= SubtitleFormat::cleanableExtensions();

        $originalCount = $tracks->count();

        // Clean srt too when that track exists. This runs only when the file already holds
        // an ass or vtt subtitle.
        $extractResult = $this->extractCandidates(
            $taskRunFile,
            $tracks,
            fn(SubtitleTrack $track): bool => ($track->getExtension() === $convertFrom
                    || ($clean && in_array($track->getExtension(), $extToClean, true)))
                && $this->isSelected($track, $langToClean, $planned),
        )->log($this->resultHandler, __METHOD__);
        if ($extractResult->isFailureOrNoOp()) {
            // getStatus() not isFailure(): the isFailureOrNoOp() narrowing to never trips
            // PHPStan's ImpossibleCheckType analysis of isFailure().
            if ($extractResult->getStatus() === ResultStatus::Failure) {
                return $extractResult;
            }
            return Result::successWithObject(SubtitleConversionOutcome::unchanged([]), $extractResult->getMessage(), LogLevel::Verbose);
        }
        $candidates = $extractResult->getValue();

        /** @var list<SubtitleTrackSummary> $convertedTracks */
        $convertedTracks = [];
        /** @var list<SubtitleTrackSummary> $cleanedTracks */
        $cleanedTracks = [];
        /** @var list<array{track: SubtitleTrackSummary, reason: TrackLeftReason}> $leftTracks */
        $leftTracks = [];
        /** @var list<SubtitleTrack> $changedTracks */
        $changedTracks = [];

        // A dry run converts the extracted temp copy, which is how it knows what a real run
        // would convert, and copies nothing into the trash because it changes no file.
        $dryRun = $this->runOptions->isDryRun();

        foreach ($candidates as $track) {
            $summary = SubtitleTrackSummary::of($track);
            $empty = $this->trackIsEmpty($track, SubtitleBytes::isEmpty($track->getSubtitleFile()->getRealPath())->log($this->resultHandler, __METHOD__));
            if ($empty->isFailure()) {
                return $empty;
            }
            if ($empty->getValue()) {
                $leftTracks[] = ['track' => $summary, 'reason' => TrackLeftReason::Empty];
                continue;
            }

            $originalTrashFile = '';
            $wasConverted = false;
            $verdict = $this->stylingVerdict($track, $convertStyledAss);
            if ($verdict->isFailure()) {
                return $verdict;
            }
            if ($verdict->getValue() === TrackLeftReason::Empty) {
                $leftTracks[] = ['track' => $summary, 'reason' => TrackLeftReason::Empty];
                continue;
            }
            $canConvert = $verdict->getValue() !== TrackLeftReason::Styled;

            if ($canConvert && $track->getExtension() === $convertFrom) {
                if (!$dryRun) {
                    $originalTrashResult = $this->trashPathProvider
                        ->getTrashVariantFile($taskRunFile->getRealPath(), $track->getSubtitleFile()->getRealPath(), 'ORIGINAL', TrashFolder::ofTheRun(), self::trackCopyHint($taskRunFile, TrashCopyRole::ORIGINAL_SUBTITLE), OutputRoom::trashCopyOfTrack('subtitle', $taskRunFile->getRealPath()));
                    if ($originalTrashResult->isFailure()) {
                        return $originalTrashResult->getFailureReason() === TrashFailure::NoRoom
                            ? Result::fileSystemFailure('Could not keep the copy of the extracted subtitle in the trash')->withCause($originalTrashResult->log($this->resultHandler, __METHOD__))
                            : $originalTrashResult;
                    }
                    $originalTrashFile = $originalTrashResult->getValue();
                    $backup = $this->fileTransfer
                        ->copy($track->getSubtitleFile()->getRealPath(), $originalTrashFile, TransferOptions::labeled('trash-extracted-subtitle'))
                        ->log($this->resultHandler, __METHOD__);
                    if ($backup->isFailure()) {
                        return Result::fileSystemFailure(
                            'Filesystem error copying backup file to ' . LogText::path($originalTrashFile) . ': ' . $backup->getMessage(),
                        );
                    }
                    $this->pushTrashFile($taskRunFile, 'extracted_subtitle', $originalTrashFile, $track->getId(), $track);
                }

                $convertResult = $this->subtitleConverter->convertSubtitle($track->getSubtitleFile(), $convertFrom, $convertTo)->log($this->resultHandler, __METHOD__);
                if ($convertResult->isFailure() && $convertResult->getSubtype() === ResultSubtype::FileSystemFailure) {
                    return $convertResult;
                }
                if ($convertResult->isFailure()) {
                    $leftTracks[] = ['track' => $summary, 'reason' => TrackLeftReason::ConversionFailed];
                    continue;
                }

                $track->getSubtitleFile()->markModified(SubtitleChangeReason::FormatConverted);
                $wasConverted = true;

                $this->subtitleHelper->addTempFile($track->getSubtitleFile()->getRealPath());
                $newFile = preg_replace('/\.' . $convertFrom . '$/', '.' . $convertTo, $track->getSubtitleFile()->getRealPath()) ?? $track->getSubtitleFile()->getRealPath();
                $track->getSubtitleFile()->updateFilePath($newFile);

                $this->logger->echo('');
                $this->logger->info(strtoupper($convertFrom) . ' subtitles converted successfully.');
                if (!$dryRun) {
                    // The converted copy is a courtesy, so a trash disk without its room leaves it out.
                    $convertedTrashResult = $this->trashPathProvider
                        ->getTrashVariantFile($taskRunFile->getRealPath(), $track->getSubtitleFile()->getRealPath(), 'CONVERTED', TrashFolder::ofTheRun(), self::trackCopyHint($taskRunFile, TrashCopyRole::CONVERTED_SUBTITLE), OutputRoom::trashCopyOfTrack('subtitle', $taskRunFile->getRealPath()));
                    if ($convertedTrashResult->isFailure() && $convertedTrashResult->getFailureReason() !== TrashFailure::NoRoom) {
                        return $convertedTrashResult;
                    }
                    $convertedTrashFile = $convertedTrashResult->isFailure() ? '' : $convertedTrashResult->getValue();
                    $kept = $convertedTrashResult->isFailure() ? $convertedTrashResult->log($this->resultHandler, __METHOD__) : $this->fileTransfer
                        ->copy($track->getSubtitleFile()->getRealPath(), $convertedTrashFile, TransferOptions::labeled('trash-converted-subtitle'))
                        ->log($this->resultHandler, __METHOD__);
                    $this->logger->verbose('"' . LogText::path($originalTrashFile) . '"', ConsoleLabel::ORIGINAL_COPY);
                    if ($kept->isSuccess()) {
                        $this->pushTrashFile($taskRunFile, 'converted_subtitle', $convertedTrashFile, $track->getId(), $track);
                        $this->logger->verbose('"' . LogText::path($convertedTrashFile) . '"', ConsoleLabel::CONVERTED_COPY);
                    }
                }
                $this->logger->echo('');
            } elseif ($track->getExtension() === $convertFrom) {
                $this->logger->verbose(strtoupper($convertFrom) . ' subtitle not eligible for conversion.');
            }

            // Only a track in the source format can have been refused for its styling.
            $leftReason = !$canConvert ? TrackLeftReason::Styled : TrackLeftReason::AlreadyClean;
            if (!$clean) {
                if ($wasConverted) {
                    $convertedTracks[] = $summary;
                    $changedTracks[] = $track;
                } else {
                    $leftTracks[] = ['track' => $summary, 'reason' => $leftReason];
                }
                continue;
            }

            $cleanResult = $this->cleanSubtitle($taskRunFile, $track->getSubtitleFile(), $track->getId(), $options, $planned?->lineOverrides($track) ?? [], $track, $planned?->holds($track)->edits ?? [])
                ->log($this->resultHandler, __METHOD__);
            if ($cleanResult->isFailure()) {
                return $cleanResult;
            }
            // A dry run never reports success, so the ledger is what says this track
            // would change. Normalization does not count: see SubtitleFile.
            if ($wasConverted) {
                $convertedTracks[] = $summary;
                $changedTracks[] = $track;
            } elseif ($cleanResult->isSuccess() || $track->getSubtitleFile()->hasSubstantiveChange()) {
                $cleanedTracks[] = $summary;
                $changedTracks[] = $track;
            } else {
                $leftTracks[] = ['track' => $summary, 'reason' => $leftReason];
            }
        }

        $modifiedTracks = count($changedTracks);
        if ($modifiedTracks === 0) {
            return Result::successWithObject(
                SubtitleConversionOutcome::unchanged($leftTracks),
                'Skipping. Nothing was modified or converted.',
                LogLevel::Verbose,
            );
        }

        // Before the rewrite, never after it: the rewrite is a full re-mux of the video,
        // and the per-track analysis above is what the dry run exists to show. It succeeds
        // rather than returning a dry-run no-op, which carries no value, so the caller can
        // report the tracks a real run would change.
        if ($dryRun) {
            $refused = $this->dryRunRefusal($taskRunFile);
            if ($refused !== null) {
                return $refused;
            }
            return Result::successWithObject(
                SubtitleConversionOutcome::dryRun($convertedTracks, $cleanedTracks, $leftTracks),
                'Dry run: subtitles would be converted, cleaned, and re-embedded ('
                . $modifiedTracks . ' of ' . $originalCount . ' tracks).',
            );
        }

        $embedResult = $this->rewriteTracks($taskRunFile, $changedTracks)->log($this->resultHandler, __METHOD__);
        if ($embedResult->isFailureOrNoOp()) {
            if ($embedResult->getStatus() === ResultStatus::Failure) {
                return $embedResult;
            }
            // The rewrite found every new track equal to the one in the video.
            foreach ([...$convertedTracks, ...$cleanedTracks] as $same) {
                $leftTracks[] = ['track' => $same, 'reason' => TrackLeftReason::SameAsVideo];
            }
            return Result::successWithObject(SubtitleConversionOutcome::unchanged($leftTracks), $embedResult->getMessage(), LogLevel::Verbose);
        }
        // The path is carried, not recomputed. The output temp name ends in a random
        // suffix, so the rewriter that wrote it is the only thing that knows where it is.
        $embeddedTempFile = $embedResult->getValue();

        if ($finalize) {
            $finalizeResult = $this->finalize($taskRunFile, $tracks, $embeddedTempFile)->log($this->resultHandler, __METHOD__);
            if ($finalizeResult->isFailure()) {
                return $finalizeResult;
            }
        }

        // The path is carried out even when this workflow finalized it itself: a caller
        // that turned finalize() off (RepairDurationMismatch stages a trim and validates it before
        // committing) has no other way to reach the file that was written.
        return Result::successWithObject(
            SubtitleConversionOutcome::embedded($convertedTracks, $cleanedTracks, $embeddedTempFile, $leftTracks),
            'Subtitles converted, cleaned, and embedded.',
        );
    }


    /**
     * Converts each chosen track in one of `$convertFrom` to SRT and adds the SRT track right after
     * the track it was made from, which stays in the video as it was, with its flags. The new
     * track takes the source track's language and flags, a title from {@see AddedSrtTrackName},
     * and the Default flag only with `$takesDefault`, which moves the source track's Default flag
     * to it. With `$clean` the new track is cleaned as Clean Subtitle Files cleans a file, and no
     * other track is touched.
     *
     * No track copy goes to the trash, because no track of the video changes, and the video the
     * output replaces goes to the trash whole when it is installed.
     *
     * @param list<string> $convertFrom The source formats by extension, such as `ass` and `vtt`.
     * @param list<string> $languages The languages of the tracks to convert.
     * @return Result<SubtitleConversionOutcome> The tracks it converted, as `converted`, and the
     *                                           ones it left, with why. A dry run succeeds with
     *                                           the tracks a real run would add and writes nothing.
     */
    public function extractConvertAddBeside(
        TaskRunFile $taskRunFile,
        SubtitleTrackCollection $tracks,
        array $convertFrom,
        array $languages,
        bool $convertStyledAss = false,
        bool $clean = false,
        ?SubtitleCleaningOptions $options = null,
        bool $takesDefault = false,
        bool $finalize = true,
    ): Result {
        $extractResult = $this->extractCandidates(
            $taskRunFile,
            $tracks,
            fn(SubtitleTrack $track): bool => in_array($track->getExtension(), $convertFrom, true) && $this->isSelected($track, $languages, null),
        )->log($this->resultHandler, __METHOD__);
        if ($extractResult->isFailureOrNoOp()) {
            if ($extractResult->getStatus() === ResultStatus::Failure) {
                return $extractResult;
            }
            return Result::successWithObject(SubtitleConversionOutcome::unchanged([]), $extractResult->getMessage(), LogLevel::Verbose);
        }

        /** @var list<SubtitleTrackSummary> $converted */
        $converted = [];
        /** @var list<array{track: SubtitleTrackSummary, reason: TrackLeftReason}> $left */
        $left = [];
        /** @var list<SubtitleTrackAddition> $additions */
        $additions = [];
        $isMkv = strtolower($taskRunFile->getExtension()) === 'mkv';
        foreach ($extractResult->getValue() as $track) {
            $summary = SubtitleTrackSummary::of($track);
            $from = $track->getExtension();
            $empty = $this->trackIsEmpty($track, SubtitleBytes::isEmpty($track->getSubtitleFile()->getRealPath())->log($this->resultHandler, __METHOD__));
            if ($empty->isFailure()) {
                return $empty;
            }
            $verdict = $empty->getValue() ? Result::successWithObject(TrackLeftReason::Empty) : $this->stylingVerdict($track, $convertStyledAss);
            if ($verdict->isFailure()) {
                return $verdict;
            }
            if ($verdict->getValue() !== null) {
                $left[] = ['track' => $summary, 'reason' => $verdict->getValue()];
                continue;
            }

            $convertResult = $this->subtitleConverter->convertSubtitle($track->getSubtitleFile(), $from, 'srt')->log($this->resultHandler, __METHOD__);
            if ($convertResult->isFailure() && $convertResult->getSubtype() === ResultSubtype::FileSystemFailure) {
                return $convertResult;
            }
            if ($convertResult->isFailure()) {
                $left[] = ['track' => $summary, 'reason' => TrackLeftReason::ConversionFailed];
                continue;
            }
            $this->subtitleHelper->addTempFile($track->getSubtitleFile()->getRealPath());
            $newFile = preg_replace('/\.' . preg_quote($from, '/') . '$/', '.srt', $track->getSubtitleFile()->getRealPath()) ?? $track->getSubtitleFile()->getRealPath();
            $track->getSubtitleFile()->updateFilePath($newFile);
            $track->getSubtitleFile()->markModified(SubtitleChangeReason::FormatConverted);

            if ($clean) {
                // The new track is a temp file that no person has seen, so no copy of it is kept.
                $cleaned = $this->subtitleCleaner->cleanSubtitle($track->getSubtitleFile(), $options)->log($this->resultHandler, __METHOD__);
                if ($cleaned->getStatus() === ResultStatus::Failure && !$cleaned->getFailureReason() instanceof CleanFailure) {
                    return $cleaned;
                }
            }

            $converted[] = $summary;
            $additions[] = new SubtitleTrackAddition(
                $isMkv ? TrackRewrite::atStreamIndex($track->getId(), $track->getUid()) : TrackRewrite::atSubtitleOrdinal($track->getId()),
                $track->getSubtitleFile()->getRealPath(),
                AddedSrtTrackName::of($track->getTitle(), SubtitleFormat::fromExtension($from)->label()),
                $takesDefault,
            );
        }

        if ($additions === []) {
            return Result::successWithObject(SubtitleConversionOutcome::unchanged($left), 'Skipping. No subtitle track was converted.', LogLevel::Verbose);
        }
        if ($this->runOptions->isDryRun()) {
            $refused = $this->dryRunRefusal($taskRunFile);
            if ($refused !== null) {
                return $refused;
            }
            return Result::successWithObject(SubtitleConversionOutcome::dryRun($converted, [], $left), 'Dry run: SRT tracks would be added.');
        }

        $added = $this->trackRewriter->addBeside($taskRunFile, $additions)->log($this->resultHandler, __METHOD__);
        if ($added->isFailure()) {
            return $added;
        }
        $embeddedTempFile = $added->getValue()->path;
        if ($finalize) {
            $finalizeResult = $this->finalize($taskRunFile, $tracks, $embeddedTempFile)->log($this->resultHandler, __METHOD__);
            if ($finalizeResult->isFailure()) {
                return $finalizeResult;
            }
        }

        return Result::successWithObject(SubtitleConversionOutcome::embedded($converted, [], $embeddedTempFile, $left), 'SRT tracks added.');
    }

    /**
     * What an ASS track's styling says about converting it: null when it converts, Empty for a
     * script with no dialogue line, and Styled for a track with styling SRT cannot keep while
     * converting styled tracks is off. A track in another format converts. With converting styled
     * tracks on, a script the parser cannot read goes to FFmpeg's conversion unread, and with it
     * off the parser's failure is the answer.
     *
     * @return Result<TrackLeftReason|null>
     */
    private function stylingVerdict(SubtitleTrack $track, bool $convertStyledAss): Result
    {
        if (!SubtitleFormat::fromExtension($track->getExtension())->canAnalyzeAssStyling()) {
            return Result::success();
        }
        $parseAssResult = $this->subtitleHelper->parseAssSubtitle($track->getSubtitleFile()->getRealPath())->log($this->resultHandler, __METHOD__);
        if ($parseAssResult->isFailure()) {
            return $convertStyledAss ? Result::success() : $parseAssResult;
        }
        /** @var array{Events: array<string, array<int, array{Text: string, Start: string, End: string, Layer?: string, Actor?: string, MarginL?: string, MarginR?: string, MarginV?: string, Effect?: string}>>, 'V4 Styles'?: array<string, array<string, mixed>>, 'V4+ Styles'?: array<string, array<string, mixed>>} $assArray */
        $assArray = $parseAssResult->getValue();
        $stylingResult = $this->assSubtitleAnalyzer->styling($assArray);
        if ($stylingResult->isFailure()) {
            return $stylingResult;
        }
        if ($stylingResult->getValue() === AssStyling::NoEvents) {
            return Result::successWithObject(TrackLeftReason::Empty);
        }
        if (!$convertStyledAss && $stylingResult->getValue()->isStyled()) {
            $this->assSubtitleAnalyzer->warnUnconvertible($stylingResult->getValue());

            return Result::successWithObject(TrackLeftReason::Styled);
        }

        return Result::success();
    }

    /**
     * @param TaskRunFile $taskRunFile
     * @param SubtitleTrackCollection $tracks
     * @param string[]|null $extToClean
     * @param string[] $langToClean
     * @param SubtitleCleaningOptions|null $options How aggressively the tracks are cleaned,
     *                                              taking the defaults when omitted.
     * @param PlannedTracks|null $planned The tracks a plan names, which replace `$langToClean`,
     *                                    with the Keep and Remove choices for each.
     * @return Result<SubtitleConversionOutcome> The tracks cleaned or left, including a dry run.
     */
    public function extractCleanEmbed(
        TaskRunFile               $taskRunFile,
        SubtitleTrackCollection $tracks,
        ?array                  $extToClean = null,
        array                   $langToClean = ['en', 'enm'],
        ?SubtitleCleaningOptions $options = null,
        ?PlannedTracks          $planned = null,
        bool                    $finalize = true,
    ): Result {
        return $this->takingBackCopiesOfNoChange($taskRunFile, fn(): Result => $this->cleanEmbed($taskRunFile, $tracks, $extToClean, $langToClean, $options, $planned, $finalize));
    }

    /**
     * {@see extractCleanEmbed()}, whose copies in the trash that method takes back when the video stays as it was.
     *
     * @param string[]|null $extToClean
     * @param string[] $langToClean
     * @return Result<SubtitleConversionOutcome>
     */
    private function cleanEmbed(
        TaskRunFile               $taskRunFile,
        SubtitleTrackCollection $tracks,
        ?array                  $extToClean,
        array                   $langToClean,
        ?SubtitleCleaningOptions $options,
        ?PlannedTracks          $planned,
        bool                    $finalize,
    ): Result {
        $extToClean ??= SubtitleFormat::cleanableExtensions();

        $this->logger->verbose('Starting extract-clean-embed...');

        $originalCount = $tracks->count();

        $extractResult = $this->extractCandidates(
            $taskRunFile,
            $tracks,
            fn(SubtitleTrack $track): bool => in_array($track->getExtension(), $extToClean, true)
                && (($langToClean === [] && $planned === null) || $this->isSelected($track, $langToClean, $planned)),
        )->log($this->resultHandler, __METHOD__);
        $scope = self::scopeLabel($extToClean, $langToClean, $planned);
        if ($extractResult->isFailureOrNoOp()) {
            // getStatus() not isFailure(): the isFailureOrNoOp() narrowing to never trips
            // PHPStan's ImpossibleCheckType analysis of isFailure().
            if ($extractResult->getStatus() === ResultStatus::Failure) {
                return $extractResult;
            }
            return Result::successWithObject(SubtitleConversionOutcome::unchanged([]), 'Skipping. No ' . $scope . ' subtitles to clean.', LogLevel::Verbose);
        }

        /** @var list<SubtitleTrack> $changedTracks */
        $changedTracks = [];
        /** @var list<SubtitleTrackSummary> $cleanedTracks */
        $cleanedTracks = [];
        $left = [];
        $thresholdRemovals = [];
        foreach ($extractResult->getValue() as $track) {
            $summary = SubtitleTrackSummary::of($track);
            $empty = $this->trackIsEmpty($track, SubtitleBytes::isEmpty($track->getSubtitleFile()->getRealPath())->log($this->resultHandler, __METHOD__));
            if ($empty->isFailure()) {
                return $empty;
            }
            if ($empty->getValue()) {
                $left[] = ['track' => $summary, 'reason' => TrackLeftReason::Empty];
                continue;
            }
            $cleanResult = $this->cleanSubtitle($taskRunFile, $track->getSubtitleFile(), $track->getId(), $options, $planned?->lineOverrides($track) ?? [], $track, $planned?->holds($track)->edits ?? [])
                ->log($this->resultHandler, __METHOD__);
            // A track whose every cue scores as an ad is kept whole, and the other tracks are
            // still cleaned. The patterns are more likely wrong for it than the track all ads.
            if ($cleanResult->isFailure() && $cleanResult->getFailureReason() === CleanFailure::EveryCueIsAnAd) {
                $left[] = ['track' => $summary, 'reason' => TrackLeftReason::EveryCueIsAnAd];
                continue;
            }
            if ($cleanResult->isFailure()) {
                return $cleanResult;
            }
            // A dry run never reports success, so the ledger is what says this track
            // would change. `isModified()` is not the question: a subtitle whose only
            // change is its line endings is clean, and re-muxing the video for that is
            // the whole library rewritten for nothing.
            if ($cleanResult->isSuccess() || $track->getSubtitleFile()->hasSubstantiveChange()) {
                $changedTracks[] = $track;
                $cleanedTracks[] = $summary;
                $name = implode(', ', array_filter(['track ' . $summary->trackId, $summary->language], static fn(string $part): bool => $part !== ''));
                foreach ($track->getSubtitleFile()->getCleanerData()->getThresholdRemovals() as $line) {
                    $thresholdRemovals[] = ThresholdRemovalWords::entry($line, $name);
                }
            } else {
                $reason = $options !== null && $options->languages !== [] && !$this->languageMatcher->matches($track->getLanguageTag(), $options->languages)
                    ? TrackLeftReason::OutsideCleaningLanguages : TrackLeftReason::AlreadyClean;
                $left[] = ['track' => $summary, 'reason' => $reason];
            }
        }

        if ($changedTracks === []) {
            return Result::successWithObject(SubtitleConversionOutcome::unchanged($left), 'Skipping. All ' . $scope . ' subtitles are clean.', LogLevel::Verbose);
        }

        // Before the rewrite, never after it: the rewrite is a full re-mux of the video,
        // and the per-track analysis above is what the dry run exists to show.
        if ($this->runOptions->isDryRun()) {
            $refused = $this->dryRunRefusal($taskRunFile);
            if ($refused !== null) {
                return $refused;
            }
            return Result::successWithObject(
                SubtitleConversionOutcome::dryRun([], $cleanedTracks, $left),
                'Dry run: subtitles would be cleaned and re-embedded ('
                . count($changedTracks) . ' of ' . $originalCount . ' tracks).',
            );
        }

        $embedResult = $this->rewriteTracks($taskRunFile, $changedTracks)->log($this->resultHandler, __METHOD__);
        if ($embedResult->isFailure()) {
            return $embedResult;
        }
        if ($embedResult->getStatus() === ResultStatus::NoOp) {
            foreach ($cleanedTracks as $track) {
                $left[] = ['track' => $track, 'reason' => TrackLeftReason::SameAsVideo];
            }
            return Result::successWithObject(SubtitleConversionOutcome::unchanged($left), $embedResult->getMessage());
        }
        // The path is carried, not recomputed. The output temp name ends in a random
        // suffix, so the rewriter that wrote it is the only thing that knows where it is.
        $embeddedTempFile = $embedResult->getValue();

        if ($finalize) {
            $finalizeResult = $this->finalize($taskRunFile, $tracks, $embeddedTempFile)->log($this->resultHandler, __METHOD__);
            if ($finalizeResult->isFailure()) {
                return $finalizeResult;
            }
        }

        return Result::successWithObject(
            SubtitleConversionOutcome::embedded([], $cleanedTracks, $embeddedTempFile, $left)->withThresholdRemovals($thresholdRemovals),
            'Subtitles processed and embedded.',
        );
    }

    /**
     * Extracts the SRT tracks to fix, hands each one's text to `$fix`, writes back what it
     * returns, and puts the changed tracks back into the video in one rewrite.
     *
     * `$fix` answers success with the fixed text, a no-op whose message says why a track is
     * left as it is, or a failure that stops the video. It never writes, so a dry run runs
     * it in full and stops before the rewrite.
     *
     * `$retimes` says the fix changes the timing, so the changed tracks are recorded in the
     * file's {@see EmbeddedTrackFacts} as retimed, so a checked track waits again on New
     * Subtitles, whether a plan from Edit Subtitles names it or not.
     *
     * @param PlannedTracks|null $planned The tracks a plan names, or null for every SRT track.
     * @param callable(SubtitleTrack, string): Result<string> $fix
     * @return Result<EmbeddedFixOutcome> The tracks it fixed and the ones it left.
     */
    public function extractFixEmbed(
        TaskRunFile             $taskRunFile,
        SubtitleTrackCollection $tracks,
        ?PlannedTracks          $planned,
        callable                $fix,
        bool                    $finalize = true,
        bool                    $retimes = false,
    ): Result {
        return $this->takingBackCopiesOfNoChange($taskRunFile, fn(): Result => $this->fixEmbed($taskRunFile, $tracks, $planned, $fix, $finalize, $retimes));
    }

    /**
     * {@see extractFixEmbed()}, whose copies in the trash that method takes back when the video stays as it was.
     *
     * @param callable(SubtitleTrack, string): Result<string> $fix
     * @return Result<EmbeddedFixOutcome>
     */
    private function fixEmbed(
        TaskRunFile             $taskRunFile,
        SubtitleTrackCollection $tracks,
        ?PlannedTracks          $planned,
        callable                $fix,
        bool                    $finalize,
        bool                    $retimes,
    ): Result {
        $extractResult = $this->extractCandidates(
            $taskRunFile,
            $tracks,
            static fn(SubtitleTrack $track): bool => SubtitleFormat::fromExtension($track->getExtension())->canFix()
                && ($planned === null || $planned->includes($track)),
        )->log($this->resultHandler, __METHOD__);
        if ($extractResult->isFailureOrNoOp()) {
            if ($extractResult->getStatus() === ResultStatus::Failure) {
                return $extractResult;
            }
            return Result::successWithObject(EmbeddedFixOutcome::unchanged([]), 'Skipping. No SRT subtitle track to fix.', LogLevel::Verbose);
        }

        $dryRun = $this->runOptions->isDryRun();
        /** @var list<SubtitleTrackSummary> $fixed */
        $fixed = [];
        /** @var list<array{track: SubtitleTrackSummary, reason: string}> $unchanged */
        $unchanged = [];
        /** @var list<SubtitleTrack> $changedTracks */
        $changedTracks = [];
        foreach ($extractResult->getValue() as $track) {
            $summary = SubtitleTrackSummary::of($track);
            $path = $track->getSubtitleFile()->getRealPath();
            $text = SubtitleBytes::load($path)->log($this->resultHandler, __METHOD__);
            if ($text->isFailure()) {
                return $text;
            }
            // An empty track is left as it is, the way the other pipelines leave one, because
            // the fix would read it as a subtitle it cannot clean and fail the whole video.
            $empty = $this->trackIsEmpty($track, Result::successWithBool(SubtitleBytes::textHoldsNoCue($text->getValue())));
            if ($empty->isFailure()) {
                return $empty;
            }
            if ($empty->getValue()) {
                $unchanged[] = ['track' => $summary, 'reason' => self::TRACK_IS_EMPTY];
                continue;
            }

            $fixResult = $fix($track, $text->getValue())->log($this->resultHandler, __METHOD__);
            if ($fixResult->getStatus() === ResultStatus::Failure) {
                return Result::commandFailure("Could not fix the subtitle track\nTrack " . ($track->getStreamOrder() ?? $track->getId()))
                    ->withCategory(LogCategory::forClass(self::class))->withCause($fixResult);
            }
            if ($fixResult->isNoOp()) {
                $unchanged[] = ['track' => $summary, 'reason' => $fixResult->getMessage()];
                continue;
            }

            if (!$dryRun && @file_put_contents(WindowsLongPath::forPhp($path), $fixResult->getValue()) === false) {
                return Result::fileSystemFailure("Could not write the fixed track\n" . LogText::path($path))->withCategory(LogCategory::forClass(self::class));
            }
            $fixed[] = $summary;
            $changedTracks[] = $track;
        }

        if ($changedTracks === []) {
            return Result::successWithObject(
                EmbeddedFixOutcome::unchanged($unchanged),
                'Skipping. Nothing to fix in ' . CountFormatter::withNoun(count($unchanged), 'track', 'tracks') . '.',
                LogLevel::Verbose,
            );
        }

        // Before the rewrite, as in the other pipelines, so a dry run reports the tracks a
        // real run would change without re-muxing the video.
        if ($dryRun) {
            $refused = $this->dryRunRefusal($taskRunFile);
            if ($refused !== null) {
                return $refused;
            }
            return Result::successWithObject(
                EmbeddedFixOutcome::dryRun($fixed, $unchanged),
                'Dry run: subtitles would be fixed and re-embedded (' . count($fixed) . ' of ' . $tracks->count() . ' tracks).',
            );
        }

        $embedResult = $this->rewriteTracks($taskRunFile, $changedTracks)->log($this->resultHandler, __METHOD__);
        if ($embedResult->isFailure()) {
            return $embedResult;
        }
        if ($embedResult->getStatus() === ResultStatus::NoOp) {
            foreach ($fixed as $track) {
                $unchanged[] = ['track' => $track, 'reason' => self::SAME_AS_VIDEO];
            }
            return Result::successWithObject(EmbeddedFixOutcome::unchanged($unchanged), $embedResult->getMessage());
        }
        $embeddedTempFile = $embedResult->getValue();
        // A retime is recorded only once the video holds it, so a dry run or a failed rewrite
        // leaves every track's check as it was.
        if ($retimes) {
            $facts = EmbeddedTrackFacts::of($taskRunFile);
            foreach ($changedTracks as $track) {
                $facts = $facts->withRetimed(EmbeddedTrackFacts::trackKey($track->getUid(), $track->getStreamOrder() ?? $track->getId()));
            }
            $facts->recordOn($taskRunFile);
        }

        if ($finalize) {
            $finalizeResult = $this->finalize($taskRunFile, $tracks, $embeddedTempFile)->log($this->resultHandler, __METHOD__);
            if ($finalizeResult->isFailure()) {
                return $finalizeResult;
            }
        }

        return Result::successWithObject(
            EmbeddedFixOutcome::embedded($fixed, $unchanged, $embeddedTempFile),
            'Subtitles fixed and embedded.',
        );
    }

    /**
     * Whether a pipeline processes this track: one the plan names, or one in the run's
     * languages when there is no plan, as {@see LanguageMatcher} reads them.
     *
     * @param string[] $languages
     */
    private function isSelected(SubtitleTrack $track, array $languages, ?PlannedTracks $planned): bool
    {
        return $planned === null
            ? $this->languageMatcher->matches($track->getLanguageTag(), array_values($languages))
            : $planned->includes($track);
    }

    /**
     * The tracks a pipeline looked for, as its no-op message names them.
     *
     * @param string[] $extensions
     * @param string[] $languages
     */
    private static function scopeLabel(array $extensions, array $languages, ?PlannedTracks $planned): string
    {
        $formats = strtoupper(implode('|', $extensions));

        return $planned === null
            ? ($languages === [] ? 'all languages' : strtoupper(implode('|', $languages))) . ' - ' . $formats
            : 'planned ' . $formats;
    }


    /**
     * Extracts the text subtitles of `$extToTrim` and `$langToTrim`, cuts each at
     * `$videoDuration` seconds and embeds them again. A null `$langToTrim` takes every
     * language, and a null `$extToTrim` every format a trim can rewrite.
     *
     * @param string[]|null $extToTrim
     * @param string[]|null $langToTrim
     * @return Result<SubtitleTrimOutcome>
     */
    public function extractTrimEmbed(
        TaskRunFile               $taskRunFile,
        SubtitleTrackCollection $tracks,
        float                   $videoDuration,
        ?array                  $extToTrim = null,
        ?array                  $langToTrim = ['en', 'enm'],
        bool                    $finalize = true,
    ): Result {
        return $this->takingBackCopiesOfNoChange($taskRunFile, fn(): Result => $this->trimEmbed($taskRunFile, $tracks, $videoDuration, $extToTrim, $langToTrim, $finalize));
    }

    /**
     * {@see extractTrimEmbed()}, whose copies in the trash that method takes back when the video stays as it was.
     *
     * @param string[]|null $extToTrim
     * @param string[]|null $langToTrim
     * @return Result<SubtitleTrimOutcome>
     */
    private function trimEmbed(
        TaskRunFile               $taskRunFile,
        SubtitleTrackCollection $tracks,
        float                   $videoDuration,
        ?array                  $extToTrim,
        ?array                  $langToTrim,
        bool                    $finalize,
    ): Result {
        $extToTrim ??= SubtitleFormat::trimmableExtensions();

        $this->logger->verbose("Starting extract → trim → embed pipeline (duration: {$videoDuration}s)");

        // Trimming is a Matroska task. Both callers select MKV files, and the track ids they
        // pass are mkvmerge's.
        if (strtolower($taskRunFile->getExtension()) !== 'mkv') {
            return Result::invalidArgumentFailure(
                'Subtitle trimming rewrites MKV files only: ' . LogText::path($taskRunFile->getRealPath()),
                LogLevel::Error,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $originalCount = $tracks->count();

        $extractResult = $this->extractCandidates(
            $taskRunFile,
            $tracks,
            fn(SubtitleTrack $track): bool => in_array($track->getExtension(), $extToTrim, true)
                && ($langToTrim === null || $this->languageMatcher->matches($track->getLanguageTag(), array_values($langToTrim))),
        )->log($this->resultHandler, __METHOD__);
        if ($extractResult->isFailureOrNoOp()) {
            if ($extractResult->getStatus() === ResultStatus::Failure) {
                return $extractResult;
            }
            return Result::successWithObject(new SubtitleTrimOutcome(), "No subtitles were trimmed.", LogLevel::Verbose);
        }

        /** @var list<SubtitleTrack> $trimmedTracks */
        $trimmedTracks = [];
        $trimmed = [];
        $within = [];
        $empty = [];

        foreach ($extractResult->getValue() as $track) {
            $summary = SubtitleTrackSummary::of($track);
            $holdsNothing = $this->trackIsEmpty($track, SubtitleBytes::isEmpty($track->getSubtitleFile()->getRealPath())->log($this->resultHandler, __METHOD__));
            if ($holdsNothing->isFailure()) {
                return $holdsNothing;
            }
            if ($holdsNothing->getValue()) {
                $empty[] = $summary;
                continue;
            }

            $trimResult = $this->subtitleTrimmer->trimToDuration($track->getSubtitleFile(), $videoDuration)->log($this->resultHandler, __METHOD__);
            if ($trimResult->isFailureOrNoOp()) {
                // getStatus() not isFailure(): the isFailureOrNoOp() narrowing to
                // never trips phpstan's ImpossibleCheckType analysis of isFailure().
                if ($trimResult->getStatus() === ResultStatus::Failure) {
                    return $trimResult;
                }
                $within[] = $summary;
                continue;
            }
            $trimmedTracks[] = $track;
            $trimmed[] = $summary;
        }

        if ($trimmedTracks === []) {
            return Result::successWithObject(new SubtitleTrimOutcome(withinDuration: $within, empty: $empty), "No subtitles were trimmed.", LogLevel::Verbose);
        }

        // Before the rewrite, never after it: the rewrite is a full re-mux of the video,
        // and the per-track analysis above is what the dry run exists to show.
        if ($this->runOptions->isDryRun()) {
            $refused = $this->dryRunRefusal($taskRunFile);
            if ($refused !== null) {
                return $refused;
            }
            return Result::successWithObject(
                new SubtitleTrimOutcome($trimmed, $within, $empty, dryRun: true),
                'Dry run: subtitles would be trimmed and re-embedded ('
                . count($trimmedTracks) . ' of ' . $originalCount . ' tracks).',
            );
        }

        $embedResult = $this->rewriteTracks($taskRunFile, $trimmedTracks)->log($this->resultHandler, __METHOD__);
        if ($embedResult->isFailure()) {
            return $embedResult;
        }
        if ($embedResult->getStatus() === ResultStatus::NoOp) {
            return Result::successWithObject(new SubtitleTrimOutcome(withinDuration: [...$within, ...$trimmed], empty: $empty), $embedResult->getMessage());
        }
        $embeddedTempFile = $embedResult->getValue();

        if ($finalize) {
            $finalizeResult = $this->finalize($taskRunFile, $tracks, $embeddedTempFile)->log($this->resultHandler, __METHOD__);
            if ($finalizeResult->isFailure()) {
                return $finalizeResult;
            }
        }

        // The path is carried out even when this workflow finalized it itself: a caller
        // that turned finalize() off (RepairDurationMismatch stages a trim and validates it before
        // committing) has no other way to reach the file that was written.
        return Result::successWithObject(new SubtitleTrimOutcome($trimmed, $within, $empty, embeddedFile: $embeddedTempFile), 'Subtitles extracted, trimmed, and embedded.');
    }


    /**
     * @param TaskRunFile $taskRunFile
     * @param SubtitleFile $subtitleFile
     * @param int|null $streamOrder Overall track index (stream_order) from mediainfo/mkvmerge; null for standalone files.
     * @param array<string, 'keep'|'remove'> $lineOverrides Keep and Remove choices keyed by `CleanCueIdentity`.
     * @param SubtitleTrack|null $track The embedded track the file was taken from, which its backup copies record.
     * @param array<string, string> $cueEdits The text a person wrote for a cue, keyed by `CleanCueIdentity`.
     * @return Result<mixed>
     */
    public function cleanSubtitle(
        TaskRunFile                $taskRunFile,
        SubtitleFile             $subtitleFile,
        ?int                     $streamOrder = null,
        ?SubtitleCleaningOptions $options = null,
        array                    $lineOverrides = [],
        ?SubtitleTrack           $track = null,
        array                    $cueEdits = [],
    ): Result {
        // A sidecar the item is has a place in the library to go back to. An embedded track
        // has only its description.
        $originalPath = $taskRunFile->getRealPath() === $subtitleFile->getRealPath() ? $subtitleFile->getRealPath() : null;
        if (!file_exists(WindowsLongPath::forPhp($subtitleFile->getRealPath()))) {
            return Result::fileNotFoundFailure('Subtitle file not found or empty.');
        }
        $empty = SubtitleBytes::isEmpty($subtitleFile->getRealPath())->log($this->resultHandler, __METHOD__);
        if ($empty->isFailure()) {
            return $empty;
        }
        if ($empty->getValue()) {
            return Result::fileNotFoundFailure('Subtitle file not found or empty.');
        }

        if (!SubtitleFormat::fromExtension($subtitleFile->getExtension())->canClean()) {
            return Result::invalidFileExtensionFailure('File is not an ' . SubtitleFormat::cleanableNames('or') . ' file.');
        }

        // The cleaner refuses a non-English subtitle on its own. This check skips the
        // workflow before preparing a backup for a foreign sidecar.
        $languageSkip = $this->subtitleCleaner->languageSkipResult($subtitleFile, $options);
        if ($languageSkip !== null) {
            return $languageSkip;
        }

        $originalTrashFile = '';
        $backupTaken = false;
        $beforeWrite = function () use ($taskRunFile, $subtitleFile, $track, &$originalTrashFile, &$backupTaken): Result {
            // The cleaner rewrites a sidecar item where it stands, so the hard link policy
            // runs first. An embedded track is an extracted temp copy with one name.
            if ($taskRunFile->getRealPath() === $subtitleFile->getRealPath()) {
                $linked = $this->hardLinkGuard->beforeInPlaceEdit($taskRunFile, $this->runOptions->isDryRun())
                    ->log($this->resultHandler, __METHOD__);
                if ($linked->isFailureOrNoOp()) {
                    return $linked;
                }
                // A file that refuses the write is left as it is, and no copy of it goes to the trash.
                $opens = $this->fileTransfer->opensForRewrite($subtitleFile->getRealPath(), TransferOptions::labeled('clean-subtitle'))->log($this->resultHandler, __METHOD__);
                if ($opens->isFailure()) {
                    return $opens;
                }
            }

            // A sidecar's copy that a stopped run left there with the same bytes and time is taken
            // as this run's own, so the stop leaves one copy and not two.
            $originalTrashResult = $this->trashPathProvider
                ->getTrashVariantFileReusing($taskRunFile->getRealPath(), $subtitleFile->getRealPath(), 'ORIGINAL', TrashFolder::ofTheRun(), $track !== null ? self::trackCopyHint($taskRunFile, TrashCopyRole::ORIGINAL_SUBTITLE) : null, OutputRoom::trashCopyOf($subtitleFile->getRealPath()));
            if ($originalTrashResult->isFailure()) {
                return $originalTrashResult;
            }
            $originalTrashFile = $originalTrashResult->getValue()->path;

            $backup = $originalTrashResult->getValue()->alreadyThere
                ? Result::success()
                : $this->fileTransfer
                    ->copy($subtitleFile->getRealPath(), $originalTrashFile, TransferOptions::labeled('trash-original-subtitle'))
                    ->log($this->resultHandler, __METHOD__);
            if ($backup->isFailure()) {
                return Result::fileSystemFailure(
                    'Filesystem error copying backup file to ' . LogText::path($originalTrashFile) . ': ' . $backup->getMessage(),
                );
            }
            $backupTaken = true;

            return Result::success();
        };

        $this->logger->verbose('Cleaning subtitles... ' . LogText::name($subtitleFile->getBaseName()));

        $modified = false;

        $cleanResult = $this->subtitleCleaner->cleanSubtitle($subtitleFile, $options, $beforeWrite, lineOverrides: $lineOverrides, cueEdits: $cueEdits)
            ->log($this->resultHandler, __METHOD__);
        // getStatus() not isFailure(): the isFailure() assertion narrows to never and
        // phpstan then deems the no-op branch below impossible.
        if ($cleanResult->getStatus() === ResultStatus::Failure) {
            $this->keepOriginalBackup($taskRunFile, $originalTrashFile, $backupTaken, $streamOrder, $track, $originalPath);
            return $cleanResult;
        }
        if ($cleanResult->isNoOp()) {
            return $cleanResult;
        }

        if ($subtitleFile->isModified()) {
            $modified = true;
        }

        if ($modified || count($subtitleFile->getCleanerData()->getPurgeLines()) > 0) {
            $this->logger->info('Cleaned subtitles successfully.');
            $this->keepCleanedCopy($taskRunFile, $subtitleFile, $streamOrder, $track, $originalPath);
            $modified = true;
        } else {
            $this->logger->verbose('Cleaning subtitles... nothing found.');
        }

        if (!$modified) {
            return Result::noOp("No subtitles were modified.", LogLevel::Verbose);
        }

        $this->keepOriginalBackup($taskRunFile, $originalTrashFile, $backupTaken, $streamOrder, $track, $originalPath);

        // The cleaner rewrote the file where it stands, so the batch orchestrator has to
        // be told. A task that reports `changed` with no recorded replacement is marked
        // errored by OutputFileReconciler.
        //
        // This applies only when the item is the subtitle. The embed pipelines above call
        // this method with the video as the item and an extracted track as the file, and
        // recording there would claim the video was rewritten and collide with the real
        // install that finalize() performs. recordReplacement is write-once.
        //
        // The pre-clean copy is handed over with the edit, so the superseded row records
        // where it is and Restore Original can put it back.
        if (!$this->runOptions->isDryRun() && $taskRunFile->getRealPath() === $subtitleFile->getRealPath()) {
            $recordResult = $this->fileInstaller
                ->recordInPlaceEdit($taskRunFile, $backupTaken && $originalTrashFile !== '' ? $originalTrashFile : null)
                ->log($this->resultHandler, __METHOD__);
            if ($recordResult->isFailure()) {
                return $recordResult;
            }
        }

        // A reported change has a pre-write backup when this is a real run.
        if (count($subtitleFile->getCleanerData()->getPurgeLines()) > 0
            || count($subtitleFile->getCleanerData()->getTrimmedLines()) > 0
            || count($subtitleFile->getCleanerData()->getWarnLines()) > 0
            || count($subtitleFile->getCleanerData()->getAlwaysWarnLines()) > 0) {
            $this->logger->verbose('"' . LogText::path($originalTrashFile) . '"', ConsoleLabel::ORIGINAL_COPY);
        }

        return Result::success();
    }

    /**
     * Cleans `$copy`, a copy of the subtitle file `$subtitleFile` made at its path, and leaves the file itself
     * as it is, for a task that holds the cleaned copy in Staged Files or installs it once it knows
     * whether it is unsure of it. The language gate reads the file's own name, because the copy's
     * name in `.tmp/` carries no language, and the cleaner then cleans the copy with the gate off.
     *
     * It answers the cleaned copy, a no-op whose message says why the file needs no clean, the
     * language gate's included, or a failure, as {@see cleanSubtitle()} does. The caller owns the
     * copy's path and removes the copy unless it keeps it, and hands the copy over unread, because
     * the cleaner reads it once it is made.
     *
     * @param array<string, 'keep'|'remove'> $lineOverrides Keep and Remove choices keyed by `CleanCueIdentity`.
     * @param array<string, string> $cueEdits The text a person wrote for a cue, keyed by `CleanCueIdentity`.
     * @return Result<SubtitleFile>
     */
    public function cleanSubtitleCopy(
        SubtitleFile            $subtitleFile,
        SubtitleFile            $copy,
        SubtitleCleaningOptions $options,
        array                   $lineOverrides = [],
        array                   $cueEdits = [],
    ): Result {
        $languageSkip = $this->subtitleCleaner->languageSkipResult($subtitleFile, $options);
        if ($languageSkip !== null) {
            return $languageSkip;
        }
        $copied = $this->fileTransfer->copy($subtitleFile->getRealPath(), $copy->getRealPath(), TransferOptions::labeled('stage-subtitle'))
            ->log($this->resultHandler, __METHOD__);
        if ($copied->isFailure()) {
            return $copied;
        }
        $cleaned = $this->subtitleCleaner->cleanSubtitle($copy, $options->withoutLanguageGate(), lineOverrides: $lineOverrides, cueEdits: $cueEdits)
            ->log($this->resultHandler, __METHOD__);
        if ($cleaned->isFailureOrNoOp()) {
            return $cleaned;
        }

        return Result::successWithObject($copy, 'Cleaned a copy of the subtitle.', LogLevel::Verbose);
    }

    /**
     * Keeps a copy of the cleaned subtitle in the trash and records it. The subtitle is already
     * cleaned, so a copy that cannot be made, or that the trash disk has no room for, is logged and
     * fails nothing.
     */
    private function keepCleanedCopy(
        TaskRunFile $taskRunFile,
        SubtitleFile $subtitleFile,
        ?int $streamOrder,
        ?SubtitleTrack $track,
        ?string $originalPath,
    ): void {
        $trashFile = $this->trashPathProvider
            ->getTrashVariantFile($taskRunFile->getRealPath(), $subtitleFile->getRealPath(), 'CLEANED', TrashFolder::ofTheRun(), $track !== null ? self::trackCopyHint($taskRunFile, TrashCopyRole::CLEANED_SUBTITLE) : null, $track === null ? OutputRoom::trashCopyOf($subtitleFile->getRealPath()) : OutputRoom::trashCopyOfTrack('subtitle', $taskRunFile->getRealPath()))
            ->log($this->resultHandler, __METHOD__);
        if ($trashFile->isFailure()) {
            return;
        }
        $kept = $this->fileTransfer
            ->copy($subtitleFile->getRealPath(), $trashFile->getValue(), TransferOptions::labeled('trash-cleaned-subtitle'))
            ->log($this->resultHandler, __METHOD__);
        if ($kept->isSuccess()) {
            $this->logger->verbose('"' . $trashFile->getValue() . '"', ConsoleLabel::CLEANED_COPY);
            $this->pushTrashFile($taskRunFile, 'cleaned_subtitle', $trashFile->getValue(), $streamOrder, $track, $originalPath);
        }
    }

    /**
     * Record the pre-clean backup on the item so the trash view can restore it.
     *
     * A no-op when no backup was taken (a dry run), so callers do not each have to
     * repeat the check.
     */
    private function keepOriginalBackup(
        TaskRunFile $taskRunFile,
        string    $originalTrashFile,
        bool      $backupTaken,
        ?int      $streamOrder,
        ?SubtitleTrack $track,
        ?string   $originalPath,
    ): void {
        if (!$backupTaken || $originalTrashFile === '') {
            return;
        }
        $this->pushTrashFile($taskRunFile, 'extracted_subtitle', $originalTrashFile, $streamOrder, $track, $originalPath);
    }

    /**
     * Installs the rewritten video at `$tempFile`. A task that calls it itself, after a pipeline that
     * did not, passes in `$copiesBefore` how many copies the file had in the trash before that
     * pipeline began, so an install that leaves the video as it was takes back the copies of its
     * tracks, as the pipeline does for an install of its own.
     *
     * @return Result<mixed>
     */
    public function finalize(TaskRunFile $taskRunFile, SubtitleTrackCollection $tracks, string $tempFile, ?int $copiesBefore = null): Result
    {
        if ($copiesBefore !== null) {
            return $this->takingBackCopiesOfNoChange($taskRunFile, fn(): Result => $this->finalize($taskRunFile, $tracks, $tempFile), $copiesBefore);
        }

        // Trash the original, install the new version, rename sidecars and record the
        // transition on the item. All of it goes through the single install choke point.
        // getNewVersionPath() may stamp or bump a [CMvN] marker, and the recorded
        // FileReplacement carries the installed path, so the reconciler follows the rename
        // from the old file to the new one for mediainfo, StaleTargetResolver and chained
        // tasks.
        $installResult = $this->fileInstaller->installNewVersion($taskRunFile, $tempFile)
            ->log($this->resultHandler, __METHOD__);
        if ($installResult->isFailure()) {
            return $installResult;
        }

        $this->logger->verbose('Subtitle finalization is complete.');
        $this->logger->echo('');

        $this->cleanupTempFiles($taskRunFile, $tracks);

        return Result::success('Subtitle finalize complete.');
    }

    /**
     * Whether an extracted track is empty, from `$holdsNothing`, which says the text Tabularr read
     * from it holds nothing. A track the video says holds subtitle frames was not read when it gave
     * nothing, so it is a failure that names the track and leaves the video as it is, rather than
     * an empty track, because the read lost what the track holds. A track that says it holds none,
     * or says nothing about its frames, as a track of a video that is not MKV does, is empty.
     *
     * @param Result<bool> $holdsNothing
     * @return Result<bool>
     */
    private function trackIsEmpty(SubtitleTrack $track, Result $holdsNothing): Result
    {
        if ($holdsNothing->isFailure() || $holdsNothing->getValue() !== true) {
            return $holdsNothing;
        }
        $frames = $track->getNumberOfFrames();
        if (ctype_digit($frames) && (int) $frames > 0) {
            return Result::parsingFailure(sprintf(
                "Tabularr read nothing from the subtitle track, although the video says the track holds %s, so the video is left as it is.
Track %s",
                CountFormatter::withNoun((int) $frames, 'subtitle frame', 'subtitle frames'),
                $track->getStreamOrder() ?? $track->getId(),
            ), LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
        }

        return $holdsNothing;
    }

    /**
     * Extracts the tracks a pipeline may change, and only those, with the extractor for the
     * video's container. A container the rewrite cannot write is refused before anything is
     * extracted.
     *
     * @param callable(SubtitleTrack): bool $isCandidate
     * @return Result<SubtitleTrackCollection> A no-op when no track is a candidate.
     */
    private function extractCandidates(TaskRunFile $taskRunFile, SubtitleTrackCollection $tracks, callable $isCandidate): Result
    {
        if (!$this->trackRewriter->supports($taskRunFile->getExtension())) {
            return Result::invalidArgumentFailure(
                'Subtitle tracks can be rewritten only inside MKV, MP4, M4V, and MOV files: ' . LogText::path($taskRunFile->getRealPath()),
                LogLevel::Error,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $candidates = $tracks->filter($isCandidate);
        if ($candidates->isEmpty()) {
            return Result::noOp('No subtitle track matches the languages and formats to process.', LogLevel::Verbose);
        }

        $planned = $this->fileInstaller->planNewVersionPath($taskRunFile)
            ->log($this->resultHandler, __METHOD__);
        if ($planned->isFailure()) {
            return $planned;
        }

        $extractResult = strtolower($taskRunFile->getExtension()) === 'mkv'
            ? $this->subtitleExtractorMkvMerge->extractSubtitles($taskRunFile, $candidates)
            : $this->subtitleExtractorFfmpeg->extractSubtitles($taskRunFile, $candidates);
        $extractResult->log($this->resultHandler, __METHOD__);
        if ($extractResult->isFailure()) {
            return $extractResult;
        }

        return Result::successWithObject($candidates);
    }

    /**
     * Runs `$change`, which may keep copies of the video's subtitle tracks in the trash, and takes
     * those copies back, files and records both, when it leaves the video as it was: a failure, a
     * rewrite that finds nothing to change, or a throw. So the Trash page lists only copies of
     * changes that happened. The first `$copiesBefore` copies are an earlier step's and stay.
     *
     * A rewritten video that the caller installs or holds in Staged Files keeps its copies, and so
     * does a video that is no longer the one this step began with, because its install went partway.
     * The video is compared by its size and its modified time, which a move to a trash on another
     * drive and back keeps, while its number on the disk changes.
     *
     * A run that is stopped ends inside `$change`, so its copies are taken back by
     * {@see \App\Library\Files\OwedTrashRecordSettler}, from the stamp {@see trackCopyHint()} gives.
     *
     * @template T
     * @param \Closure(): Result<T> $change
     * @return Result<T>
     */
    private function takingBackCopiesOfNoChange(TaskRunFile $taskRunFile, \Closure $change, ?int $copiesBefore = null): Result
    {
        $copiesBefore ??= $taskRunFile->trashFileCount();
        $video = self::sizeAndTime($taskRunFile);
        $changed = false;
        try {
            $result = $change();
            $outcome = $result->isSuccess() ? $result->getValue() : null;
            $changed = $result->isSuccess() && match (true) {
                $outcome instanceof SubtitleConversionOutcome, $outcome instanceof EmbeddedFixOutcome, $outcome instanceof SubtitleTrimOutcome => $outcome->embeddedFile !== null,
                default => true,
            };

            return $result;
        } finally {
            if (!$changed && self::sizeAndTime($taskRunFile) === $video) {
                $taskRunFile->takeBackTrackCopies($copiesBefore, $this->trashPathProvider->takeBackCopy(...));
            }
        }
    }

    /** @return array{int, int}|null The size and the modified time of the video, or null when it is not there. */
    private static function sizeAndTime(TaskRunFile $taskRunFile): ?array
    {
        $stamp = FileStamp::ofWithoutEdges($taskRunFile->getRealPath());

        return $stamp === null ? null : [$stamp->size, $stamp->mtime];
    }

    /**
     * What the record of a copy of an extracted track says: its role, and the video as it is before
     * the run changes it, which tells a copy whose run was stopped before the change from one
     * whose change happened.
     */
    private static function trackCopyHint(TaskRunFile $taskRunFile, string $role): TrashRecordHint
    {
        return new TrashRecordHint(role: $role, videoBefore: FileStamp::of($taskRunFile->getRealPath()));
    }

    /**
     * Puts the changed tracks back into the video. A Matroska track is addressed by its
     * mkvmerge id and UID, and any other container's by its position among the subtitle
     * streams, which is how the two track factories number them.
     *
     * @param list<SubtitleTrack> $changedTracks
     * @return Result<string> The temp path of the rewritten video.
     */
    private function rewriteTracks(TaskRunFile $taskRunFile, array $changedTracks): Result
    {
        $isMkv = strtolower($taskRunFile->getExtension()) === 'mkv';
        $rewrites = array_map(
            static fn(SubtitleTrack $track): TrackRewrite => (
                $isMkv
                ? TrackRewrite::atStreamIndex($track->getId(), $track->getUid())
                : TrackRewrite::atSubtitleOrdinal($track->getId())
            )->withContent($track->getSubtitleFile()->getRealPath()),
            $changedTracks,
        );

        return $this->trackRewriter->rewrite($taskRunFile, $rewrites);
    }

    /**
     * The refusal of a dry run over a MOV that the rewrite would skip, because a track of it holds a
     * language QuickTime's table does not, asked before the dry run reports what a real run would
     * change, or null when the real run would write the file.
     *
     * @return Result<mixed>|null
     */
    private function dryRunRefusal(TaskRunFile $taskRunFile): ?Result
    {
        $checked = $this->trackRewriter->checkInADryRun($taskRunFile)->log($this->resultHandler, __METHOD__);

        return $checked->isFailure() ? $checked : null;
    }

    /**
     * @param TaskRunFile $taskRunFile
     * @param SubtitleTrackCollection $tracks
     */
    public function cleanupTempFiles(TaskRunFile $taskRunFile, SubtitleTrackCollection $tracks): void
    {
        $this->subtitleHelper->deleteTempFiles($taskRunFile, $tracks);
    }


    /**
     * Appends a trash file entry to the TaskRunFile's __trash_files accumulator, which
     * TaskRunHistory records in `task_trash_copies`.
     *
     * The absolute path is relativized to the trash root here, in one place, so no caller
     * has to remember which form the ledger takes. See
     * {@see \App\Library\Cleanup\TrashPathProvider::toTrashRelative()} for why it is the
     * relative path and not the basename.
     *
     * @param TaskRunFile $taskRunFile
     * @param string $role e.g. 'original', 'extracted_subtitle', 'cleaned_subtitle', 'converted_subtitle'
     * @param string $trashFilePath Absolute path of the trashed copy.
     * @param int|null $streamOrder Overall track index (stream_order); null for the main video file.
     * @param SubtitleTrack|null $track The embedded track the copy holds, which a restore names its file by.
     * @param string|null $originalPath The sidecar the copy holds the bytes of, for a sidecar the item is.
     */
    private function pushTrashFile(TaskRunFile $taskRunFile, string $role, string $trashFilePath, ?int $streamOrder = null, ?SubtitleTrack $track = null, ?string $originalPath = null): void
    {
        $trackInfo = $track === null ? null : new TrashCopyTrack($track->getLanguage(), $track->getExtension(), $track->isForced(), $track->isHearingImpaired(), $track->getTitle());
        $taskRunFile->addTrashFile($role, $this->trashPathProvider->toTrashRelative($trashFilePath), $streamOrder, $originalPath, $trackInfo);
    }
}
