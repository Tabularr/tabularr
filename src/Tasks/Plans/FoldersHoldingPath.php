<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

use App\Core\Utils\PathNormalizer;

/**
 * Finds which of a fixed list of folders hold a path, by looking up the path and each folder above
 * it. Comparing a path with every folder of the list gives the same answer, but a plan that moves a
 * library names thousands of folders and tens of thousands of files, where that takes a minute.
 */
final readonly class FoldersHoldingPath
{
    /** @param array<string, string> $folderByKey Each folder as it was given, by its on-disk key. */
    private function __construct(private array $folderByKey) {}

    /** @param list<string> $folders */
    public static function of(array $folders): self
    {
        $folderByKey = [];
        foreach ($folders as $folder) {
            $folderByKey[PathNormalizer::onDiskKey($folder)] ??= $folder;
        }

        return new self($folderByKey);
    }

    /**
     * The folders that are the path or a folder above it, as
     * {@see PathNormalizer::isAncestorOrEqualOnDisk()} compares them, the deepest first.
     *
     * @return list<string>
     */
    public function holding(string $path): array
    {
        $found = [];
        $key = PathNormalizer::onDiskKey($path);
        while (true) {
            if (isset($this->folderByKey[$key])) {
                $found[] = $this->folderByKey[$key];
            }
            $cut = strrpos($key, '/');
            if ($cut === false) {
                return $found;
            }
            $key = substr($key, 0, $cut);
        }
    }
}
