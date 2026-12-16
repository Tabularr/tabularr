<?php

declare(strict_types=1);

namespace App\Tasks\Jobs;

use App\Core\Utils\PathNormalizer;

/**
 * The paths a set of runs hold, and which of those runs keeps another run from starting.
 *
 * Two runs take turns on one path, whatever else they are. A run on a folder also holds every file
 * and folder under it, so a run on a file waits for a run on any folder above it, and a run on a
 * folder waits for the runs on what is under it. {@see RunReach} says which runs hold only their own
 * paths: a dry run, and a run on a whole library whose task moves no file.
 *
 * A path is under a folder by whole names, so `/tv/Show 2` is not under `/tv/Show`, and paths
 * compare by {@see waitKey()}. Each path is entered once with the folders above it, so an answer
 * costs a few lookups however many paths are held.
 *
 * It answers which run may start next and which run a waiting one names on its card. The claim of a
 * run, {@see TaskQueueRepository::claimQueuedJobWithPathLocks()}, asks the same of the locks in the
 * database and is what decides.
 */
final class PathHolds
{
    /** @var array<string, int> The run on each path, by the path's key. */
    private array $runOn = [];

    /** @var array<string, int> A run that holds what is under each folder it was given, by the folder's key. */
    private array $holderAbove = [];

    /** @var array<string, int> A run that changes something under each folder, by the folder's key. */
    private array $changerUnder = [];

    /**
     * Enters the paths of a run.
     *
     * @param array<string> $targetPaths
     */
    public function hold(int $jobId, array $targetPaths, RunReach $reach): void
    {
        foreach ($reach->pathsHeld($targetPaths) as $path) {
            $key = self::waitKey($path);
            if ($key === '') {
                continue;
            }
            $this->runOn['/' . $key] ??= $jobId;
            if (!$reach->changesFiles) {
                continue;
            }
            if ($reach->holdsWhatIsUnder($path)) {
                $this->holderAbove['/' . $key] ??= $jobId;
            }
            // The folders above one that is entered were entered with it, so the files of a folder
            // cost one look each after the first.
            $folder = self::folderOf($key);
            while ($folder !== '' && !isset($this->changerUnder['/' . $folder])) {
                $this->changerUnder['/' . $folder] = $jobId;
                $folder = self::folderOf($folder);
            }
        }
    }

    /**
     * A run that a run on these paths has to wait for, or null when it may start.
     *
     * @param array<string> $targetPaths
     */
    public function holderOf(array $targetPaths, RunReach $reach): ?int
    {
        if ($this->runOn === []) {
            return null;
        }
        foreach ($reach->pathsHeld($targetPaths) as $path) {
            $key = self::waitKey($path);
            if ($key === '') {
                continue;
            }
            $holder = $this->runOn['/' . $key] ?? ($reach->holdsWhatIsUnder($path) ? $this->changerUnder['/' . $key] ?? null : null);
            if ($holder !== null) {
                return $holder;
            }
            if (!$reach->changesFiles) {
                continue;
            }
            for ($folder = self::folderOf($key); $folder !== ''; $folder = self::folderOf($folder)) {
                if (isset($this->holderAbove['/' . $folder])) {
                    return $this->holderAbove['/' . $folder];
                }
            }
        }

        return null;
    }

    /**
     * The key a launch waits by, one for every spelling of a file: no case, one Unicode form, one
     * separator, and no space or slash at its ends. Two files that share one only take turns.
     */
    public static function waitKey(string $path): string
    {
        $trimmed = trim($path);

        // A plain name skips the Unicode work, because a launch compares every target of every active job.
        return preg_match('/[\\\\\x80-\xFF]/', $trimmed) === 1
            ? PathNormalizer::remoteMatchKey($trimmed)
            : strtolower(rtrim($trimmed, '/'));
    }

    /**
     * The folder a normalized path is in, or '' above the first name of the path, such as `/tv`, a
     * drive, or a network share's server.
     */
    public static function folderOf(string $path): string
    {
        $folder = substr($path, 0, (int) strrpos($path, '/'));

        return $folder === '/' ? '' : $folder;
    }
}
