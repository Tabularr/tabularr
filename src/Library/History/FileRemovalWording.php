<?php

declare(strict_types=1);

namespace App\Library\History;

use App\Config\Model\MediaKind;
use App\Core\Utils\EpisodeCode;
use App\Library\Files\DeleteReason;

/**
 * Says in words why a logical file left the library, as a list or a report shows it.
 *
 * The task label comes from the caller, because the task catalog sits above this layer. A
 * trashed file says whether the trash still holds its copy, which decides whether a person
 * can put it back.
 */
final class FileRemovalWording
{
    private function __construct() {}

    /**
     * Why a file of the history left, as {@see why()} says, and which of its episodes or tracks are
     * still missing where other files hold the rest, as "Gone from disk. Still missing: S01E02".
     */
    public static function whyOf(HistoryFile $file, string $taskLabel): string
    {
        if ($file->removal === null) {
            return '';
        }
        $missing = $file->title->kind === MediaKind::Music
            ? implode(', ', array_map(static fn(array $track): string => (($track[0] ?? 1) > 1 ? 'Disc ' . $track[0] . ' ' : '') . 'Track ' . $track[1], $file->missingEpisodes))
            : EpisodeCode::ofFile($file->missingEpisodes);

        return self::why($file->removal, $taskLabel) . ($missing === '' ? '' : '. Still missing: ' . $missing);
    }

    /** The reason as a short sentence-case phrase, naming the task when one did it. */
    public static function why(FileRemoval $removal, string $taskLabel): string
    {
        $by = $taskLabel === '' ? '' : ' by ' . $taskLabel;
        $why = match ($removal->reason) {
            DeleteReason::MISSING => 'Gone from disk',
            DeleteReason::TRASHED => 'Trashed' . $by,
            DeleteReason::FOLDER_TRASHED => 'Folder trashed' . $by,
            DeleteReason::LIBRARY_DELETED => 'The library was removed from Tabularr',
            DeleteReason::LIBRARY_PATH_DELETED => 'The library path was removed from Tabularr',
            DeleteReason::MOVED => 'Moved' . $by,
            DeleteReason::RENAMED => 'Renamed' . $by,
            DeleteReason::PROCESSED => 'Replaced' . $by,
            DeleteReason::CONSUMED => 'Split' . $by,
            DeleteReason::JOINED => 'Joined' . $by,
            DeleteReason::CHANGED => 'Changed on disk',
            DeleteReason::ROLLED_BACK => 'Rolled back',
            DeleteReason::DUPLICATE_LIVE_PATH => 'A duplicate record',
            DeleteReason::MEDIA_MANAGER_UPGRADED => 'Upgraded by the media manager',
            DeleteReason::UPLOAD_REPLACED => 'Replaced by an upload',
            DeleteReason::RESTORED_FROM_MISSING => 'Found again',
            default => $removal->reason,
        };

        return match ($removal->inTrash) {
            true => $why . ', still in the trash',
            false => $why . ', gone from the trash',
            null => $why,
        };
    }
}
