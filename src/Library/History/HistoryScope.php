<?php

declare(strict_types=1);

namespace App\Library\History;

/**
 * The libraries, folders and files a history read covers. No ids means every library, and no
 * folders or files means the whole of each library.
 *
 * A folder covers itself and everything under it, and a file covers that path alone. A work
 * folder is never covered, because its files are on their way somewhere and are not part of
 * the collection. With `$removedLibraries` the scope also covers every file of a library the
 * app removed, or of a library folder removed from its library, which no folder can name.
 */
final readonly class HistoryScope
{
    /**
     * @param list<int> $libraryIds
     * @param list<string> $directories
     * @param list<string> $files
     */
    public function __construct(
        public array $libraryIds = [],
        public array $directories = [],
        public array $files = [],
        public bool $removedLibraries = false,
    ) {}

    public static function everyLibrary(): self
    {
        return new self();
    }

    /**
     * The scope of a task run's targets. Run Task sends a folder that is gone from disk as a
     * file, so each file target covers a folder of that name too.
     *
     * @param list<string> $directories
     * @param list<string> $files
     */
    public static function forTargets(bool $runAll, array $directories, array $files, bool $removedLibraries = false): self
    {
        if ($runAll) {
            return self::everyLibrary();
        }

        return new self([], [...$directories, ...$files], $files, $removedLibraries);
    }

    /** Whether the scope names folders or files rather than whole libraries. */
    public function hasPaths(): bool
    {
        return $this->directories !== [] || $this->files !== [];
    }
}
