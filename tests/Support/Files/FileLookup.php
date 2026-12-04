<?php

declare(strict_types=1);

namespace Tests\Support\Files;

use App\Core\Models\Result;
use App\Library\Models\MediaFile;

/**
 * Answers of {@see \App\Library\Files\MediaFileRepository::findFileById()} for a mocked
 * repository: a row, no row, or a read the database did not answer.
 */
final class FileLookup
{
    /** @return Result<MediaFile|null> */
    public static function found(?MediaFile $file): Result
    {
        return Result::successWithNullableObject($file, MediaFile::class);
    }

    /** @return Result<never> */
    public static function failed(): Result
    {
        return Result::databaseFailure('database disk image is malformed');
    }

    /**
     * A callback for `willReturnCallback()` that wraps the row the given callback answers.
     *
     * @param callable(int): ?MediaFile $rowOf
     * @return \Closure(int): Result<MediaFile|null>
     */
    public static function answering(callable $rowOf): \Closure
    {
        return static fn(int $id): Result => self::found($rowOf($id));
    }

    /**
     * A map for `willReturnMap()` whose rows are wrapped as found.
     *
     * @param list<array{0: int, 1: ?MediaFile}> $map
     * @return list<array{0: int, 1: Result<MediaFile|null>}>
     */
    public static function map(array $map): array
    {
        return array_map(static fn(array $entry): array => [$entry[0], self::found($entry[1])], $map);
    }
}
