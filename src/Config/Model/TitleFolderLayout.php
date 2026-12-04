<?php

declare(strict_types=1);

namespace App\Config\Model;

use App\Core\Utils\PathNormalizer;

/**
 * Answers how many of the path components below a library root form the title path.
 *
 * It is the single authority for where a title folder sits. A path whose first component
 * names a {@see TitleFolderException} reads that exception's depth plus one, and every other
 * path reads the library path's own `title_depth`. Every reader of a title depth asks here,
 * and no other code does depth arithmetic.
 *
 * Folder names compare as library paths do, folded on a case-insensitive filesystem. It is
 * pure and does no I/O.
 */
final readonly class TitleFolderLayout
{
    /**
     * The number of title components per exception, keyed by the folder's on-disk key.
     *
     * @var array<string, int>
     */
    private array $componentCountByFolder;

    /**
     * @param int $titleDepth the library path's own Title Folders setting, at least 1
     * @param list<TitleFolderException> $exceptions
     */
    public function __construct(
        private int $titleDepth,
        array       $exceptions = [],
    ) {
        $counts = [];
        foreach ($exceptions as $exception) {
            $counts[PathNormalizer::onDiskKey($exception->folder)] = $exception->titleDepth + 1;
        }
        $this->componentCountByFolder = $counts;
    }

    /** The layout a configured library path declares. */
    public static function of(LibraryPath $libraryPath): self
    {
        return new self($libraryPath->titleDepth, $libraryPath->titleFolderExceptions);
    }

    /**
     * How many of $components form the title path.
     *
     * A path with fewer components than the answer is shallower than its title folder, and a
     * caller cutting it keeps what there is.
     *
     * @param list<string> $components the names below the library root, outermost first
     */
    public function titleComponentCount(array $components): int
    {
        if ($this->componentCountByFolder !== [] && $components !== []) {
            $count = $this->componentCountByFolder[PathNormalizer::onDiskKey($components[0])] ?? null;
            if ($count !== null) {
                return $count;
            }
        }

        return max(1, $this->titleDepth);
    }

    /**
     * A stable fingerprint of the layout, so a caller comparing two configurations notices a
     * changed exception as it notices a changed depth.
     */
    public function signature(): string
    {
        $counts = $this->componentCountByFolder;
        ksort($counts);
        $parts = [(string) $this->titleDepth];
        foreach ($counts as $folder => $count) {
            $parts[] = $folder . '=' . $count;
        }

        return implode(',', $parts);
    }
}
