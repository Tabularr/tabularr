<?php

declare(strict_types=1);

namespace App\Web\Services\SubtitleManager;

use App\MediaProcessing\Subtitles\Embedding\Rewrite\ContainerFormat;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\Inventory\SubtitleSource;
use App\Tasks\SubtitleApply\SubtitleApplyGates;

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
    /** The containers Edit Tracks writes, matching its `include_extensions`. */
    private const array TRACK_EDIT_CONTAINERS = ['mkv', 'mp4', 'm4v'];

    /** The external extensions Clean Subtitle Files reads, matching its `include_extensions`. */
    private const array CLEAN_EXTERNAL_FORMATS = [SubtitleFormat::Srt, SubtitleFormat::Ass];

    private const array CLEAN_EMBEDDED_FORMATS = [SubtitleFormat::Srt, SubtitleFormat::Ass, SubtitleFormat::Ssa, SubtitleFormat::TimedText];

    private const array FIX_FORMATS = [SubtitleFormat::Srt, SubtitleFormat::TimedText];

    /** The external formats Retime Subtitle Files retimes, matching its `include_extensions`. */
    private const array SYNC_EXTERNAL_FORMATS = [SubtitleFormat::Srt, SubtitleFormat::WebVtt, SubtitleFormat::Ass, SubtitleFormat::Ssa];

    /** The external extensions Convert Subtitle Files reads, matching its `include_extensions`. */
    private const array CONVERT_EXTERNAL_FORMATS = [SubtitleFormat::Srt, SubtitleFormat::Ass, SubtitleFormat::WebVtt];

    private const array CONVERT_EMBEDDED_FORMATS = [SubtitleFormat::Ass, SubtitleFormat::Ssa, SubtitleFormat::WebVtt];

    /** The same sentence step 2 gives, from the gates the Apply asks. */
    public const string IMAGE_BASED = SubtitleApplyGates::IMAGE_BASED;

    public const string CONTAINER_NOT_REWRITABLE = 'Its video is not MKV or MP4, so its tracks cannot be rewritten.';

    public const string TRACK_EDIT_CONTAINER = SubtitleApplyGates::TRACK_EDIT_CONTAINER;

    public const string CLEAN_FORMAT = 'Clean reads SRT and ASS subtitles only.';

    public const string FIX_FORMAT = 'Fix reads SRT subtitles only.';

    public const string SYNC_FORMAT = 'Basic Sync reads SRT, WebVTT, ASS, and SSA files and SRT tracks only.';

    public const string SPEECH_SYNC_FORMAT = 'Sync to Speech reads SRT, WebVTT, ASS, and SSA files and SRT tracks only.';

    public const string CONVERT_EMBEDDED_SRT = 'An embedded SRT track has no other format to convert to.';

    public const string CONVERT_FORMAT = 'Convert reads SRT, ASS, and WebVTT files and ASS, SSA, and WebVTT tracks only.';

    public const string COVER_FORMAT = 'Cover reads SRT files only.';

    public const string EXTRACT_EXTERNAL = SubtitleApplyGates::EXTRACT_EXTERNAL;

    public const string EXTRACT_CONTAINER = SubtitleApplyGates::EXTRACT_CONTAINER;

    public const string EXTRACT_FORMAT = SubtitleApplyGates::EXTRACT_FORMAT;

    public const string EMBED_EMBEDDED = SubtitleApplyGates::EMBED_EMBEDDED;

    public const string EMBED_FORMAT = 'Embed reads SRT, ASS, SSA, WebVTT, PGS, and VobSub subtitles only.';

    public const string EMBED_CONTAINER = 'Its video is not MKV or MP4, so nothing can be embedded into it.';

    /** The embedded formats Extract writes to a file. */
    private const array EXTRACT_FORMATS = [SubtitleFormat::Srt, SubtitleFormat::Ass, SubtitleFormat::Ssa, SubtitleFormat::WebVtt, SubtitleFormat::Pgs, SubtitleFormat::VobSub];

    /** The external formats Embed Subtitles muxes, matching its `EMBEDDABLE_EXTS`. */
    private const array EMBED_FORMATS = [SubtitleFormat::Srt, SubtitleFormat::Ass, SubtitleFormat::Ssa, SubtitleFormat::WebVtt, SubtitleFormat::Pgs, SubtitleFormat::VobSub];

    /** The containers Embed Subtitles writes, matching its `include_extensions`. */
    private const array EMBED_CONTAINERS = ['mkv', 'mp4'];

    /**
     * Why `$action` cannot process `$source`, or an empty string when it can. A refused
     * write on the video's library outranks every other reason. `$videoPath` is the path of
     * the source's video, which an external source does not carry.
     */
    public function refusal(SubtitleAction $action, SubtitleSource $source, string $writeRefusal, string $videoPath = ''): string
    {
        if ($writeRefusal !== '') {
            return $writeRefusal;
        }

        return match ($action) {
            SubtitleAction::Label, SubtitleAction::Trash => $this->nameAndLanguage($source),
            SubtitleAction::Clean => $this->textAction($source, self::CLEAN_EXTERNAL_FORMATS, self::CLEAN_EMBEDDED_FORMATS, self::CLEAN_FORMAT),
            SubtitleAction::Fix => $this->textAction($source, self::FIX_FORMATS, self::FIX_FORMATS, self::FIX_FORMAT),
            SubtitleAction::Sync => $this->textAction($source, self::SYNC_EXTERNAL_FORMATS, self::FIX_FORMATS, self::SYNC_FORMAT),
            SubtitleAction::SpeechSync => $this->textAction($source, self::SYNC_EXTERNAL_FORMATS, self::FIX_FORMATS, self::SPEECH_SYNC_FORMAT),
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
    public function refusals(SubtitleSource $source, string $writeRefusal, string $videoPath = ''): array
    {
        $refusals = [];
        foreach (SubtitleAction::cases() as $action) {
            $refusals[$action->value] = $this->refusal($action, $source, $writeRefusal, $videoPath);
        }

        return $refusals;
    }

    /** Extract writes an embedded track of an MKV to a file, in a format it has a name for. */
    private function extract(SubtitleSource $source): string
    {
        return match (true) {
            $source->isExternal() => self::EXTRACT_EXTERNAL,
            self::videoExtension($source) !== 'mkv' => self::EXTRACT_CONTAINER,
            !in_array($source->format, self::EXTRACT_FORMATS, true) => self::EXTRACT_FORMAT,
            default => '',
        };
    }

    /** Embed muxes an external file of a format mkvmerge reads into an MKV or MP4 video. */
    private function embed(SubtitleSource $source, string $videoPath): string
    {
        return match (true) {
            !$source->isExternal() => self::EMBED_EMBEDDED,
            !in_array($source->format, self::EMBED_FORMATS, true) => self::EMBED_FORMAT,
            !in_array(strtolower(pathinfo($videoPath, PATHINFO_EXTENSION)), self::EMBED_CONTAINERS, true) => self::EMBED_CONTAINER,
            default => '',
        };
    }

    /** Name and language and Move to Trash take any external file, and a track through Edit Tracks. */
    private function nameAndLanguage(SubtitleSource $source): string
    {
        if ($source->isExternal()) {
            return '';
        }

        return in_array(self::videoExtension($source), self::TRACK_EDIT_CONTAINERS, true) ? '' : self::TRACK_EDIT_CONTAINER;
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

    private function convert(SubtitleSource $source): string
    {
        if (!$source->isExternal() && !$source->isImageBased()
            && in_array($source->format, [SubtitleFormat::Srt, SubtitleFormat::TimedText], true)) {
            return self::CONVERT_EMBEDDED_SRT;
        }

        return $this->textAction($source, self::CONVERT_EXTERNAL_FORMATS, self::CONVERT_EMBEDDED_FORMATS, self::CONVERT_FORMAT);
    }

    private static function videoExtension(SubtitleSource $source): string
    {
        return strtolower(pathinfo($source->path, PATHINFO_EXTENSION));
    }
}
