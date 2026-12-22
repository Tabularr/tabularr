<?php

declare(strict_types=1);

namespace App\Web\Services\Files;

use App\Core\Logging\LogCategory;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Cues\CueListLoader;
use App\MediaProcessing\Subtitles\Extraction\SubtitleTrackText;
use App\Web\Presenters\Diff\CueDiff;
use App\Web\Presenters\Diff\SubtitleCompareDiff;

/**
 * The diff of two subtitle tracks: a track a run wrote and the track it was made from, which the
 * run kept beside it, as Add SRT Tracks from ASS or VTT Subtitles keeps the ASS track, or which the video the
 * run read holds at the same place, as Clean Embedded Subtitles replaced the track it cleaned.
 *
 * Each track is read out of the video by ffmpeg in its own format, so the Before shows the text
 * as its track holds it, tags and all, and the After as the new track holds it. The video is the
 * file its route names, found by {@see PlaybackSubjects}, so the compare reads no file a preview
 * could not.
 *
 * Both tracks are read on the clock the video's file holds and then moved to the clock the player
 * shows, by the same whole milliseconds {@see SubtitleTrackText::shiftMs()} gives. An ASS time holds
 * hundredths of a second, so an ASS track read on the player's clock of a video whose clock starts
 * at 599.979 seconds would say 2.52 where the SRT track made from it says 2.521, and the compare
 * would call every cue retimed.
 */
class SubtitleOutputCompareReader
{
    public function __construct(
        private readonly SubtitleTrackText $trackReader,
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
            if (!SubtitleTrackText::reads($format)) {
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

        return Result::successWithObject(SubtitleCompareDiff::build(
            $beforeCues->getValue()->earlierBy($this->trackReader->shiftMs($beforePath ?? $path)),
            $afterCues->getValue()->earlierBy($this->trackReader->shiftMs($path)),
        ));
    }

    /** @return Result<string> The text of subtitle track `$ordinal` of the video, in `$format`. */
    private function trackText(string $path, int $ordinal, string $format, string $side): Result
    {
        $read = $this->trackReader->read($path, $ordinal, $format, onFileClock: true);
        if ($read->isFailure()) {
            return Result::commandFailure('The ' . $side . ' track, subtitle ' . ($ordinal + 1) . ' of the video, could not be read.')
                ->withCause($read)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return $read;
    }
}
