<?php

declare(strict_types=1);

namespace App\Web\Services\Files;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Models\Result;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolPathResolver;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Cues\CueListLoader;
use App\Web\Presenters\Diff\CueDiff;
use App\Web\Presenters\Diff\SubtitleCompareDiff;

/**
 * The diff of two subtitle tracks: a track a run wrote and the track it was made from, which the
 * run kept beside it, as Add SRT Track from ASS or VTT keeps the ASS track, or which the video the
 * run read holds at the same place, as Clean Embedded Subtitles replaced the track it cleaned.
 *
 * Each track is read out of the video by ffmpeg in its own format, so the Before shows the text
 * as its track holds it, tags and all, and the After as the new track holds it. The video is the
 * file its route names, found by {@see PlaybackSubjects}, so the compare reads no file a preview
 * could not.
 */
class SubtitleOutputCompareReader
{
    /** The formats a Before track is read in, by the extension a run names it with. */
    private const array FORMATS = ['srt' => 'srt', 'ass' => 'ass', 'ssa' => 'ass', 'vtt' => 'webvtt'];

    public function __construct(
        private readonly CommandRunner     $commands,
        private readonly ToolPathResolver  $toolPaths,
        private readonly CueListLoader     $cueLoader,
        private readonly ResultHandler     $resultHandler,
    ) {}

    /**
     * The diff of subtitle track `$before`, read as `$beforeFormat`, and subtitle track `$after`,
     * read as `$afterFormat`, of the video at `$path`, each counted from 0 among the video's
     * subtitle tracks. With `$beforePath` the Before track is read out of that video instead, the
     * video a run read before it rewrote the track in its place.
     *
     * @return Result<CueDiff>
     */
    public function compare(string $path, int $before, string $beforeFormat, int $after, string $afterFormat = 'srt', ?string $beforePath = null): Result
    {
        $beforeFormat = strtolower($beforeFormat);
        $afterFormat = strtolower($afterFormat);
        foreach ([$beforeFormat, $afterFormat] as $format) {
            if (!isset(self::FORMATS[$format])) {
                return Result::invalidArgumentFailure('A subtitle track in the .' . $format . ' format cannot be compared.')
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }
        $beforeText = $this->trackText($beforePath ?? $path, $before, $beforeFormat, 'Before');
        if ($beforeText->isFailure()) {
            return $beforeText;
        }
        $afterText = $this->trackText($path, $after, $afterFormat, 'After');
        if ($afterText->isFailure()) {
            return $afterText;
        }
        $beforeCues = $this->cueLoader->fromText($beforeText->getValue(), $beforeFormat, 'before')->log($this->resultHandler, __METHOD__);
        if ($beforeCues->isFailure()) {
            return $beforeCues;
        }
        $afterCues = $this->cueLoader->fromText($afterText->getValue(), $afterFormat, 'after')->log($this->resultHandler, __METHOD__);
        if ($afterCues->isFailure()) {
            return $afterCues;
        }

        return Result::successWithObject(SubtitleCompareDiff::build($beforeCues->getValue(), $afterCues->getValue()));
    }

    /** @return Result<string> The text of subtitle track `$ordinal` of the video, in `$format`. */
    private function trackText(string $path, int $ordinal, string $format, string $side): Result
    {
        $command = $this->toolPaths->commandLine(ExternalTool::Ffmpeg)
            ->with('-nostdin', '-loglevel', 'error')
            ->with('-i', WindowsLongPath::forToolArgument($path))
            ->with('-map', '0:s:' . $ordinal)
            ->with('-f', self::FORMATS[$format], 'pipe:1');
        $ran = $this->commands->run($command, logDebug: false, maxOutputBytes: SettingsRegistry::EMBEDDED_SUBTITLE_STREAM_MAX_BYTES)->log($this->resultHandler, __METHOD__);
        if ($ran->isFailure()) {
            return Result::commandFailure('The ' . $side . ' track, subtitle ' . ($ordinal + 1) . ' of the video, could not be read.')
                ->withCause($ran)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithString($this->commands->stdout());
    }
}
