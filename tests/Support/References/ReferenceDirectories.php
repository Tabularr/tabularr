<?php

declare(strict_types=1);

namespace Tests\Support\References;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\RowReference;
use App\Library\References\ReferenceDirectory;
use App\Library\References\ReferenceIndex;

/** Reference directories of an installation a test makes up, without a database. */
final class ReferenceDirectories
{
    /** @param array<string, list<array{id: int, key: string, name: string, type?: string}>> $rows by {@see RowReference} value */
    public static function holding(array $rows): ReferenceDirectory
    {
        return new class (self::index($rows)) extends ReferenceDirectory {
            public function __construct(private readonly ReferenceIndex $index) {}

            public function index(): Result
            {
                return Result::successWithObject($this->index, 'References indexed.', LogLevel::Debug);
            }
        };
    }

    /** @param array<string, list<array{id: int, key: string, name: string, type?: string}>> $rows by {@see RowReference} value */
    public static function index(array $rows): ReferenceIndex
    {
        return ReferenceIndex::of(array_map(
            static fn(array $list): array => array_map(static fn(array $row): array => $row + ['type' => ''], $list),
            $rows,
        ));
    }

    /** @param array<int, array{0: string, 1: string}> $libraries the key and the name of each library, by id */
    public static function libraries(array $libraries): ReferenceIndex
    {
        $rows = [];
        foreach ($libraries as $id => [$key, $name]) {
            $rows[] = ['id' => $id, 'key' => $key, 'name' => $name];
        }

        return self::index([RowReference::Library->value => $rows]);
    }
}
