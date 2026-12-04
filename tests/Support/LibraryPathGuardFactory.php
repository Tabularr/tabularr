<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Access\LibraryPathGuard;
use App\Library\Libraries\LibraryRepository;
use Override;
use Tests\Support\Logging\SpyLogger;

/**
 * Builds a real {@see LibraryPathGuard} over a repository serving a fixed set of roots.
 *
 * It is real rather than doubled, and not only because the guard is `final`. What these
 * tests want to know is whether a path a request named is inside the library, and a double
 * would answer that from whatever the test told it, which is the one thing that must not
 * drift. The containment rule is small and exact, it decides whether a task launch is
 * refused, and it is worth running the genuine article.
 *
 * The roots are configured paths, so they do not have to exist on disk.
 * {@see LibraryPathGuard::configuredLibraryRoots()} deliberately asks the filesystem
 * nothing, which is why a test can name `/media/movies` on a Windows host and why an
 * unmounted share does not refuse every launch in production.
 */
final class LibraryPathGuardFactory
{
    /**
     * @param list<string> $roots configured library paths, in any separator style
     * @param list<string> $workFolderRoots work folder paths, listed only to a caller that
     *        asks for work folders
     */
    public static function withRoots(array $roots, array $workFolderRoots = []): LibraryPathGuard
    {
        $logger = new SpyLogger();

        return new LibraryPathGuard(
            FixedPathLibraryRepository::of($roots, $workFolderRoots),
            $logger,
            new ResultHandler($logger),
        );
    }

    /**
     * A guard with no library configured, which is inside nothing.
     *
     * The containment check fails closed, so this refuses every path. It is the right double
     * for a test that is not about paths at all and only has to construct something.
     */
    public static function empty(): LibraryPathGuard
    {
        return self::withRoots([]);
    }
}

/**
 * A {@see LibraryRepository} answering one question from a fixed list.
 *
 * Only {@see listPathStrings()} is reached through {@see LibraryPathGuard}, so nothing else
 * is wired and the parent's constructor, which wants a real SQLite handle, is not run.
 */
final class FixedPathLibraryRepository extends LibraryRepository
{
    /**
     * @param list<string> $paths
     * @param list<string> $workFolderPaths
     */
    private function __construct(private readonly array $paths, private readonly array $workFolderPaths)
    {
        // Parent dependencies are not constructed. The one read this double answers is
        // overridden below, so none of them would ever be touched.
    }

    /**
     * @param list<string> $paths
     * @param list<string> $workFolderPaths
     */
    public static function of(array $paths, array $workFolderPaths = []): self
    {
        return new self($paths, $workFolderPaths);
    }

    /**
     * @param list<int>|null $libraryIds ignored: this double serves one list
     * @return Result<list<string>>
     */
    #[Override]
    public function listPathStrings(?array $libraryIds = null, bool $includeWorkFolders = false): Result
    {
        return Result::successWithArray($includeWorkFolders ? [...$this->paths, ...$this->workFolderPaths] : $this->paths);
    }
}
