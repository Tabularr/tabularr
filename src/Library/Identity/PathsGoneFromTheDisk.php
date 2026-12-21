<?php

declare(strict_types=1);

namespace App\Library\Identity;

use App\Core\Utils\PathNormalizer;

/**
 * The paths of the live files a running library scan found gone from the disk, which
 * {@see MediaIdentityRepository::lineOf()} reads to give a new file the line of a file that is gone
 * before the scan marks it missing at its end, as when Sonarr upgrades an episode under a new name.
 *
 * A scan reads each piece of its folders before it writes their new files, so the paths of its live
 * rows that the walk did not find are known first, and the scan adds them here, but for the rows it
 * keeps without asking the disk, beneath a folder the walk could not open, a linked folder whose target
 * is gone, and a share that is away or silent. A path here is a file the walk did not list, which is
 * not always a file that is gone, because a row outside the libraries or in a work folder is in the
 * scope of a scan of every library too, so lineOf asks the disk about the paths here of a line it would
 * give a new file. Every other line holds a live file while `media_item_live_files` counts one, so a
 * new file of a place whose every line holds a live file the walk listed gets a line of its own without
 * asking the disk about those files. Outside a scan nothing is recorded, and lineOf asks the disk about
 * each live file of the place, as a task that adds a file needs.
 *
 * One record is shared by the scan and the repository, and it is emptied when the scan ends, so a
 * long-lived worker never carries one scan's paths into another.
 */
final class PathsGoneFromTheDisk
{
    /** @var array<string, true>|null The paths, or null while no scan runs. */
    private ?array $paths = null;

    /** @var list<string> The paths in the order the scan added them, so a reader maps only those it has not read yet. */
    private array $order = [];

    /** Which record this is, which tells a reader its lines read before belong to another scan. */
    private int $generation = 0;

    /** Starts the record of a scan, empty. */
    public function begin(): void
    {
        $this->paths = [];
        $this->order = [];
        $this->generation++;
    }

    /**
     * Adds paths of live rows the scan's walk did not find, but for those beneath `$keptBeneath`,
     * the folders whose rows the scan keeps without asking the disk.
     *
     * @param iterable<string> $paths
     * @param list<string> $keptBeneath
     */
    public function add(iterable $paths, array $keptBeneath = []): void
    {
        if ($this->paths === null) {
            return;
        }
        foreach ($paths as $path) {
            if (array_any($keptBeneath, static fn(string $folder): bool => PathNormalizer::isAncestorOrEqualOnDisk($folder, $path))) {
                continue;
            }
            if (!isset($this->paths[$path])) {
                $this->paths[$path] = true;
                $this->order[] = $path;
            }
        }
    }

    /** Ends the record, so nothing is known again until the next scan begins one. */
    public function end(): void
    {
        $this->paths = null;
        $this->order = [];
        $this->generation++;
    }

    /** Whether a scan keeps the record now, so that a live file whose path is not in it is on the disk. */
    public function isKept(): bool
    {
        return $this->paths !== null;
    }

    /** Whether the scan found `$path` gone. */
    public function holds(string $path): bool
    {
        return isset($this->paths[$path]);
    }

    /**
     * The paths added from the `$offset`th on, in the order they were added.
     *
     * @return list<string>
     */
    public function pathsFrom(int $offset): array
    {
        return array_slice($this->order, $offset);
    }

    public function generation(): int
    {
        return $this->generation;
    }
}
