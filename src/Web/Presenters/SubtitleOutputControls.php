<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Tasks\Batch\Results\SubtitleOutput;

/**
 * The View, Compare, and Edit controls of each subtitle track a run wrote into a video, which
 * the task monitor's Files menu and a Staged Files row both draw from the run's report.
 *
 * A row offers them because its report names subtitle outputs, whichever task wrote them, so a
 * new task that names its outputs gets the controls without a list to join. View reads the track
 * out of the video in its own format into the text preview. Compare is offered only for a track
 * made from text that can still be read, beside it in the same video or at its own place in the
 * video the run read, and never for a track Tesseract read from pictures, which has no text
 * before it. Edit opens Edit Subtitles on the video once it is in the library.
 * A staged output is a copy Edit Subtitles does not open, so its Edit says so and does nothing.
 *
 * @phpstan-type Control array{name: string, format: string, viewUrl: string, compareUrl: string, editFileId: int, editRefusal: string}
 */
final class SubtitleOutputControls
{
    /** Why Edit does nothing for a track of a staged output. */
    public const string STAGED_EDIT_REFUSAL = 'This track can be edited once you accept the output, because editing changes the video in the library and not the staged copy.';

    /**
     * The controls of each output, read from the staged output `$stagedIndex` of staged row
     * `$stagedId` while it waits, or else from library file `$videoFileId`. A row with neither has
     * no video to read, so it gets none. `$sourceFileId` is the library file of the video the run
     * read, while it can still be read: the library's own video while the output waits, or the
     * original's copy in the trash. A track the run rewrote in its place has its text before
     * there, so it offers Compare only while that file is given.
     *
     * @param list<SubtitleOutput> $outputs
     * @return list<Control>
     */
    public static function for(array $outputs, int $stagedId, int $stagedIndex, int $videoFileId, int $sourceFileId = 0): array
    {
        $base = match (true) {
            $stagedId > 0 && $stagedIndex >= 0 => '/staged/' . $stagedId . '/outputs/' . $stagedIndex,
            $videoFileId > 0 => '/files/' . $videoFileId,
            default => '',
        };
        if ($base === '') {
            return [];
        }
        $staged = $stagedId > 0;
        $controls = [];
        foreach ($outputs as $output) {
            $compares = $output->hasBefore() && (!$output->beforeInSource || $sourceFileId > 0);
            $controls[] = [
                'name' => $output->name,
                'format' => $output->format,
                'viewUrl' => '/ui' . $base . '/embedded-subtitle?' . http_build_query(['track' => $output->track, 'format' => $output->format]),
                'compareUrl' => $compares
                    ? '/partials' . $base . '/subtitle-tracks/compare?' . http_build_query([
                        'before' => $output->before,
                        'before_format' => $output->beforeFormat,
                        'after' => $output->track,
                        'name' => $output->name,
                    ] + ($output->format !== 'srt' ? ['after_format' => $output->format] : [])
                      + ($output->beforeInSource ? ['before_file' => $sourceFileId] : []))
                    : '',
                'editFileId' => $staged ? 0 : $videoFileId,
                'editRefusal' => $staged ? self::STAGED_EDIT_REFUSAL : '',
            ];
        }

        return $controls;
    }
}
