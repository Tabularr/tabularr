<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\Cast;
use App\Library\Files\TrashCopyRole;
use App\Library\Files\TrashCopyTrack;

/**
 * Names the track each backup copy of a run holds, for the "Files from this run" menu of the task
 * monitor, so the copies a run keeps of two subtitle tracks can be told apart.
 */
final class TrashCopyLabel
{
    /**
     * The track a copy holds, as "Track 3 · eng · SRT · Signs", with its number, its language,
     * the format of the copy, and its title, or "In trash" for a copy of no track.
     *
     * @param array<array-key, mixed> $copy One entry of a monitor row's `trash_copies`.
     * @param string $extension The copy's own extension, which says its format after a conversion.
     */
    public static function track(array $copy, string $extension): string
    {
        if (!is_numeric($copy['track'] ?? null)) {
            return 'In trash';
        }
        $info = TrashCopyTrack::fromJson(Cast::toString($copy['track_json'] ?? ''));
        $format = $extension !== '' ? $extension : ($info !== null ? $info->format : '');

        return implode(' · ', array_filter([
            'Track ' . Cast::toInt($copy['track']),
            $info !== null ? $info->language : '',
            strtoupper($format),
            $info !== null ? $info->title : '',
        ], static fn(string $part): bool => $part !== ''));
    }

    /**
     * The copies with one original for each track, its first, by id. A run that converts a track
     * and then cleans it keeps a copy of the track before each step, and the copy before the
     * cleaning holds what the Converted copy already shows. Copies of other roles, and copies of
     * no track, stay as they are.
     *
     * @param array<array-key, mixed> $copies A monitor row's `trash_copies`.
     * @return list<array<array-key, mixed>>
     */
    public static function firstOriginalPerTrack(array $copies): array
    {
        $copies = array_values(array_filter($copies, 'is_array'));
        usort($copies, static fn(array $a, array $b): int => Cast::toInt($a['id'] ?? 0) <=> Cast::toInt($b['id'] ?? 0));
        $originals = [TrashCopyRole::EXTRACTED_SUBTITLE, TrashCopyRole::ORIGINAL_SUBTITLE];
        $seen = [];
        $kept = [];
        foreach ($copies as $copy) {
            if (in_array($copy['role'] ?? null, $originals, true) && is_numeric($copy['track'] ?? null)) {
                $track = Cast::toInt($copy['track']);
                if (isset($seen[$track])) {
                    continue;
                }
                $seen[$track] = true;
            }
            $kept[] = $copy;
        }

        return $kept;
    }
}
