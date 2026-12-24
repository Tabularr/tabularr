<?php

declare(strict_types=1);

namespace App\Web\Services\SubtitleManager;

use App\Core\Files\FileExtension;
use App\Core\Utils\NameMark;
use App\MediaProcessing\Formats\VideoContainers;
use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerFormat;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\Inventory\SubtitleSource;
use App\MediaProcessing\Subtitles\Inventory\VideoSubtitles;
use App\MediaProcessing\Subtitles\Inventory\WaitingSubtitleFile;
use App\MediaProcessing\Subtitles\Inventory\WaitingVideoTrack;
use App\Tasks\SubtitleApply\SubtitleApplyGates;
use App\Tasks\TrackEdit\TrackEditConversion;

/**
 * Whether each step 2 action can process a subtitle, from what the subtitle is alone.
 *
 * These are the rules that hold whatever options a run takes: an image has no text, a task
 * reads only some formats, and an embedded track changes only in a container the rewrite
 * service supports. A gate that depends on a run's options, such as Clean English subtitles
 * only, is decided in step 2 by {@see SubtitleApplyGates} with those options. An empty
 * string means the action applies.
 */
final class SubtitleActionRules
{
    private const array CLEAN_EMBEDDED_FORMATS = [SubtitleFormat::Srt, SubtitleFormat::Ass, SubtitleFormat::Ssa, SubtitleFormat::TimedText];

    private const array FIX_FORMATS = [SubtitleFormat::Srt, SubtitleFormat::TimedText];

    /** Fix Subtitle Files fixes a WebVTT file too, through an SRT copy of its cues, and a track only as SRT. */
    private const array FIX_FILE_FORMATS = [...self::FIX_FORMATS, SubtitleFormat::WebVtt];



    private const array CONVERT_EMBEDDED_FORMATS = [SubtitleFormat::Ass, SubtitleFormat::Ssa, SubtitleFormat::WebVtt];

    /** The same sentence step 2 gives, from the gates the Apply asks. */
    public const string IMAGE_BASED = SubtitleApplyGates::IMAGE_BASED;

    public const string CONTAINER_NOT_REWRITABLE = 'Its video is not MKV, MP4, M4V, or MOV, so its tracks cannot be rewritten.';

    public const string TRACK_EDIT_CONTAINER = SubtitleApplyGates::TRACK_EDIT_CONTAINER;

    public const string CLEAN_FORMAT = 'Clean reads SRT, ASS, and SSA subtitles only.';

    public const string FIX_FORMAT = 'Fix reads SRT and WebVTT files and SRT tracks only.';

    /** The same sentence step 2 gives, from the gates the Apply asks. */
    public const string EDIT_FORMAT = SubtitleApplyGates::EDIT_FORMAT;

    public const string EDIT_CONTAINER = 'Edit writes a track only into an MKV, MP4, M4V, or MOV video. Run ' . NameMark::OPEN . 'Convert to MKV' . NameMark::CLOSE . ' on this video, and then edit the track.';

    public const string EDIT_CONTAINER_NOT_CONVERTIBLE = 'Edit writes a track only into an MKV, MP4, M4V, or MOV video, and this video cannot be converted to MKV. Edit a subtitle file beside it instead.';

    public const string SYNC_FORMAT = NameMark::OPEN . 'Basic Sync' . NameMark::CLOSE . ' reads SRT, WebVTT, ASS, and SSA files and SRT tracks only.';

    public const string SPEECH_SYNC_FORMAT = NameMark::OPEN . 'Sync to Audio' . NameMark::CLOSE . ' reads SRT, WebVTT, ASS, and SSA files and SRT tracks only.';

    public const string CONVERT_EMBEDDED_SRT = 'An embedded SRT track has no other format to convert to.';

    public const string CONVERT_FORMAT = 'Convert reads SRT, ASS, SSA, and WebVTT files and ASS, SSA, and WebVTT tracks only.';

    public const string COVER_FORMAT = 'Cover reads SRT files only.';

    public const string EXTRACT_EXTERNAL = SubtitleApplyGates::EXTRACT_EXTERNAL;

    public const string EXTRACT_CONTAINER = SubtitleApplyGates::EXTRACT_CONTAINER;

    public const string EXTRACT_FORMAT = SubtitleApplyGates::EXTRACT_FORMAT;

    public const string EMBED_EMBEDDED = SubtitleApplyGates::EMBED_EMBEDDED;

    public const string EMBED_FORMAT = 'Embed reads SRT, ASS, SSA, WebVTT, PGS, and VobSub subtitles only.';

    public const string SPELLING_FORMAT = NameMark::OPEN . 'Spelling' . NameMark::CLOSE . ' reads SRT files and tracks only.';

    public const string SPELLING_NO_IMAGES = NameMark::OPEN . 'Spelling' . NameMark::CLOSE . ' shows the image of each cue over its text, and the video has no image-based subtitle track in the language of this subtitle.';

    public const string EMBED_CONTAINER = 'Its video is not MKV, MP4, or M4V, so nothing can be embedded into it.';



    /**
     * Why `$action` cannot process `$source`, or an empty string when it can. A refused
     * write on the video's library outranks every other reason. `$videoPath` is the path of
     * the source's video, which an external source does not carry, and `$video` the video with its
     * subtitles, which Spelling looks for the images in.
     */
    public function refusal(SubtitleAction $action, SubtitleSource $source, string $writeRefusal, string $videoPath = '', ?VideoSubtitles $video = null): string
    {
        if ($writeRefusal !== '') {
            return $writeRefusal;
        }
        if ($source->isWaiting() && !in_array($action, [SubtitleAction::Edit, SubtitleAction::Spelling], true)) {
            return $source->isWaitingTrack() ? NameMark::fromStars(WaitingVideoTrack::ONLY_EDIT) : WaitingSubtitleFile::ONLY_EDIT;
        }

        return match ($action) {
            SubtitleAction::Label, SubtitleAction::Trash => $this->nameAndLanguage($source),
            SubtitleAction::Clean => $this->textAction($source, self::formats(static fn(SubtitleFormat $format): bool => $format->canClean()), self::CLEAN_EMBEDDED_FORMATS, self::CLEAN_FORMAT),
            SubtitleAction::Fix => $this->textAction($source, self::FIX_FILE_FORMATS, self::FIX_FORMATS, self::FIX_FORMAT),
            SubtitleAction::Edit => self::edit($source),
            SubtitleAction::Spelling => self::spelling($source, $video),
            SubtitleAction::Sync => $this->textAction($source, self::formats(static fn(SubtitleFormat $format): bool => $format->canRetime()), self::FIX_FORMATS, self::SYNC_FORMAT),
            SubtitleAction::SpeechSync => $this->textAction($source, self::formats(static fn(SubtitleFormat $format): bool => $format->canRetime()), self::FIX_FORMATS, self::SPEECH_SYNC_FORMAT),
            SubtitleAction::Convert => $this->convert($source),
            SubtitleAction::Cover => $this->cover($source),
            SubtitleAction::Extract => $this->extract($source),
            SubtitleAction::Embed => $this->embed($source, $videoPath !== '' ? $videoPath : $source->path),
        };
    }

    /**
     * Every action's refusal for one source, keyed by the action's value.
     *
     * @return array<string, string>
     */
    public function refusals(SubtitleSource $source, string $writeRefusal, string $videoPath = '', ?VideoSubtitles $video = null): array
    {
        $refusals = [];
        foreach (SubtitleAction::cases() as $action) {
            $refusals[$action->value] = $this->refusal($action, $source, $writeRefusal, $videoPath, $video);
        }

        return $refusals;
    }

    /**
     * The format of the video the action converts to MKV for this source, such as `avi`, or an
     * empty string when the action leaves the container as it is. Edit Subtitles asks the person
     * before it opens the action for such a source. The refusals come first, so this is asked only
     * of a source the action can process.
     */
    public function conversion(SubtitleAction $action, SubtitleSource $source, string $videoPath = ''): string
    {
        $path = $videoPath !== '' ? $videoPath : $source->path;
        $container = strtolower(FileExtension::of($path));

        return match ($action) {
            SubtitleAction::Embed => $source->isExternal() && self::embedNeedsMkv($source->format, $container) ? $container : '',
            SubtitleAction::Label, SubtitleAction::Trash => !$source->isExternal() && TrackEditConversion::isUnsupportedVideo($path) ? $container : '',
            default => '',
        };
    }

    /**
     * Each action that converts the source's video, keyed by the action's value, with the
     * video's format.
     *
     * @return array<string, string>
     */
    public function conversions(SubtitleSource $source, string $videoPath = ''): array
    {
        $conversions = [];
        foreach (SubtitleAction::cases() as $action) {
            $container = $this->conversion($action, $source, $videoPath);
            if ($container !== '') {
                $conversions[$action->value] = $container;
            }
        }

        return $conversions;
    }

    /** Whether a video holds the subtitle only as an MKV: no container but MKV and MP4 takes one, and an MP4 takes text alone. */
    private static function embedNeedsMkv(SubtitleFormat $format, string $container): bool
    {
        return !VideoContainers::has(VideoContainers::EMBED_INTO, $container) || (VideoContainers::has(VideoContainers::MP4_FAMILY, $container) && !$format->canEmbedInMp4());
    }

    /**
     * Edit writes a text subtitle in its own format, beside a video or inside one whose container the
     * rewrite service supports. The refusal of another container says how to edit the track after all.
     */
    private static function edit(SubtitleSource $source): string
    {
        return match (true) {
            $source->isImageBased() => self::IMAGE_BASED,
            !$source->format->canEdit() => self::EDIT_FORMAT,
            !$source->isExternal() && ContainerFormat::fromExtension(self::videoExtension($source)) === null => TrackEditConversion::isConvertible($source->path)
                ? self::EDIT_CONTAINER
                : self::EDIT_CONTAINER_NOT_CONVERTIBLE,
            default => '',
        };
    }

    /**
     * Spelling saves as Edit does, so what Edit cannot write it cannot either, and it opens for a subtitle
     * whose video has an image-based track it can have been made from. Tesseract gives SRT alone.
     */
    public static function spelling(SubtitleSource $source, ?VideoSubtitles $video): string
    {
        return match (true) {
            self::edit($source) !== '' => self::edit($source),
            !in_array($source->format, [SubtitleFormat::Srt, SubtitleFormat::TimedText], true) => self::SPELLING_FORMAT,
            $video !== null && SubtitleCueImageFinder::candidates($video, $source) === [] => self::SPELLING_NO_IMAGES,
            default => '',
        };
    }

    /** Extract writes an embedded track of an MKV to a file, in a format it has a name for. */
    private function extract(SubtitleSource $source): string
    {
        return match (true) {
            $source->isExternal() => self::EXTRACT_EXTERNAL,
            !VideoContainers::has(VideoContainers::EXTRACT_FROM, self::videoExtension($source)) => self::EXTRACT_CONTAINER,
            !$source->format->canExtract() => self::EXTRACT_FORMAT,
            default => '',
        };
    }

    /** Embed muxes an external file of a format mkvmerge reads into an MKV or MP4 video, or into the MKV another video becomes. */
    private function embed(SubtitleSource $source, string $videoPath): string
    {
        return match (true) {
            !$source->isExternal() => self::EMBED_EMBEDDED,
            !$source->format->canEmbed() => self::EMBED_FORMAT,
            !VideoContainers::has(VideoContainers::EMBED_INTO, FileExtension::of($videoPath)) && !TrackEditConversion::isConvertible($videoPath) => self::EMBED_CONTAINER,
            default => '',
        };
    }

    /** Name and language and Move to Trash take any external file, and a track through Edit Tracks. */
    private function nameAndLanguage(SubtitleSource $source): string
    {
        if ($source->isExternal()) {
            return '';
        }

        return VideoContainers::has(VideoContainers::EDIT_TRACKS, self::videoExtension($source)) || TrackEditConversion::isUnsupportedVideo($source->path)
            ? '' : self::TRACK_EDIT_CONTAINER;
    }

    /**
     * @param list<SubtitleFormat> $externalFormats
     * @param list<SubtitleFormat> $embeddedFormats
     */
    private function textAction(SubtitleSource $source, array $externalFormats, array $embeddedFormats, string $formatRefusal): string
    {
        if ($source->isImageBased()) {
            return self::IMAGE_BASED;
        }
        if (!$source->isExternal() && ContainerFormat::fromExtension(self::videoExtension($source)) === null) {
            return self::CONTAINER_NOT_REWRITABLE;
        }
        $formats = $source->isExternal() ? $externalFormats : $embeddedFormats;

        return in_array($source->format, $formats, true) ? '' : $formatRefusal;
    }

    /** Cover writes a script beside an external SRT, and reads no track inside a video. */
    private function cover(SubtitleSource $source): string
    {
        return match (true) {
            $source->isImageBased() => self::IMAGE_BASED,
            !$source->isExternal() || $source->format !== SubtitleFormat::Srt => self::COVER_FORMAT,
            default => '',
        };
    }

    /**
     * The formats `$capable` holds for, which the capability methods of {@see SubtitleFormat} name.
     *
     * @param callable(SubtitleFormat): bool $capable
     * @return list<SubtitleFormat>
     */
    private static function formats(callable $capable): array
    {
        return array_values(array_filter(SubtitleFormat::cases(), $capable));
    }

    private function convert(SubtitleSource $source): string
    {
        if (!$source->isExternal() && !$source->isImageBased()
            && in_array($source->format, [SubtitleFormat::Srt, SubtitleFormat::TimedText], true)) {
            return self::CONVERT_EMBEDDED_SRT;
        }

        return $this->textAction($source, self::formats(static fn(SubtitleFormat $format): bool => $format->convertsTo() !== []), self::CONVERT_EMBEDDED_FORMATS, self::CONVERT_FORMAT);
    }

    private static function videoExtension(SubtitleSource $source): string
    {
        return strtolower(FileExtension::of($source->path));
    }
}
