<?php

declare(strict_types=1);

namespace App\Tasks\User\Subtitles;

use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\MediaProcessing\Subtitles\Editing\EditedTrack;
use App\MediaProcessing\Subtitles\Editing\WrittenTracks;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\TaskSkip;

/**
 * The report of a video whose subtitle tracks took the cues a person edited, for Edit Embedded
 * Subtitles and Edit Subtitle Tracks in Staged Files. It counts the cues and the tracks, and the
 * cues that were shortened or joined because the video shows one cue at a time, with a detail that
 * says what became of them, and names each edited track that stays as it is with the reason.
 */
final class EditedTracksReport
{
    /** @param string $where What follows the tracks, as " of the copy that waits in *Staged Files*" does. */
    public static function of(WrittenTracks $written, bool $dryRun, string $where = ''): FileReport
    {
        $changed = array_filter([
            $written->shortened === 0 ? '' : CountFormatter::format($written->shortened) . ' shortened',
            $written->joined === 0 ? '' : CountFormatter::format($written->joined) . ' joined with another',
        ]);
        $report = FileReport::summary(NameMark::fromStars(
            ($dryRun ? 'Would write ' : 'Wrote ') . CountFormatter::withNoun($written->cues, 'cue as it was', 'cues as they were') . ' edited into '
            . CountFormatter::withNoun(count($written->rewrites), 'subtitle track', 'subtitle tracks') . $where
            . ($changed === [] ? '' : ', with ' . implode(' and ', $changed)),
        ));
        if ($written->shortened > 0) {
            $report = $report->withDetail(FileReportDetail::text('The video shows one cue at a time, so a cue that overlapped the next one ends where the next one starts.'));
        }
        if ($written->joined > 0) {
            $report = $report->withDetail(FileReportDetail::text('The video shows one cue at a time, so cues that started at the same time became one cue with the text of each.'));
        }

        foreach (self::tracksLeft($written) as $left) {
            $report = $report->withDetail(FileReportDetail::text($left));
        }

        return $report;
    }

    /** The reason a run wrote no track, with a line for each track a person edited. */
    public static function withTracksLeft(TaskSkip $skip, WrittenTracks $written): TaskSkip
    {
        foreach (self::tracksLeft($written) as $left) {
            $skip = $skip->withDetail(FileReportDetail::text($left));
        }

        return $skip;
    }

    /** @return list<string> one sentence for each edited track the run leaves as it is */
    private static function tracksLeft(WrittenTracks $written): array
    {
        return [
            ...array_map(
                static fn(EditedTrack $track): string => 'Subtitle ' . ($track->ordinal + 1) . ' stays as it is, because Tabularr cannot write cues in its format, ' . SubtitleFormat::fromExtension($track->format)->label() . '.',
                $written->unwritable,
            ),
            ...array_map(
                static fn(EditedTrack $track): string => 'Subtitle ' . ($track->ordinal + 1) . ' stays as it is, because it already holds the cues of the edit.',
                $written->same,
            ),
        ];
    }
}
