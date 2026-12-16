<?php

declare(strict_types=1);

namespace App\Tasks\Jobs;

use App\Core\Utils\PathNormalizer;

/**
 * The folders that are, or hold, the folder of a library. A run on one of them is a run on a whole
 * library, which {@see RunReach} asks about.
 *
 * Paths compare as names on the host's disk do, by {@see PathNormalizer::onDiskKey()}. The folders
 * above each library are entered with it, so an answer is one lookup however many paths a run has.
 */
final readonly class WholeLibraryFolders
{
    /**
     * @param array<string, true> $keys The folders by their key, which starts with a slash.
     * @param list<string> $libraryFolders
     */
    private function __construct(private array $keys, public array $libraryFolders) {}

    /** @param array<string> $libraryFolders The folder of every library, as its settings name it. */
    public static function of(array $libraryFolders): self
    {
        $keys = [];
        foreach ($libraryFolders as $libraryFolder) {
            for ($key = PathNormalizer::onDiskKey($libraryFolder); $key !== ''; $key = PathHolds::folderOf($key)) {
                $keys['/' . $key] = true;
            }
        }

        return new self($keys, array_values($libraryFolders));
    }

    /** Whether the path is a library's folder or a folder that holds one. */
    public function holds(string $path): bool
    {
        return $this->keys !== [] && isset($this->keys['/' . PathNormalizer::onDiskKey($path)]);
    }
}
