<?php

declare(strict_types=1);

namespace Tests\Support\Files;

use App\Core\Models\Result;

/**
 * Answers of {@see \App\Library\Files\MediaFileRepository::findLiveFileByPath()} and
 * {@see \App\Library\Files\MediaFileRepository::findMediaFileIdentityByPath()} for a mocked
 * repository: a row, no row, or a read the database did not answer.
 */
final class FileRowLookup
{
    /**
     * @param array<string, mixed>|null $row
     * @return Result<array<string, mixed>|null>
     */
    public static function found(?array $row): Result
    {
        return $row === null ? Result::success() : Result::successWithArray($row);
    }

    /** @return Result<never> */
    public static function failed(): Result
    {
        return Result::databaseFailure('database disk image is malformed');
    }

    /**
     * A callback for `willReturnCallback()` that wraps the row the given callback answers.
     *
     * @param callable(string): (array<string, mixed>|null) $rowOf
     * @return \Closure(string): Result<array<string, mixed>|null>
     */
    public static function answering(callable $rowOf): \Closure
    {
        return static fn(string $path): Result => self::found($rowOf($path));
    }

    /**
     * A map for `willReturnMap()` whose rows are wrapped as found.
     *
     * @param list<array{0: string, 1: array<string, mixed>|null}> $map
     * @return list<array{0: string, 1: Result<array<string, mixed>|null>}>
     */
    public static function map(array $map): array
    {
        return array_map(static fn(array $entry): array => [$entry[0], self::found($entry[1])], $map);
    }
}
