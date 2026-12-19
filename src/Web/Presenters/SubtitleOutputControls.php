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
 * out of the video as SRT text into the text preview. Compare is offered only for a track made
 * from text the video still holds beside it, and never for a track Tesseract read from pictures,
 * which has no text before it. Edit opens Edit Subtitles on the video once it is in the library.
 * A staged output is a copy Edit Subtitles does not open, so its Edit says so and does nothing.
 *
 * @phpstan-type Control array{name: string, viewUrl: string, compareUrl: string, editFileId: int, editRefusal: string}
 */
final class SubtitleOutputControls
{
    /** Why Edit does nothing for a track of a staged output. */
    public const string STAGED_EDIT_REFUSAL = 'Edit Subtitles opens this track once you accept the output, because it changes the video in the library and not the staged copy.';

    /**
     * The controls of each output, read from the staged output `$stagedIndex` of staged row
     * `$stagedId` while it waits, or else from library file `$videoFileId`. A row with neither has
     * no video to read, so it gets none.
     *
     * @param list<SubtitleOutput> $outputs
     * @return list<Control>
     */
    public static function for(array $outputs, int $stagedId, int $stagedIndex, int $videoFileId): array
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
            $controls[] = [
                'name' => $output->name,
                'viewUrl' => '/ui' . $base . '/embedded-subtitle?' . http_build_query(['track' => $output->track, 'format' => 'srt']),
                'compareUrl' => $output->hasBefore()
                    ? '/partials' . $base . '/subtitle-tracks/compare?' . http_build_query([
                        'before' => $output->before,
                        'before_format' => $output->beforeFormat,
                        'after' => $output->track,
                        'name' => $output->name,
                    ])
                    : '',
                'editFileId' => $staged ? 0 : $videoFileId,
                'editRefusal' => $staged ? self::STAGED_EDIT_REFUSAL : '',
            ];
        }

        return $controls;
    }
}
