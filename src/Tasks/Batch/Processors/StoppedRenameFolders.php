<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Processors;

use App\Core\Files\PathAnswer;
use App\Core\Logging\LogText;
use App\Core\Process\WindowsLongPath;
use App\Library\Cleanup\TrashLocations;
use App\Library\Cleanup\TrashRootJudgment;
use App\Library\Rename\OwedRenameNote;

/**
 * Tells a folder of a stopped rename that is away with its disk or share from one that is gone for good,
 * because a file that waits in a folder that is away is still there and must not be given up.
 */
class StoppedRenameFolders
{
    public function __construct(private readonly TrashLocations $locations) {}

    /**
     * Why the files wait for one of the folders, as it reads after "because", or null when each of them is
     * there or gone for good. A folder is gone when the volume it was on when the run wrote the row
     * answers without it, or when a folder beside it is there, as Sonarr removes a season folder it emptied.
     *
     * A folder that is there on another volume is the empty place of a share that is not connected, or one
     * of the same name that a person made there, unless one of the files is in it: a library that moved to
     * a new disk holds them, and a Mac numbers a share afresh each time it is connected.
     *
     * @param list<string> $folders
     * @param list<string> $paths The paths the files of the rename can have.
     */
    public function whyAway(array $folders, OwedRenameNote $note, array $paths): ?string
    {
        $missing = [];
        $there = [];
        foreach (array_unique($folders) as $folder) {
            if ($this->locations->answerOf($folder) !== PathAnswer::Answered) {
                return 'the folder ' . LogText::path($folder) . ' does not answer';
            }
            $state = $this->locations->stateOfFolder($folder, $note->volumes[$folder] ?? '');
            if ($state === TrashRootJudgment::PRESENT || ($state === TrashRootJudgment::ELSEWHERE && self::holdsOneOf($folder, $paths))) {
                $there[dirname($folder)] = true;
            } elseif ($state === TrashRootJudgment::ELSEWHERE) {
                return 'the folder ' . LogText::path($folder) . ' is on another disk than before and holds none of the files';
            } else {
                $missing[] = $folder;
            }
        }
        $away = array_find($missing, fn(string $folder): bool => !isset($there[dirname($folder)])
            && $this->locations->stateOfFolder($folder, $note->volumes[$folder] ?? '') !== TrashRootJudgment::GONE);

        return $away === null ? null : 'the folder ' . LogText::path($away) . ' is not there now';
    }

    /** @param list<string> $paths */
    private static function holdsOneOf(string $folder, array $paths): bool
    {
        return array_any($paths, static fn(string $path): bool => str_starts_with($path, rtrim($folder, '/') . '/') && file_exists(WindowsLongPath::forPhp($path)));
    }

    /**
     * Whether none of the folders is there.
     *
     * @param list<string> $folders
     */
    public static function areGone(array $folders): bool
    {
        return !array_any($folders, static fn(string $folder): bool => is_dir(WindowsLongPath::forPhp($folder)));
    }
}
