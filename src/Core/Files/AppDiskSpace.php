<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Config\Config;

/**
 * Whether the disk under the data root's databases or its runtime folder is full now, which
 * `/api/health` reports as a `storage` of `full`.
 *
 * {@see AppStorageVerdict} holds what the start found, and a disk that fills later is not in it,
 * so this asks the disk each time. A disk is full when its free space is under
 * {@see self::FULL_BELOW_BYTES}, which is when the page for a visitor on a full disk shows too,
 * or when it has space and no file can be made there, which is a disk whose inodes are all taken.
 * PHP reads no inode count, so a write into the folder by {@see DirectoryWriteProbe} answers
 * that, and only its "No space left on device" counts, because a folder Tabularr may not write
 * is the start's verdict and not a full disk.
 */
class AppDiskSpace
{
    /** Free space under which a disk counts as full. */
    public const int FULL_BELOW_BYTES = 1024 * 1024;

    /** What the system says when a disk has no block or no inode left for a new file. */
    private const string NO_SPACE = 'No space left on device';

    /** @var \Closure(string): (float|int|false) */
    private readonly \Closure $freeBytes;

    /**
     * @param (\Closure(string): (float|int|false))|null $freeBytes The free space of a folder's
     *     disk, or false when it cannot be read; null reads it with `disk_free_space()`.
     */
    public function __construct(
        private readonly Config $config,
        private readonly DirectoryWriteProbe $probe,
        ?\Closure $freeBytes = null,
    ) {
        $this->freeBytes = $freeBytes ?? static fn(string $folder): float|false => @disk_free_space($folder);
    }

    public function isFull(): bool
    {
        foreach ($this->folders() as $folder) {
            $free = ($this->freeBytes)($folder);
            if ($free !== false && $free < self::FULL_BELOW_BYTES) {
                return true;
            }
        }
        foreach ($this->folders() as $folder) {
            $write = $this->probe->probe($folder);
            if ($write->status === WriteProbeStatus::NotWritable && str_contains($write->detail, self::NO_SPACE)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The databases folder and the runtime folder, the two the app cannot run without, once
     * each when they share a path.
     *
     * @return list<string>
     */
    private function folders(): array
    {
        $folders = [];
        foreach (AppDirectories::probed($this->config) as $label => $path) {
            if ($path !== '' && AppDirectories::isCritical($label)) {
                $folders[$path] = $path;
            }
        }

        return array_values($folders);
    }
}
