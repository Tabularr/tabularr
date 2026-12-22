<?php

declare(strict_types=1);

namespace App\Tools\Provisioning;

use App\Core\Process\ExternalTool;
use App\Core\Utils\NameMark;

/**
 * An upstream distribution the app can install, as distinct from a binary it runs.
 *
 * {@see ExternalTool} names the executables the app shells out to, and they arrive in fewer
 * downloads. A user installs FFmpeg and gets two binaries, and MKVToolNix delivers three at
 * once. Progress, buttons and checkboxes are all per package, so a surface that iterated
 * `ExternalTool` would offer a download per program and report two of them missing after a
 * successful FFmpeg install.
 *
 * Three packages are the media tools every install needs, which {@see self::mediaTools()}
 * lists. dovi_tool is needed only by the Dolby Vision tasks, the speech language model only by
 * Set Languages of Undetermined Audio Tracks, and Tesseract only by the tasks that read picture
 * subtitles, so a machine without any of them is not short of anything, and each is installed
 * only when a person installs it. Tesseract's program comes from the system on every platform,
 * and Tabularr downloads only its language models, which {@see OcrModelSet} names.
 *
 * The case value is the managed directory name under `<data root>/tools/`, so it must stay
 * filesystem-safe and stable. Renaming one strands an installed copy where nothing looks
 * for it, and the next launch reports the tool missing on a machine that has it.
 * {@see \Tests\Unit\Tools\Provisioning\ToolCatalogIntegrityTest} asserts every
 * {@see ExternalTool} maps to exactly one case.
 */
enum ToolPackage: string
{
    case Ffmpeg     = 'ffmpeg';
    case MediaInfo  = 'mediainfo';
    case MkvToolNix = 'mkvtoolnix';
    case DoviTool   = 'dovi_tool';
    case SpeechLanguageModel = 'speech_language_model';
    case Tesseract  = 'tesseract';

    /** The project's own name for itself, for buttons, checkboxes and log lines. */
    public function label(): string
    {
        return match ($this) {
            self::Ffmpeg     => 'FFmpeg',
            self::MediaInfo  => 'MediaInfo',
            self::MkvToolNix => 'MKVToolNix',
            self::DoviTool   => 'dovi_tool',
            self::SpeechLanguageModel => 'Speech Language Model',
            self::Tesseract  => 'Tesseract',
        };
    }

    /**
     * What a package that is not one of the media tools is for, which its row on Settings, Media
     * Tools says while it is not installed, or an empty string for a media tool. The task it names
     * is carried in a {@see NameMark}, which the row draws in semibold.
     */
    public function optionalPurpose(): string
    {
        return NameMark::fromStars(match ($this) {
            self::Ffmpeg, self::MediaInfo, self::MkvToolNix => '',
            self::DoviTool   => 'Optional. *Convert Dolby Vision Profile 7 to 8.1* needs it.',
            self::SpeechLanguageModel => 'Optional. *Set Languages of Undetermined Audio Tracks* uses it to hear which language a track speaks.',
            self::Tesseract  => 'Optional. The four tasks that read image-based subtitles as text need it, such as *Add SRT Files from Image-Based Subtitles*.',
        });
    }

    /**
     * Whether this is one of the three media tools every install needs, which a missing copy
     * is a warning for and the system's package manager provides on Linux and macOS.
     */
    public function isMediaTool(): bool
    {
        return $this->optionalPurpose() === '';
    }

    /**
     * The three media tools, the set the Windows installer's checkboxes and the package
     * manager commands cover.
     *
     * @return list<self>
     */
    public static function mediaTools(): array
    {
        return array_values(array_filter(self::cases(), static fn(self $package): bool => $package->isMediaTool()));
    }

    /**
     * The executables this one download provides.
     *
     * Spelled out rather than derived from {@see forTool()}, so the mapping is
     * stated once in each direction and a test can prove the two agree. Deriving one from
     * the other would make them agree by construction.
     *
     * @return non-empty-list<ExternalTool>
     */
    public function tools(): array
    {
        return match ($this) {
            self::Ffmpeg     => [ExternalTool::Ffmpeg, ExternalTool::Ffprobe],
            self::MediaInfo  => [ExternalTool::MediaInfo],
            self::MkvToolNix => [ExternalTool::MkvMerge, ExternalTool::MkvExtract, ExternalTool::MkvPropEdit],
            self::DoviTool   => [ExternalTool::DoviTool],
            self::SpeechLanguageModel => [ExternalTool::SherpaVad, ExternalTool::SherpaLanguageId],
            self::Tesseract  => [ExternalTool::Tesseract],
        };
    }

    /**
     * The package that ships a given executable.
     *
     * The inverse of {@see self::tools()}. It lives here rather than as
     * `ExternalTool::package()` because `App\Core` is the foundation every domain builds on,
     * and a method there returning an `App\Tools\…` type would point the dependency
     * backwards and make Core unusable without Tools. Searching the cases is free at this
     * size and keeps {@see self::tools()} the single stated mapping.
     *
     * Null means no package ships the tool. `ToolCatalogIntegrityTest` proves every
     * {@see ExternalTool} case is covered, so a newly added tool fails the build rather than
     * going missing from every install surface. It is nullable rather than throwing because
     * errors in this codebase are values, and because none is the honest answer for a tool
     * the app does not distribute.
     */
    public static function forTool(ExternalTool $tool): ?self
    {
        foreach (self::cases() as $package) {
            if (in_array($tool, $package->tools(), true)) {
                return $package;
            }
        }

        return null;
    }

    /** The upstream project page, for the "or install it yourself" link. */
    public function homepageUrl(): string
    {
        return match ($this) {
            self::Ffmpeg     => 'https://ffmpeg.org/download.html',
            self::MediaInfo  => 'https://mediaarea.net/en/MediaInfo/Download',
            self::MkvToolNix => 'https://mkvtoolnix.download/downloads.html',
            self::DoviTool   => 'https://github.com/quietvoid/dovi_tool',
            self::SpeechLanguageModel => 'https://github.com/k2-fsa/sherpa-onnx',
            self::Tesseract  => 'https://github.com/tesseract-ocr/tesseract',
        };
    }
}
