<?php

declare(strict_types=1);

namespace App\Tasks\User\Subtitles;

use App\Core\Models\Result;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Formats\VideoContainers;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageTagChecker;
use App\MediaProcessing\Subtitles\Extraction\PictureSubtitleExtractor;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\Metadata\ContainerSubtitleTracks;
use App\MediaProcessing\Subtitles\Metadata\SubtitleTrackProvider;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;
use App\Tools\Provisioning\OcrModel;
use App\Tools\Provisioning\OcrModelCatalog;
use App\Tools\Provisioning\OcrModels;
use App\Tools\Provisioning\OcrModelSet;

/**
 * What Add SRT Tracks from Image-Based Subtitles reads of a video before it reads any picture: the
 * video's subtitle tracks, its image-based ones, a Blu-ray's PGS, a DVD's VobSub, and a television
 * recording's DVB, and for each track the Tesseract model it is read with, or an
 * {@see ImageBasedTrackGap} that says why it cannot be read. The task names each gap with a skip
 * reason of its own, and it reads the pictures through {@see PictureSubtitleExtractor} and
 * {@see \App\MediaProcessing\Subtitles\Ocr\PictureSubtitleOcr}, as Add SRT Files from Image-Based
 * Subtitles does.
 */
class ImageBasedTrackReader
{
    /**
     * The MPEG program streams, a DVD's VOB files and their kin, which hold neither a track's
     * language nor a VobSub track's colors, because a DVD keeps both in its IFO files. A track whose
     * IFO file is beside its VOB carries both as its DVD stream and is read.
     *
     * @var list<string>
     */
    private const array PROGRAM_STREAMS = ['vob', 'mpg', 'mpeg'];

    public function __construct(
        private readonly MkvMergeProvider $mkvMergeProvider,
        private readonly SubtitleTrackProvider $subtitleTrackProvider,
        private readonly ContainerSubtitleTracks $containerTracks,
        private readonly OcrModelCatalog $modelCatalog,
        private readonly OcrModels $models,
        private readonly LanguageUtils $languageUtils,
        private readonly LanguageMatcher $languageMatcher,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * The video's subtitle tracks: an MKV's as mkvmerge reads them, and any other video's as
     * {@see ContainerSubtitleTracks} reads them with its DVB tracks, numbered as FFmpeg extracts them.
     *
     * @return Result<SubtitleTrackCollection>
     */
    public function tracks(TaskRunFile $taskRunFile): Result
    {
        if (strtolower($taskRunFile->getExtension()) !== 'mkv') {
            return $this->containerTracks->read($taskRunFile, withDvb: true)->log($this->resultHandler, __METHOD__);
        }
        $metadata = $this->mkvMergeProvider->getMetadataResult($taskRunFile)->log($this->resultHandler, __METHOD__);
        if ($metadata->isFailure()) {
            // A tool that cannot run is named in this failure's causes, which the file's report reads.
            return Result::commandFailure(MkvMergeProvider::READ_FAILED)->withCause($metadata);
        }
        /** @var array{tracks: array<int, array{type: string, id: int, properties: array<string, bool|int|string>}>} $data */
        $data = $metadata->getValue();
        return $this->subtitleTrackProvider->getTrackCollection($taskRunFile->getRealPath(), $data)->log($this->resultHandler, __METHOD__);
    }

    /** The image-based tracks of a video, a PGS, a VobSub, or a DVB track. */
    public static function imageBased(SubtitleTrackCollection $tracks): SubtitleTrackCollection
    {
        return $tracks->filter(static fn(SubtitleTrack $track): bool => in_array(SubtitleFormat::fromExtension($track->getExtension()), [SubtitleFormat::Pgs, SubtitleFormat::VobSub], true)
            || PictureSubtitleExtractor::isDvb($track));
    }

    /**
     * The model a track is read with, or why it is not read: a VobSub track of a VOB or an MPG
     * file, a track tagged undetermined, a language `$chosen` leaves out, a language with no model,
     * or a model that is not installed.
     *
     * @param list<string> $chosen The languages to read, every language with a model when empty.
     * @param string $languagesOption The name of the option `$chosen` comes from, which a left-out
     *                                track's line names.
     */
    public function modelFor(TaskRunFile $taskRunFile, SubtitleTrack $track, array $chosen, string $languagesOption): OcrModel|ImageBasedTrackGap
    {
        $name = self::trackName($track);
        $extension = strtolower($taskRunFile->getExtension());
        if ($track->getDvdStream() === null && in_array($extension, self::PROGRAM_STREAMS, true) && SubtitleFormat::fromExtension($track->getExtension()) === SubtitleFormat::VobSub) {
            return new ImageBasedTrackGap(
                ImageBasedTrackGapKind::ProgramStream,
                $name . ' is a VobSub track of ' . (str_starts_with($extension, 'm') ? 'an ' : 'a ') . strtoupper($extension) . ' file, which holds neither the language of the track nor its colors, so Tabularr cannot read it.',
                $track->getDvdGap(),
                container: strtoupper($extension),
            );
        }
        if (LanguageTagChecker::isUntagged($track->getLanguageTag())) {
            // Set Languages reads only the containers Edit Tracks edits, and Convert to MKV
            // makes any other video one of them, keeping its PGS and DVB tracks.
            return new ImageBasedTrackGap(
                ImageBasedTrackGapKind::Undetermined,
                $name . ' is tagged undetermined, so Tabularr does not know which language to read it in.',
                NameMark::fromStars('*Set Languages of Undetermined Subtitle Tracks* reads the language of a track tagged undetermined'
                    . (in_array($extension, VideoContainers::EDIT_TRACKS, true) ? '.' : ' once *Convert to MKV* has made the video an MKV file.')),
            );
        }
        $code = $this->languageCode($track);
        $language = $code === '' ? $track->getLanguageTag() : $this->languageUtils->displayName($code);
        if ($chosen !== [] && !$this->languageMatcher->matches($code, $chosen)) {
            return new ImageBasedTrackGap(ImageBasedTrackGapKind::LeftOut, $name . ' is in ' . $language . ', which ' . NameMark::of($languagesOption) . ' leaves out.');
        }
        $model = $this->modelCatalog->forLanguage($code);
        if ($model === null) {
            return new ImageBasedTrackGap(ImageBasedTrackGapKind::NoModel, $name . ' is in ' . $language . ', which Tabularr has no model to read.', language: $language);
        }
        if (!$this->models->isInstalled($model)) {
            return new ImageBasedTrackGap(
                ImageBasedTrackGapKind::ModelNotInstalled,
                $name . ' is in ' . $model->language . ', whose model is not installed.',
                ($this->modelCatalog->setOf($model->code) ?? OcrModelSet::English)->installStep(),
                $model->language,
            );
        }

        return $model;
    }

    /** The track's language as a two-letter code, such as en, or empty when it has none. */
    public function languageCode(SubtitleTrack $track): string
    {
        return strtolower($this->languageUtils->normalizeToIso2($track->getLanguageTag()) ?? '');
    }

    /** The track as a report names it, "Subtitle 2" for the video's second subtitle track. */
    public static function trackName(SubtitleTrack $track): string
    {
        return 'Subtitle ' . (($track->getSourceKindOrder() ?? $track->getId()) + 1);
    }
}
