<?php

declare(strict_types=1);

namespace App\Tasks\Jobs;

use App\Core\Utils\PathNormalizer;

/**
 * The paths a set of runs hold, and which of those runs keeps another run from starting.
 *
 * Two runs that change files take turns on one path, whatever else they are. A run on a folder also
 * holds every file and folder under it, so a run on a file waits for a run on any folder above it,
 * and a run on a folder waits for the runs on what is under it. A dry run changes nothing, so it
 * holds its own paths alone and runs beside a run on a folder above or under it.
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

    /** @var array<string, int> A run that changes files on each folder or file, by the path's key. */
    private array $changerOn = [];

    /** @var array<string, int> A run that changes something under each folder, by the folder's key. */
    private array $changerUnder = [];

    /**
     * Enters the paths of a run.
     *
     * @param array<string> $paths
     * @param bool $changesFiles False for a dry run.
     */
    public function hold(int $jobId, array $paths, bool $changesFiles): void
    {
        foreach ($paths as $path) {
            $key = self::waitKey($path);
            if ($key === '') {
                continue;
            }
            $this->runOn['/' . $key] ??= $jobId;
            if (!$changesFiles) {
                continue;
            }
            $this->changerOn['/' . $key] ??= $jobId;
            foreach (self::foldersAbove($key) as $folder) {
                // The folders above this one were entered with it.
                if (isset($this->changerUnder['/' . $folder])) {
                    break;
                }
                $this->changerUnder['/' . $folder] = $jobId;
            }
        }
    }

    /**
     * A run that a run on these paths has to wait for, or null when it may start.
     *
     * @param array<string> $paths
     * @param bool $changesFiles False for a dry run.
     */
    public function holderOf(array $paths, bool $changesFiles): ?int
    {
        if ($this->runOn === []) {
            return null;
        }
        foreach ($paths as $path) {
            $key = self::waitKey($path);
            if ($key === '') {
                continue;
            }
            $holder = $this->runOn['/' . $key] ?? ($changesFiles ? $this->changerUnder['/' . $key] ?? null : null);
            if ($holder !== null) {
                return $holder;
            }
            if (!$changesFiles) {
                continue;
            }
            foreach (self::foldersAbove($key) as $folder) {
                if (isset($this->changerOn['/' . $folder])) {
                    return $this->changerOn['/' . $folder];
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
     * Every folder above a normalized path, the nearest first. The last is the first name of the
     * path, such as `/tv`, a drive, or a network share's server.
     *
     * @return \Generator<int, string>
     */
    public static function foldersAbove(string $path): \Generator
    {
        while (($slash = strrpos($path, '/')) !== false && $slash > 0) {
            $path = substr($path, 0, $slash);
            if (trim($path, '/') === '') {
                return;
            }
            yield $path;
        }
    }
}
