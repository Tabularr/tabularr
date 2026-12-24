<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Processors;

use App\Core\Files\PathAnswer;
use App\Core\Logging\LogText;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\PathNormalizer;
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

    /**
     * Why the files of a stopped run's list wait, as it reads after "because", or null when none of them
     * waits. A file waits while the library or work folder it is in does not answer or is not there, as on
     * a disk or share that is not connected. A folder that is not there in a library folder that is there
     * is gone, as a title folder that was renamed is, so its files do not wait for it.
     *
     * A library folder that is there on another volume than the run's record kept for it, see
     * {@see libraryFolders()}, is the empty mount point of a share that is not connected, unless one of the
     * run's files is in it, as on a library that moved to a new disk.
     *
     * @param list<string> $folders
     * @param list<string> $paths The paths the files of the run can have, before and after their renames.
     */
    public function whyLibraryAway(array $folders, OwedRenameNote $note, array $paths): ?string
    {
        $configured = $this->configured();
        $roots = [];
        foreach (array_unique($folders) as $folder) {
            $within = array_filter($configured, static fn(string $root): bool => $folder === $root || str_starts_with($folder, $root . '/'));
            usort($within, static fn(string $one, string $other): int => strlen($other) <=> strlen($one));
            $roots[$within[0] ?? $folder] = $within !== [];
        }
        foreach ($roots as $root => $isConfigured) {
            $root = (string) $root;
            if ($this->locations->answerOf($root) !== PathAnswer::Answered) {
                return 'the folder ' . LogText::path($root) . ' does not answer';
            }
            if (!$isConfigured) {
                continue;
            }
            if (!is_dir(WindowsLongPath::forPhp($root))) {
                return 'the folder ' . LogText::path($root) . ' is not there now';
            }
            if ($this->locations->stateOfFolder($root, $note->volumes[$root] ?? '') === TrashRootJudgment::ELSEWHERE && !self::holdsOneOf($root, $paths)) {
                return 'the folder ' . LogText::path($root) . ' is on another disk than before and holds none of the files';
            }
        }

        return null;
    }

    /**
     * The library and work folders that answer, which the record of a run that renames files keeps the
     * volume of when the run begins, so {@see whyLibraryAway()} tells the empty mount point of a share that
     * is not connected from the library folder. A folder that does not answer keeps none, because reading
     * its volume would wait on its share.
     *
     * @return list<string>
     */
    public function libraryFolders(): array
    {
        return $this->locations->answeringFolders(array_values(array_unique($this->configured())));
    }

    /**
     * The library and work folders that hold `$folder` and answer, for the record of one title folder's move.
     *
     * @return list<string>
     */
    public function libraryFoldersOf(string $folder): array
    {
        return $this->locations->answeringFolders(array_values(array_unique(array_filter($this->configured(), static fn(string $root): bool => str_starts_with($folder, $root . '/')))));
    }

    /** @return list<string> */
    private function configured(): array
    {
        return array_map(static fn(string $folder): string => rtrim(PathNormalizer::normalize($folder), '/'), $this->locations->configuredFolders());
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
