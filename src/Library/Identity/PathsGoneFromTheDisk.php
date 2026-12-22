<?php

declare(strict_types=1);

namespace App\Library\Identity;

use App\Core\Utils\PathNormalizer;

/**
 * What a running library scan knows of the disk: the paths of the live files its walk found gone, and
 * which folders and files its walk has read. {@see MediaIdentityRepository::lineOf()} reads it to give
 * a new file the line of a file that is gone before the scan marks it missing at its end, as when Sonarr
 * upgrades an episode under a new name.
 *
 * A scan reads each piece of its folders before it writes their new files, so the paths of its live
 * rows that the walk did not find are known first, and the scan adds them here, but for the rows it
 * keeps without asking the disk, beneath a folder the walk could not open, a linked folder whose target
 * is gone, and a share that is away or silent. A path here is a file the walk did not list, which is
 * not always a file that is gone, because a row outside the libraries or in a work folder is in the
 * scope of a scan of every library too, so lineOf asks the disk about the paths here of a line it would
 * give a new file. Every other line holds a live file while `media_item_live_files` counts one, so a
 * new file of a place whose every line holds a live file the walk read gets a line of its own without
 * asking the disk about those files.
 *
 * A live file the walk has not read can still be gone, because a later piece of the scan reaches it, or
 * because a scan narrowed to some folders never does. So the scan writes a new file of a title whose
 * folder it has not read whole only after its last piece, see
 * {@see \App\Library\Scanner\ScannedFilePipeline}, when every file of the title in the scan's folders
 * is read, and lineOf asks the disk then only about the live files outside them. Outside a scan nothing
 * is recorded, and lineOf asks the disk about each live file of the place, as a task that adds a file
 * needs.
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

    /** Whether the scan covers every library, rather than the folders and files below. */
    private bool $coversEveryLibrary = true;

    /** @var list<string> The folders the scan covers, when it does not cover every library. */
    private array $scopeFolders = [];

    /** @var array<string, true> The files the scan covers, when it does not cover every library. */
    private array $scopeFiles = [];

    /** @var array<string, true> The folders and files of the pieces of the scan its walk has not read yet. */
    private array $unwalked = [];

    /** @var array<string, int> For each folder that holds an unwalked piece, how many unwalked pieces it holds. */
    private array $holdingUnwalked = [];

    /** Starts the record of a scan, empty, of a scan that covers every library and has read all of it. */
    public function begin(): void
    {
        $this->paths = [];
        $this->order = [];
        $this->generation++;
        $this->coversEveryLibrary = true;
        $this->scopeFolders = [];
        $this->scopeFiles = [];
        $this->unwalked = [];
        $this->holdingUnwalked = [];
    }

    /**
     * Records the folders and files the scan covers, where no folder and no file is a scan of every
     * library.
     *
     * @param list<string> $folders
     * @param list<string> $files
     */
    public function cover(array $folders, array $files): void
    {
        if ($this->paths === null) {
            return;
        }
        $this->coversEveryLibrary = $folders === [] && $files === [];
        $this->scopeFolders = $folders;
        $this->scopeFiles = array_fill_keys($files, true);
    }

    /**
     * Records the folders and files of pieces the walk reads later.
     *
     * @param list<string> $paths
     */
    public function willWalk(array $paths): void
    {
        if ($this->paths === null) {
            return;
        }
        foreach ($paths as $path) {
            if (isset($this->unwalked[$path])) {
                continue;
            }
            $this->unwalked[$path] = true;
            foreach (self::foldersHolding($path) as $folder) {
                $this->holdingUnwalked[$folder] = ($this->holdingUnwalked[$folder] ?? 0) + 1;
            }
        }
    }

    /**
     * Records that the walk read the folders and files of a piece.
     *
     * @param list<string> $paths
     */
    public function walked(array $paths): void
    {
        foreach ($paths as $path) {
            if (!isset($this->unwalked[$path])) {
                continue;
            }
            unset($this->unwalked[$path]);
            foreach (self::foldersHolding($path) as $folder) {
                if (--$this->holdingUnwalked[$folder] < 1) {
                    unset($this->holdingUnwalked[$folder]);
                }
            }
        }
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
        $this->coversEveryLibrary = true;
        $this->scopeFolders = [];
        $this->scopeFiles = [];
        $this->unwalked = [];
        $this->holdingUnwalked = [];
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
     * Whether the walk has read `$path`, so that a live file there is on the disk unless the scan found
     * it gone. A file the scan does not cover, or that a later piece holds, is not read.
     */
    public function hasWalked(string $path): bool
    {
        return $this->paths !== null && $this->isCovered($path) && !$this->inUnwalkedPiece($path);
    }

    /**
     * Whether the walk has read every file in folder `$folder`, or the file `$folder` where a title is
     * its file, so that every live file of a title there is on the disk unless the scan found it gone.
     */
    public function hasWalkedAllOf(string $folder): bool
    {
        if ($this->paths === null) {
            return false;
        }
        if ($this->hasWalkedEverything()) {
            return true;
        }

        return $this->isCovered($folder) && !$this->inUnwalkedPiece($folder) && !isset($this->holdingUnwalked[$folder]);
    }

    /** Whether the scan covers every library and its walk has read every piece, so it has read every file. */
    public function hasWalkedEverything(): bool
    {
        return $this->paths !== null && $this->coversEveryLibrary && $this->unwalked === [];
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

    /** Whether the scan covers everything at and below `$path`. */
    private function isCovered(string $path): bool
    {
        if ($this->coversEveryLibrary || isset($this->scopeFiles[$path])) {
            return true;
        }

        return array_any($this->scopeFolders, static fn(string $folder): bool => PathNormalizer::isAncestorOrEqualOnDisk($folder, $path));
    }

    /** Whether `$path` is an unwalked piece or lies in one. */
    private function inUnwalkedPiece(string $path): bool
    {
        if ($this->unwalked === []) {
            return false;
        }
        if (isset($this->unwalked[$path])) {
            return true;
        }

        return array_any(self::foldersHolding($path), fn(string $folder): bool => isset($this->unwalked[$folder]));
    }

    /**
     * The folders that hold `$path`, nearest first, as its normalized spelling names them.
     *
     * @return list<string>
     */
    private static function foldersHolding(string $path): array
    {
        $folders = [];
        $cut = strrpos($path, '/');
        while ($cut !== false && $cut > 0) {
            $path = substr($path, 0, $cut);
            $folders[] = $path;
            $cut = strrpos($path, '/');
        }

        return $folders;
    }
}
