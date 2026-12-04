<?php

declare(strict_types=1);

namespace App\Library\Rename;

use App\Core\Utils\PathNormalizer;

/**
 * The regular files of each folder one rename run plans sidecars in, listed once per folder.
 *
 * The run reports each move it makes through {@see moved()}, so a later video in the same
 * folder plans against the names the folder holds now. A change another process makes during
 * the run is not seen. One run owns one listing and drops it when the run ends.
 */
final class SidecarFolderListing
{
    /** @var array<string, list<string>> Sorted names keyed by {@see PathNormalizer::onDiskKey()} of the folder. */
    private array $names = [];

    /**
     * The names listed for the folder, or null when the run has not listed it yet.
     *
     * @return list<string>|null
     */
    public function names(string $directory): ?array
    {
        return $this->names[PathNormalizer::onDiskKey($directory)] ?? null;
    }

    /** @param list<string> $names */
    public function remember(string $directory, array $names): void
    {
        $this->names[PathNormalizer::onDiskKey($directory)] = $names;
    }

    /** Records a file the run moved, in each listed folder it left or entered. */
    public function moved(string $oldPath, string $newPath): void
    {
        $oldKey = PathNormalizer::onDiskKey(dirname($oldPath));
        if (isset($this->names[$oldKey])) {
            $oldName = PathNormalizer::onDiskKey($oldPath);
            $this->names[$oldKey] = array_values(array_filter(
                $this->names[$oldKey],
                static fn(string $name): bool => PathNormalizer::onDiskKey(PathNormalizer::join(dirname($oldPath), $name)) !== $oldName,
            ));
        }
        $newKey = PathNormalizer::onDiskKey(dirname($newPath));
        if (isset($this->names[$newKey]) && !in_array(basename($newPath), $this->names[$newKey], true)) {
            $this->names[$newKey][] = basename($newPath);
            sort($this->names[$newKey], SORT_STRING);
        }
    }
}
