<?php

declare(strict_types=1);

namespace App\Core\Process;

use App\Core\ScriptTaskApi;
use App\Core\Utils\NameMark;

/**
 * The external binaries this app shells out to.
 *
 * The case value is the binary's canonical name. It is also the token used when nothing is
 * configured, so it resolves off `PATH`, and the middle of its settings key, which
 * {@see self::settingKey()} spells. The three stay in step: a case added here without its
 * `tools.*_path` row in {@see \App\Config\SettingsRegistry} makes the key unreadable, and
 * `ExternalToolSettingsTest` fails the build for that.
 *
 * Resolving a case to a command token belongs to {@see ToolPathResolver}. This enum names
 * the tools and recognizes them in a built command string.
 */
#[ScriptTaskApi('A task names the tools it runs.')]
enum ExternalTool: string
{
    case Ffmpeg      = 'ffmpeg';
    case Ffprobe     = 'ffprobe';
    case MediaInfo   = 'mediainfo';
    case MkvMerge    = 'mkvmerge';
    case MkvExtract  = 'mkvextract';
    case MkvPropEdit = 'mkvpropedit';
    case DoviTool    = 'dovi_tool';
    case Tesseract   = 'tesseract';
    case SherpaVad   = 'sherpa-onnx-vad';
    case SherpaLanguageId = 'sherpa-onnx-offline-language-identification';

    /**
     * The `store => file` settings key holding an absolute path for this tool.
     *
     * Each key is spelled out per case rather than assembled from `$this->value`, which
     * would be shorter and would make every one of these keys ungreppable.
     * `SettingsKeyOwnershipTest` scans `src/` for each registered key and reports the ones
     * nothing mentions, and a key that exists only as a concatenation reads to that gate, and
     * to a person searching the codebase, as a switch wired to nothing.
     */
    public function settingKey(): string
    {
        return match ($this) {
            self::Ffmpeg      => 'tools.ffmpeg_path',
            self::Ffprobe     => 'tools.ffprobe_path',
            self::MediaInfo   => 'tools.mediainfo_path',
            self::MkvMerge    => 'tools.mkvmerge_path',
            self::MkvExtract  => 'tools.mkvextract_path',
            self::MkvPropEdit => 'tools.mkvpropedit_path',
            self::DoviTool    => 'tools.dovi_tool_path',
            self::Tesseract   => 'tools.tesseract_path',
            self::SherpaVad   => 'tools.sherpa_onnx_vad_path',
            self::SherpaLanguageId => 'tools.sherpa_onnx_language_id_path',
        };
    }

    /**
     * Whether the tool is part of MKVToolNix, whose tools exit with 1 for a run that
     * completed with warnings and with 2 for an error.
     */
    public function isMkvToolNix(): bool
    {
        return match ($this) {
            self::MkvMerge, self::MkvExtract, self::MkvPropEdit => true,
            self::Ffmpeg, self::Ffprobe, self::MediaInfo, self::DoviTool, self::Tesseract, self::SherpaVad, self::SherpaLanguageId => false,
        };
    }

    /**
     * The tool's name as its own project spells it, so `FFmpeg` rather than `ffmpeg`.
     *
     * The display vocabulary lives on the enum rather than in the settings page, because the
     * health list names the same six tools and a second copy of this table drifts. The case
     * value stays the executable name, and this is the display one.
     */
    public function label(): string
    {
        return match ($this) {
            self::Ffmpeg      => 'FFmpeg',
            self::Ffprobe     => 'FFprobe',
            self::MediaInfo   => 'MediaInfo',
            self::MkvMerge    => 'mkvmerge',
            self::MkvExtract  => 'mkvextract',
            self::MkvPropEdit => 'mkvpropedit',
            self::DoviTool    => 'dovi_tool',
            self::Tesseract   => 'Tesseract',
            self::SherpaVad   => 'sherpa-onnx-vad',
            self::SherpaLanguageId => 'sherpa-onnx-offline-language-identification',
        };
    }

    /**
     * What stops working without this tool.
     *
     * It names the consequence rather than the category, because that is the question a
     * reader has. A category such as remuxing is true of four of these and says nothing
     * about which one is missing.
     */
    public function purpose(): string
    {
        return NameMark::fromStars(match ($this) {
            self::Ffmpeg      => 'Files are converted, remuxed, or encoded for web playback with HLS, and subtitles are burned in.',
            self::Ffprobe     => 'Streams and keyframes are inspected. Without it, web playback seeks to fixed steps instead of keyframes.',
            self::MediaInfo   => 'Every codec, track, and duration column comes from this primary metadata source.',
            self::MkvMerge    => 'MKV files are remuxed, and their tracks are edited to change which tracks are kept and in what order.',
            self::MkvExtract  => 'Subtitle and audio tracks are extracted from an MKV without re-encoding.',
            self::MkvPropEdit => 'MKV track flags, titles, and languages are edited in place without remuxing.',
            self::DoviTool    => 'Dolby Vision profile 7 videos are converted to profile 8.1.',
            self::Tesseract   => 'Image-based subtitles, such as those of a Blu-ray, are read as text.',
            self::SherpaVad   => 'The speech of an audio track is told apart from its music and effects, so the language of the track is heard from the speech alone.',
            self::SherpaLanguageId => 'The language an undetermined audio track speaks is heard, so *Set Languages of Undetermined Audio Tracks* can confirm it.',
        });
    }

    /** The official project download page for this executable. */
    public function downloadUrl(): string
    {
        return match ($this) {
            self::Ffmpeg, self::Ffprobe => 'https://ffmpeg.org/download.html',
            self::MediaInfo => 'https://mediaarea.net/en/MediaInfo/Download',
            self::MkvMerge, self::MkvExtract, self::MkvPropEdit => 'https://mkvtoolnix.download/downloads.html',
            self::DoviTool => 'https://github.com/quietvoid/dovi_tool/releases',
            self::Tesseract => 'https://tesseract-ocr.github.io/tessdoc/Installation.html',
            self::SherpaVad, self::SherpaLanguageId => 'https://github.com/k2-fsa/sherpa-onnx/releases',
        };
    }

    /** The project name shown on the shared download link. */
    public function downloadProjectLabel(): string
    {
        return match ($this) {
            self::Ffmpeg, self::Ffprobe => 'FFmpeg',
            self::MediaInfo => 'MediaInfo',
            self::MkvMerge, self::MkvExtract, self::MkvPropEdit => 'MKVToolNix',
            self::DoviTool => 'dovi_tool',
            self::Tesseract => 'Tesseract',
            self::SherpaVad, self::SherpaLanguageId => 'sherpa-onnx',
        };
    }

    /**
     * Which tool a built command invokes, or null when it invokes none of them.
     *
     * A `str_starts_with($command, 'mediainfo')` answer holds only while every command
     * begins with a bare binary name. Once a path is configured the command starts with
     * `/opt/bin/mediainfo`, or `"C:\Program Files\MediaInfo\mediainfo.exe"` on Windows, and
     * every such check turns false. One of those checks suppresses mediainfo's
     * multi-megabyte JSON from the debug log, and another is the only thing that turns
     * mkvmerge's invalid-UTF-8 warning into a failed Result.
     *
     * This reads the leading program token, honoring one level of shell quoting, and
     * asks {@see fromProgram()} about it. It looks at the first token alone, so a command
     * that front-runs the binary with a wrapper, such as `timeout 30 mediainfo`, reports the
     * wrapper, which is what will be executed.
     */
    public static function fromCommand(string $command): ?self
    {
        $token = self::leadingToken($command);
        if ($token === '') {
            return null;
        }

        return self::fromProgram($token);
    }

    /**
     * Which tool a raw program is by its file name, or null when it is none of them.
     *
     * It is the sibling of {@see fromCommand()} for an argv element, and splits nothing, because an
     * install folder may hold a space. The name may carry a version and an extension, such as
     * `ffmpeg-7.1` and `ffmpeg.sh`, and its words may be joined by an underscore, as `dovi_tool`
     * has, or by hyphens between words of two letters or more, as `sherpa-onnx-vad` has, so a version
     * such as `-n7.1` stays a version. A wrapper of any other name is known only by
     * the setting it came from, which {@see CommandLine::tool()} answers first.
     */
    public static function fromProgram(string $program): ?self
    {
        $base = preg_replace('#^.*[\\\\/]#s', '', trim($program)) ?? $program;
        if (preg_match('/^([a-z]+(?:_[a-z]+|(?:-[a-z]{2,}(?![0-9]))+)?)(?:[-_.]?[nv]?\d+(?:[._-]\d+)*)?(?:\.[a-z][a-z0-9]{0,3})?$/iD', $base, $match) !== 1) {
            return null;
        }

        return self::tryFrom(strtolower($match[1]));
    }

    /** The program part of a command line, with one surrounding quote pair unwrapped. */
    private static function leadingToken(string $command): string
    {
        $command = ltrim($command);
        if ($command === '') {
            return '';
        }

        $quote = $command[0];
        if ($quote === '"' || $quote === "'") {
            $end = strpos($command, $quote, 1);

            return $end === false ? substr($command, 1) : substr($command, 1, $end - 1);
        }

        $split = preg_split('/\s/', $command, 2);

        return $split === false ? $command : $split[0];
    }
}
