<?php

declare(strict_types=1);

namespace App\Tasks\TrackRemoval;

use App\Core\Utils\LanguageUtils;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoText;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Contracts\StagedAdjustmentKind;
use App\Tasks\Execution\ItemsAdjustment;
use App\Tasks\Plans\ChosenItemsEntry;
use App\Tasks\Plans\TaskPlanRegistry;

/**
 * The tracks of a file a person chose to keep in Keep Tracks on its staged output, the Choose
 * Items adjustment every track removal declares, and the items that adjustment opens on.
 *
 * A track is named by its stream order, `stream:3`, which MediaInfo and the writer both read, so
 * the run again finds the same track whatever its language tag or title says. A track a person
 * kept stays in the file even when the run's options would remove it, and the report says so.
 */
final class ChosenTracks
{
    /** The ID Keep Tracks names a track by. */
    public static function id(MediaInfoAudio|MediaInfoText $track): string
    {
        return 'stream:' . ($track->streamOrder ?? -1);
    }

    /** Whether the person chose to keep `$track` of the file at `$path` in the run's plan. */
    public static function kept(TaskPlanRegistry $plans, string $path, MediaInfoAudio|MediaInfoText $track): bool
    {
        $entry = $plans->entryForPath($path);

        return $entry instanceof ChosenItemsEntry && $entry->keeps(self::id($track));
    }

    /**
     * The report of a run that removed `$removed`, with a row for the tracks the person kept and
     * what Keep Tracks opens on, each removed track named as Keep Tracks lists it.
     *
     * @param list<MediaInfoAudio|MediaInfoText> $removed
     * @param list<string> $becauses
     * @param list<MediaInfoAudio|MediaInfoText> $keptByPerson
     */
    public static function reportOf(LanguageUtils $languageUtils, FileReport $report, array $removed, array $becauses, array $keptByPerson): FileReport
    {
        if ($keptByPerson !== []) {
            $report = $report->withDetail(TrackRemovalReport::keptByPerson($languageUtils, $keptByPerson));
        }
        $kept = [];
        foreach ($keptByPerson as $track) {
            $kept[self::id($track)] = TrackRemovalReport::trackName($languageUtils, $track);
        }
        $names = array_map(static fn(MediaInfoAudio|MediaInfoText $track): string => TrackRemovalReport::trackName($languageUtils, $track), $removed);

        return $report->withAdjustment([...self::adjustment($removed, $names, $becauses, $kept), ItemsAdjustment::FORMATS => TrackRemovalReport::formats([...$removed, ...$keptByPerson])]);
    }

    /**
     * What Keep Tracks opens on: each track the run removed, by its name, with why it was removed,
     * and none of them kept, because that is what the run did.
     *
     * The tracks a person kept on an earlier Apply follow, kept, so the next Apply can remove
     * them again.
     *
     * @param list<MediaInfoAudio|MediaInfoText> $removed
     * @param list<string> $names the name of each track as the run's report gives it
     * @param list<string> $becauses why the run removed each track, a clause that follows "because"
     * @param array<string, string> $keptByPerson the name of each track the person kept, by its ID
     * @return array<string, mixed>
     */
    public static function adjustment(array $removed, array $names, array $becauses, array $keptByPerson = []): array
    {
        $items = [];
        foreach ($removed as $index => $track) {
            $because = trim($becauses[$index] ?? '');
            $items[] = [
                'id' => self::id($track),
                'label' => $names[$index] ?? '',
                'detail' => $because === '' ? 'Removed by the run' : 'Removed because ' . $because,
                'kept' => false,
            ];
        }

        foreach ($keptByPerson as $id => $name) {
            $items[] = ['id' => $id, 'label' => $name, 'detail' => 'Kept because you chose to keep it', 'kept' => true];
        }

        return ['kind' => StagedAdjustmentKind::ChooseItems->value, 'items' => $items, ItemsAdjustment::KEEPING_ALL_IS_ORIGINAL => true];
    }
}
