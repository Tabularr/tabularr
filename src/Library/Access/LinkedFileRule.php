<?php

declare(strict_types=1);

namespace App\Library\Access;

use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryRepository;

/**
 * Builds the {@see LinkedFileRoots} a file that is itself a link is held to, for playback, Edit
 * Subtitles, and NFO files. See docs/SECURITY.md "Linked folders that point out of the libraries".
 */
class LinkedFileRule
{
    public function __construct(
        private readonly LibraryRepository $libraryRepository,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * The library and work folders with traversal collapsed, or null when they cannot be read.
     *
     * @param \Closure(list<string>): array<int, mixed> $landings where each folder lands, by index
     */
    public function roots(\Closure $landings): ?LinkedFileRoots
    {
        $paths = $this->libraryRepository->listPathStrings(includeWorkFolders: true)->log($this->resultHandler, __METHOD__);
        if ($paths->isFailure()) {
            return null;
        }
        $roots = array_map(static fn(mixed $path): string => PathNormalizer::collapseTraversal(Cast::toString($path)), $paths->getValue());

        return new LinkedFileRoots(array_values(array_filter($roots, static fn(string $root): bool => $root !== '')), $landings);
    }
}
