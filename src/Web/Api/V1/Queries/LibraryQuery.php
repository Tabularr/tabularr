<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Queries;

use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\RowCast;

/**
 * Reads libraries, work folders and their active paths for `/api/v1/libraries`.
 *
 * A deleted library and a deleted path are left out. Library paths never overlap, which the
 * config guards enforce, so a path belongs to at most one library.
 */
final class LibraryQuery extends KeysetQuery
{
    private const string COLUMNS = 'l.id, l.config_key, l.name, l.description, l.kind, l.created_at, l.updated_at';

    /** The columns a path is read with, its library's key and its media manager's key among them. */
    private const string PATH_COLUMNS = 'p.id, p.library_id, p.path, p.media_type, p.title_depth, p.media_manager_connection_id,
        (SELECT k.config_key FROM libraries k WHERE k.id = p.library_id) AS library_key,
        (SELECT c.config_key FROM connections c WHERE c.id = p.media_manager_connection_id) AS media_manager_connection_key';

    /**
     * @return Result<list<array{record: LibraryRecord, keyset: array<string, scalar|null>}>>
     */
    public function page(?string $kind, KeysetOrder $order, int $fetchLimit): Result
    {
        [$conditions, $bindings] = self::conditions($kind);
        $page = $this->fetchPage(self::COLUMNS, 'libraries l', $conditions, $bindings, $order, $fetchLimit, 'v1 libraries page');
        if ($page->isFailure()) {
            return $page;
        }

        return $this->withPaths($page->getValue());
    }

    /** @return Result<int> */
    public function count(?string $kind): Result
    {
        [$conditions, $bindings] = self::conditions($kind);

        return $this->countWhere('libraries l', $conditions, $bindings, 'v1 libraries count');
    }

    /** @return Result<LibraryRecord|null> */
    public function find(int $id): Result
    {
        return $this->findWhere('l.id = :value', [$id, SQLITE3_INTEGER], (string) $id);
    }

    /**
     * The library with this key, which a settings import keeps, or null when none has it.
     *
     * @return Result<LibraryRecord|null>
     */
    public function findByKey(string $key): Result
    {
        return $this->findWhere('l.config_key = :value', [$key, SQLITE3_TEXT], $key);
    }

    /**
     * @param array{0: int|string, 1: int} $binding
     * @return Result<LibraryRecord|null>
     */
    private function findWhere(string $condition, array $binding, string $label): Result
    {
        /* sql-identifier: every caller passes a literal condition */
        $row = $this->runner->fetchOne(
            'SELECT ' . self::COLUMNS . ' FROM libraries l WHERE ' . $condition . ' AND l.deleted_at IS NULL',
            [':value' => $binding],
            'v1 library',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $found = $row->getValue();
        if ($found === null) {
            return Result::successWithNullableObject(null, LibraryRecord::class, 'No library ' . $label . '.', LogLevel::Debug);
        }
        $id = RowCast::int($found['id'] ?? null);
        $paths = $this->pathsOf([$id]);
        if ($paths->isFailure()) {
            return $paths;
        }

        return Result::successWithNullableObject(
            LibraryRecord::fromRow($found, $paths->getValue()[$id] ?? []),
            LibraryRecord::class,
            'Library ' . $id . ' read.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Every active path of every library and work folder.
     *
     * @return Result<list<LibraryPathRecord>>
     */
    public function activePaths(): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT ' . self::PATH_COLUMNS . '
               FROM library_paths p JOIN libraries l ON l.id = p.library_id
              WHERE p.deleted_at IS NULL AND l.deleted_at IS NULL
              ORDER BY p.path',
            [],
            'v1 library paths',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(
            array_map(LibraryPathRecord::fromRow(...), $rows->getValue()),
            'Library paths read.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The library path that holds `$path`, or null when none does. Its `libraryId` and
     * `libraryKey` name the library.
     *
     * @param list<LibraryPathRecord> $paths
     */
    public static function libraryOf(string $path, array $paths): ?LibraryPathRecord
    {
        foreach ($paths as $libraryPath) {
            if (PathNormalizer::isDescendantOrSelf($path, $libraryPath->path)) {
                return $libraryPath;
            }
        }
        return null;
    }

    /** @return array{list<string>, array<string, array{0: mixed, 1: int}>} */
    private static function conditions(?string $kind): array
    {
        $conditions = ['l.deleted_at IS NULL'];
        $bindings = [];
        if ($kind !== null) {
            $conditions[] = 'l.kind = :kind';
            $bindings[':kind'] = [$kind, SQLITE3_TEXT];
        }

        return [$conditions, $bindings];
    }

    /**
     * @param list<array{row: array<string, mixed>, keyset: array<string, scalar|null>}> $page
     * @return Result<list<array{record: LibraryRecord, keyset: array<string, scalar|null>}>>
     */
    private function withPaths(array $page): Result
    {
        $ids = array_map(static fn(array $entry): int => RowCast::int($entry['row']['id'] ?? null), $page);
        $paths = $this->pathsOf($ids);
        if ($paths->isFailure()) {
            return $paths;
        }
        $byLibrary = $paths->getValue();

        $records = [];
        foreach ($page as $entry) {
            $id = RowCast::int($entry['row']['id'] ?? null);
            $records[] = ['record' => LibraryRecord::fromRow($entry['row'], $byLibrary[$id] ?? []), 'keyset' => $entry['keyset']];
        }

        return Result::successWithArray($records, 'Libraries read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * @param list<int> $libraryIds
     * @return Result<array<int, list<LibraryPathRecord>>>
     */
    private function pathsOf(array $libraryIds): Result
    {
        if ($libraryIds === []) {
            return Result::successWithArray([], 'No libraries to read paths for.', LogLevel::Debug);
        }
        $in = SqlFragment::inList('p.library_id', $libraryIds, new SqlPlaceholderAllocator());
        $rows = $this->runner->fetchAll(
            'SELECT ' . self::PATH_COLUMNS . '
               FROM library_paths p WHERE p.deleted_at IS NULL AND ' . $in->sql . ' ORDER BY p.path',
            $in->bindings,
            'v1 paths of libraries',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        $byLibrary = [];
        foreach ($rows->getValue() as $row) {
            $path = LibraryPathRecord::fromRow($row);
            $byLibrary[$path->libraryId][] = $path;
        }

        return Result::successWithArray($byLibrary, 'Paths of libraries read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
