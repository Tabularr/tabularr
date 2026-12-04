<?php

declare(strict_types=1);

namespace Tests\Support\Library;

use App\Core\Models\Result;
use App\Library\Libraries\LibraryFirstScans;
use Override;

/**
 * A {@see LibraryFirstScans} holding its pending libraries in memory, for the scanner and the
 * launch tests. {@see none()} answers that every library has had its first scan.
 */
final class InMemoryLibraryFirstScans extends LibraryFirstScans
{
    /** @var list<list<string>> */
    public array $recorded = [];

    /**
     * @param list<array{id: int, name: string, path: string}> $pending
     * @param list<array{library_id: int, name: string, path: string}> $notStarted
     */
    private function __construct(private readonly array $pending, private readonly array $notStarted = [])
    {
        // The parent's database is never built. Every method this double answers is overridden.
    }

    public static function none(): self
    {
        return new self([]);
    }

    /** @param list<array{id: int, name: string, path: string}> $pending */
    public static function pending(array $pending): self
    {
        return new self($pending);
    }

    /**
     * Library paths whose first scan has not started, which are pending too.
     *
     * @param list<array{library_id: int, name: string, path: string}> $paths
     */
    public static function notStarted(array $paths): self
    {
        return new self(array_map(static fn(array $path): array => ['id' => $path['library_id'], 'name' => $path['name'], 'path' => $path['path']], $paths), $paths);
    }

    #[Override]
    public function notStartedPaths(): Result
    {
        /** @var Result<list<array{library_id: int, name: string, path: string}>> $result */
        $result = Result::successWithArray($this->notStarted, 'Paths with no first scan started read in memory.');
        return $result;
    }

    #[Override]
    public function recordWalked(array $walkedRoots): Result
    {
        $this->recorded[] = $walkedRoots;

        return Result::successWithInt(0, 'Recorded in memory.');
    }

    #[Override]
    public function pendingFor(array $targetPaths): Result
    {
        $libraries = [];
        foreach ($this->pending as $library) {
            $overlaps = $targetPaths === [];
            foreach ($targetPaths as $target) {
                $overlaps = $overlaps || str_starts_with($target . '/', $library['path'] . '/') || str_starts_with($library['path'] . '/', $target . '/');
            }
            if ($overlaps) {
                $libraries[$library['id']] = ['id' => $library['id'], 'name' => $library['name']];
            }
        }

        /** @var Result<list<array{id: int, name: string}>> $result */
        $result = Result::successWithArray(array_values($libraries), 'Pending first scans read in memory.');
        return $result;
    }

    #[Override]
    public function forgetLibrary(int $libraryId): Result
    {
        return Result::successWithInt(0, 'Nothing is stamped in memory.');
    }

    #[Override]
    public function forgetPath(string $path, array $keptPaths = []): Result
    {
        return Result::successWithInt(0, 'Nothing is stamped in memory.');
    }
}
