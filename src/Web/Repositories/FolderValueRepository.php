<?php

declare(strict_types=1);

namespace App\Web\Repositories;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\RowCast;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\Web\Models\MediaQueryState;
use App\Web\Query\FolderColumnValues;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Query\TitleColumnValues;

/**
 * Reads what a few folders of Folder view show of the visible columns, by
 * {@see FolderColumnValues}'s rule. The columns of files and titles are read in one statement over
 * the folders' files, and the columns of tracks and the totals in one each.
 */
class FolderValueRepository
{
    private readonly SqliteStatementRunner $sqliteStatementRunner;

    public function __construct(
        MainDatabase $mainDatabase,
        SqliteRunnerFactory $sqliteRunnerFactory,
        LoggerInterface $logger,
        private readonly MediaTableQueryBuilder $mediaTableQueryBuilder,
    ) {
        $this->sqliteStatementRunner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultRead());
    }

    /**
     * @param non-empty-list<string> $folders
     * @param list<string> $columnKeys
     * @return Result<array<string, array{file: int, columns: list<string>, values: array<string, int|float|string>}>> by folder
     */
    public function read(MediaQueryState $state, array $folders, array $columnKeys): Result
    {
        $columnKeys = array_values(array_filter($columnKeys, FolderColumnValues::canSort(...)));
        $projected = array_values(array_filter($columnKeys, FolderColumnValues::readsProjection(...)));
        $shown = $this->readProjected($state, $folders, $projected);
        if ($shown->isFailure()) {
            return $shown;
        }
        $found = $shown->getValue();
        foreach (array_diff($columnKeys, $projected) as $columnKey) {
            $files = $this->mediaTableQueryBuilder->buildFolderFilesQuery($state, [$columnKey], null, $folders);
            $rows = $this->fetch(FolderColumnValues::sql($columnKey, $files->sql, true), $files->bindings);
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $folder = RowCast::string($row['d'] ?? null);
                if (!isset($found[$folder]) || ($row['v'] ?? null) === null) {
                    continue;
                }
                $found[$folder]['columns'][] = $columnKey;
                if (TitleColumnValues::totalOf($columnKey) !== null) {
                    $found[$folder]['values'][self::rowKey($columnKey)] = self::number($row['v']);
                }
            }
        }

        return Result::successWithArray($found, '', LogLevel::Debug);
    }

    /**
     * The folders with a counted file, or with a file at all for a total, and the values of the
     * columns whose files are read once.
     *
     * @param non-empty-list<string> $folders
     * @param list<string> $columnKeys
     * @return Result<array<string, array{file: int, columns: list<string>, values: array<string, int|float|string>}>>
     */
    private function readProjected(MediaQueryState $state, array $folders, array $columnKeys): Result
    {
        $files = $this->mediaTableQueryBuilder->buildFolderFilesQuery($state, $columnKeys, null, $folders);
        $select = ['p.d AS d', 'SUM(p.k) AS n', 'COALESCE(MIN(CASE WHEN p.k THEN p.id END), MIN(p.id)) AS r'];
        foreach ($columnKeys as $index => $columnKey) {
            $value = 'CASE WHEN p.k THEN ' . TitleColumnValues::fileValueSql($columnKey) . ' END';
            $select[] = "COUNT({$value}) AS c{$index}, MIN({$value}) AS a{$index}, MAX({$value}) AS b{$index}";
        }
        $rows = $this->fetch(
            'SELECT ' . implode(', ', $select) . ' FROM (SELECT p.*, ' . FolderColumnValues::countedSql() . ' AS k FROM (' . $files->sql . ') p LEFT JOIN media_items i ON i.id = p.item LIMIT -1) p GROUP BY p.d',
            $files->bindings,
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $found = [];
        foreach ($rows->getValue() as $row) {
            $counted = RowCast::int($row['n'] ?? null);
            $columns = [];
            $values = [];
            foreach ($columnKeys as $index => $columnKey) {
                $greatest = $row['b' . $index] ?? null;
                $shared = $counted > 0 && RowCast::int($row['c' . $index] ?? null) === $counted && ($row['a' . $index] ?? null) === $greatest;
                if (TitleColumnValues::isNewest($columnKey) ? $greatest !== null : $shared) {
                    $columns[] = $columnKey;
                    if (TitleColumnValues::isNewest($columnKey)) {
                        $values[self::rowKey($columnKey)] = self::number($greatest);
                    }
                }
            }
            $found[RowCast::string($row['d'] ?? null)] = ['file' => RowCast::int($row['r'] ?? null), 'columns' => $columns, 'values' => $values];
        }

        return Result::successWithArray($found, '', LogLevel::Debug);
    }

    /**
     * The files each folder's values stand for, by the file its row is drawn from and the column:
     * the counted files for a shared value and a total, the counted files with the newest date for a
     * newest one. A total size adds up every file listed, but a subtitle or a picture has no media
     * field to match, so it stands for every listed file only in a folder with no counted file.
     *
     * @param array<string, array{file: int, columns: list<string>, values: array<string, int|float|string>}> $shown what {@see read()} found
     * @return Result<array<int, array<string, list<int>>>>
     */
    public function valueFiles(MediaQueryState $state, array $shown): Result
    {
        $folders = array_map(strval(...), array_keys($shown));
        if ($folders === []) {
            return Result::successWithArray([]);
        }
        $newest = array_values(array_unique(array_filter(array_merge(...array_column($shown, 'columns')), TitleColumnValues::isNewest(...))));
        $files = $this->mediaTableQueryBuilder->buildFolderFilesQuery($state, $newest, null, $folders);
        $select = ['p.d AS d', 'p.id AS id', 'p.k AS k'];
        foreach ($newest as $index => $columnKey) {
            $select[] = TitleColumnValues::fileValueSql($columnKey) . " AS v{$index}";
        }
        $rows = $this->fetch(
            'SELECT ' . implode(', ', $select) . ' FROM (SELECT p.*, ' . FolderColumnValues::countedSql() . ' AS k FROM (' . $files->sql . ') p LEFT JOIN media_items i ON i.id = p.item LIMIT -1) p',
            $files->bindings,
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $listed = [];
        $counted = [];
        $dated = [];
        foreach ($rows->getValue() as $row) {
            $folder = RowCast::string($row['d'] ?? null);
            $id = RowCast::int($row['id'] ?? null);
            $listed[$folder][] = $id;
            if (RowCast::int($row['k'] ?? null) === 0) {
                continue;
            }
            $counted[$folder][] = $id;
            foreach ($newest as $index => $columnKey) {
                if (($row['v' . $index] ?? null) !== null) {
                    $dated[$folder][$columnKey][$id] = self::number($row['v' . $index]);
                }
            }
        }
        $found = [];
        foreach ($shown as $folder => $values) {
            $folder = (string) $folder;
            foreach ($values['columns'] as $columnKey) {
                $found[$values['file']][$columnKey] = match (true) {
                    TitleColumnValues::totalOf($columnKey) === 'size' => $counted[$folder] ?? $listed[$folder] ?? [],
                    TitleColumnValues::isNewest($columnKey) => self::newestFiles($dated[$folder][$columnKey] ?? []),
                    default => $counted[$folder] ?? [],
                };
            }
        }

        return Result::successWithArray($found, '', LogLevel::Debug);
    }

    /**
     * The files that hold the newest of their dates.
     *
     * @param array<int, int|float|string> $dates by file
     * @return list<int>
     */
    private static function newestFiles(array $dates): array
    {
        if ($dates === []) {
            return [];
        }
        $newest = max($dates);

        return array_keys(array_filter($dates, static fn(int|float|string $date): bool => $date === $newest));
    }

    /**
     * @param array<string, array{0: mixed, 1: int}> $bindings
     * @return Result<array<int, array<string, mixed>>>
     */
    private function fetch(string $sql, array $bindings): Result
    {
        /* sql-identifier: the statement is built from the column catalog and the builder's bound statement */
        return $this->sqliteStatementRunner->fetchAll($sql, $bindings, 'folder values', LogCategory::forClass(self::class));
    }

    /** The name a row holds the column's value under. */
    private static function rowKey(string $columnKey): string
    {
        return Cast::toString(MediaColumnReferenceCatalog::columns()[$columnKey]['row_key'] ?? '');
    }

    /** A whole number is one, so a size reads as the file's own would. */
    private static function number(mixed $value): int|float|string
    {
        if (is_float($value) && floor($value) === $value && abs($value) < PHP_INT_MAX) {
            return (int) $value;
        }

        return is_int($value) || is_float($value) ? $value : Cast::toString($value);
    }
}
