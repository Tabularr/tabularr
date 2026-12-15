<?php

declare(strict_types=1);

namespace App\Tasks\User\Rename;

use App\Core\Utils\PathNormalizer;
use App\Core\Utils\UnicodeLower;

/**
 * The title folders of one run that would get the same new folder name in the same parent folder,
 * which two titles cannot share, so each of them keeps its own name.
 *
 * Shortening two long titles that start with the same words gives one name, and so does replacing
 * the symbol that told two titles apart. The run works the names out before it renames the first
 * folder, because the title it reached first would otherwise take the name. Two names that differ
 * only in letter case are one name here on every system, because a share a Linux computer mounts
 * can ignore case.
 */
final readonly class SharedFolderNames
{
    /** @param array<string, string> $others For each title that shares its name, by the on-disk key of its folder, another title folder that would get it. */
    private function __construct(private array $others) {}

    public static function none(): self
    {
        return new self([]);
    }

    /** @param array<string, string> $newPaths The new path of each title folder whose name would change, by its path now. */
    public static function among(array $newPaths): self
    {
        $takers = [];
        foreach ($newPaths as $titlePath => $newPath) {
            $takers[UnicodeLower::lower(PathNormalizer::onDiskKey($newPath))][] = (string) $titlePath;
        }
        $others = [];
        foreach ($takers as $titlePaths) {
            foreach (count($titlePaths) > 1 ? $titlePaths : [] as $place => $titlePath) {
                $others[PathNormalizer::onDiskKey($titlePath)] = basename($titlePaths[$place === 0 ? 1 : 0]);
            }
        }

        return new self($others);
    }

    /** The folder name of another title of the run that would get the same new name, or null when none would. */
    public function otherThan(string $titlePath): ?string
    {
        return $this->others[PathNormalizer::onDiskKey($titlePath)] ?? null;
    }
}
