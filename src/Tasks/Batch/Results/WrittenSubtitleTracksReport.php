<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Results;

use App\MediaProcessing\Subtitles\Embedding\WrittenSubtitleTrack;

/**
 * The report of a file with the subtitle tracks the run wrote into its video, which the task
 * monitor and Staged Files offer to view, to compare, and to edit.
 *
 * The muxes of a run record each track they wrote on the run's file, so every task that writes
 * subtitle tracks through them reports its tracks without naming them itself. Only a changed
 * file lists them, because a file the run left or failed does not hold what a mux wrote.
 */
final class WrittenSubtitleTracksReport
{
    private function __construct() {}

    /** @param list<WrittenSubtitleTrack> $tracks */
    public static function annotate(ProcessOutcome $outcome, array $tracks): ProcessOutcome
    {
        if ($tracks === [] || !$outcome->changed || $outcome->report === null) {
            return $outcome;
        }

        return $outcome->withReport($outcome->report->withSubtitleOutputs(array_map(
            static fn(WrittenSubtitleTrack $track): SubtitleOutput => new SubtitleOutput(
                $track->ordinal,
                SubtitleOutputName::of($track->ordinal, $track->title),
                $track->before,
                $track->beforeFormat,
                $track->format === '' ? 'srt' : $track->format,
                $track->beforeInSource,
            ),
            $tracks,
        )));
    }
}
